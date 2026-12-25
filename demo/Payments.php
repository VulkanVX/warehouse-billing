<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

final class Payments
{
    /** Send real HTTP to a fixed, private destination. No redirects or arbitrary headers. */
    public static function request(string $database, array $a, int $worker): array
    {
        $path = $a['path'];
        $method = $a['method'];
        $media = $a['media'] ?? 'application/json';
        $key = $a['key'] ?? '';
        if ($worker < 0 || $worker > 7 || ! preg_match('/\A[0-9a-f]{32}\z/', $database)
            || ! preg_match('@\A/clients/[0-9]+(?:/(?:charge|top-up))?(?:\?[\x21-\x7e]+)?\z@', $path)
            || ! in_array($method, ['POST', 'GET'], true)
            || preg_match('/[\x00-\x1f\x7f]/', $key.$media) || strlen($key.$media) > 512) {
            throw new InvalidArgumentException();
        }
        $token = bin2hex(random_bytes(16));
        $headers = ['Accept: application/json'];
        if ($key !== '') {
            $headers[] = 'Idempotency-Key: '.$key;
        }
        if ($method === 'POST') {
            $headers[] = 'Content-Type: '.$media;
        }
        $text = "$method $path\n".implode("\n", $headers);
        if (($a['loseAck'] ?? false) && $method === 'POST' && $key !== '') {
            $headers[] = 'X-Demo-Lose-Ack: 1';
        }
        $handle = curl_init('http://127.0.0.1:'.(8081 + $worker).$path);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $worker >= 4 ? 30 : 12,
            CURLOPT_HTTPHEADER => [...$headers, 'X-Demo-DB: '.$database, 'X-Demo-Trace: '.$token],
        ]);
        if ($method === 'POST') {
            curl_setopt($handle, CURLOPT_POSTFIELDS, (string) $a['body']);
            $text .= "\n\n".$a['body'];
        }

        return [$handle, $text, '/tmp/'.$token];
    }

    public static function readTrace(CurlHandle $handle, string $request, string $file): array
    {
        if (! preg_match('@\A/tmp/[0-9a-f]{32}\z@', $file) || ! is_file($file)) {
            throw new RuntimeException('No reply from the private worker.');
        }
        $raw = file_get_contents($file);
        unlink($file);
        $op = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $body = curl_multi_getcontent($handle);
        if (curl_errno($handle) !== 0 || ! is_string($body)
            || curl_getinfo($handle, CURLINFO_HTTP_CODE) !== $op['status']) {
            throw new RuntimeException('Incomplete HTTP transfer from the private worker.');
        }
        $op['worker'] = curl_getinfo($handle, CURLINFO_PRIMARY_PORT) - 8080;
        $op['kernel_ms'] = $op['ms'];

        return array_replace($op, compact('body', 'request'), ['ms' => curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1000]);
    }

    public static function send(string $database, array $a, array &$trace, bool $gate): array
    {
        $pair = $a['do'] === 'twice';
        $requests = $pair ? array_map(fn ($key) => [
            'method' => 'POST', 'path' => "/clients/{$a['client']}/charge",
            'key' => $key, 'body' => json_encode(['amount' => $a['amount']]),
        ], [$a['keys'][0], $a['keys'][1]]) : [$a];

        return self::dispatch($database, $requests, $trace, $gate && $pair ? (int) $a['client'] : null);
    }

    /** One request per private worker. Only the interactive race needs the lock gate. */
    public static function dispatch(string $database, array $requests, array &$trace, ?int $holdClient = null): array
    {
        $pool = curl_multi_init();
        $handles = [];
        foreach ($requests as $worker => $request) {
            $handles[] = $entry = self::request($database, $request, $worker);
            curl_multi_add_handle($pool, $entry[0]);
        }

        // Hold the wallet until both workers are waiting. Never report contention without observing it.
        $waiting = 0;
        if ($holdClient !== null) {
            $pdo = DB::connection()->getPdo();
            $pdo->beginTransaction();
            try {
                $pdo->prepare('SELECT id FROM clients WHERE id = ? FOR NO KEY UPDATE')->execute([$holdClient]);
                $deadline = hrtime(true) + 2_500_000_000;
                do {
                    curl_multi_exec($pool, $busy);
                    curl_multi_select($pool, 0.005);
                    $pdo->query('SELECT pg_stat_clear_snapshot()');
                    $waiting = $pdo->query("SELECT count(*) FROM pg_stat_activity
                        WHERE datname=current_database() AND wait_event_type='Lock'")->fetchColumn();
                } while ($busy && $waiting < 2 && hrtime(true) < $deadline);
            } finally {
                $pdo->rollBack();
            }
        }
        do {
            curl_multi_exec($pool, $busy);
            if ($busy) {
                curl_multi_select($pool, 0.02);
            }
        } while ($busy);

        $replies = [];
        foreach ($handles as [$handle, $request, $file]) {
            $op = self::readTrace($handle, $request, $file);
            if ($holdClient !== null) {
                array_unshift($op['events'], ['label' => "$waiting PostgreSQL sessions waiting at release"]);
            }
            $trace[] = $op;
            $replies[] = ['http' => $op['status'], 'body' => json_decode($op['body'], true, flags: JSON_THROW_ON_ERROR)];
        }

        return count($requests) > 1 ? ['replies' => $replies] : $replies[0];
    }
}
