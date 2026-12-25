<?php

declare(strict_types=1);

/** Four independent HTTP streams against the disposable 150,000-client fixture. */
final class WeeklyPayments
{
    private const int COUNT = 10_000;
    private const int STREAMS = 4;

    private static function queue(CurlMultiHandle $pool, array &$pending, string $id, int $i): void
    {
        // Same permutation, cents and keys as scripts/weekly-benchmark.py.
        $k = $i * 7919 % self::COUNT;
        $client = 1 + $k * 15;
        $operation = $k % 2 ? 'charge' : 'top-up';
        $worker = 4 + $i % self::STREAMS; // Zero-based sockets 4..7 are ports 8085..8088.
        [$handle, $request, $file] = Payments::request($id, [
            'method' => 'POST', 'path' => "/clients/$client/$operation",
            'key' => "weekly-$client", 'body' => '{"amount":"0.01"}',
        ], $worker);
        if (curl_multi_add_handle($pool, $handle) !== CURLM_OK) {
            throw new RuntimeException('Could not queue a weekly payment.');
        }
        $pending[spl_object_id($handle)] = [$handle, $request, $file, $i, $client, $operation];
    }

    private static function percentiles(array $times): array
    {
        sort($times, SORT_NUMERIC);
        $result = [];
        foreach ([50, 95, 99] as $p) {
            $rank = (int) ceil(count($times) * $p / 100);
            $result["p$p"] = $rank ? $times[$rank - 1] : 0;
        }

        return $result;
    }

    public static function run(string $id, callable $publish): array
    {
        $pool = curl_multi_init();
        $pending = $bodies = $latencies = $examples = [];
        $sample = null;
        $maxWalletQuery = null;
        try {
            for ($i = 0; $i < self::STREAMS; ++$i) {
                self::queue($pool, $pending, $id, $i);
            }
            $start = hrtime(true);
            $nextUpdate = $start + 250_000_000;
            while ($pending) {
                if (curl_multi_exec($pool, $busy) !== CURLM_OK) {
                    throw new RuntimeException('Weekly HTTP dispatch failed.');
                }
                $now = hrtime(true);
                $refill = [];
                while ($message = curl_multi_info_read($pool)) {
                    $key = spl_object_id($message['handle']);
                    [$handle, $request, $file, $i, $client, $operation] = $pending[$key];
                    if ($message['result'] !== CURLE_OK) {
                        throw new RuntimeException("Payment transfer failed for client $client.");
                    }
                    $op = Payments::readTrace($handle, $request, $file);
                    curl_multi_remove_handle($pool, $handle);
                    unset($pending[$key]);
                    $reply = json_decode($op['body'], true, flags: JSON_THROW_ON_ERROR);
                    if ($op['status'] !== 200 || ($reply['client_id'] ?? null) !== $client
                        || $op['worker'] !== 5 + $i % self::STREAMS || isset($bodies[$client])) {
                        throw new RuntimeException("Invalid weekly payment for client $client.");
                    }
                    $bodies[$client] = $op['body'];
                    $op['ms'] = round($op['ms'], 3);
                    $latencies[] = $op['ms'];
                    // This is elapsed SQL time, including any wait. The slowest
                    // HTTP response may instead be a worker's first request.
                    foreach ($op['events'] as $event) {
                        if (str_contains($event['sql'] ?? '', 'FOR NO KEY UPDATE')) {
                            $maxWalletQuery = max($maxWalletQuery ?? 0, $event['ms']);
                        }
                    }
                    // Capture examples after each stream's first request. Cold
                    // starts still count towards all percentiles and the maximum.
                    if ($i >= self::STREAMS) {
                        $examples[$operation] ??= $op;
                    }
                    if ($sample === null || $op['ms'] > $sample['ms']) {
                        $sample = $op;
                    }
                    if ($i + self::STREAMS < self::COUNT) {
                        $refill[] = $i + self::STREAMS;
                    }
                }

                $sent = count($latencies);
                if ($sent === self::COUNT || $now >= $nextUpdate) {
                    $ms = ($now - $start) / 1e6;
                    $latency = self::percentiles($latencies);
                    $stats = compact('sent', 'ms', 'latency', 'examples', 'sample');
                    $stats['wallet_query_max_ms'] = $maxWalletQuery;
                    $publish($stats);
                    $nextUpdate = $now + 250_000_000;
                }
                // Refill only completed streams, without waiting for the slowest wallet.
                foreach ($refill as $i) {
                    self::queue($pool, $pending, $id, $i);
                }
                if (! $refill && $pending) {
                    curl_multi_select($pool, 0.02);
                }
            }

            return $stats + compact('bodies', 'latencies');
        } finally {
            // A cancellation can interrupt up to four writes. Drain those requests
            // before removing their trace files so a late reply cannot orphan one.
            if ($pending) {
                while (curl_multi_exec($pool, $busy) === CURLM_OK && $busy) {
                    curl_multi_select($pool, 0.02);
                }
                foreach ($pending as [$handle, , $file]) {
                    curl_multi_remove_handle($pool, $handle);
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
            }
            curl_multi_close($pool);
        }
    }
}
