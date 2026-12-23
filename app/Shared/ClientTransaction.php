<?php

declare(strict_types=1);

namespace App\Shared;

use App\Wallet\Wallet;
use Closure;
use Illuminate\Support\Facades\DB;
use PDOException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ClientTransaction
{
    public function run(int $clientId, Closure $work): mixed
    {
        return $this->runMany([$clientId], fn (array $rows) => $work(
            new Wallet($clientId, (int) $rows[0]->balance_cents)
        ));
    }

    /**
     * Lock in a consistent order, then let the next statement read a fresh
     * snapshot. Retry only errors that guarantee the transaction was aborted.
     *
     * @param  list<int>  $clientIds
     */
    public function runMany(array $clientIds, Closure $work, bool $skipBusy = false): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($clientIds, $work, $skipBusy) {
                    // Billing must not queue behind each locked row in turn.
                    $patience = $skipBusy ? '250ms' : '4s';
                    DB::unprepared("SET LOCAL lock_timeout = '$patience'; SET LOCAL statement_timeout = '60s'");
                    // Billing revisits skipped IDs after releasing all other locks.
                    // HTTP writes always wait for the requested client.
                    $wait = $skipBusy ? ' SKIP LOCKED' : '';
                    // NO KEY lets the warehouse insert this client's next order meanwhile.
                    $rows = DB::select('SELECT id, balance_cents FROM clients
                        WHERE id = ANY(?::bigint[]) ORDER BY id FOR NO KEY UPDATE'.$wait,
                        ['{'.implode(',', $clientIds).'}'], false);
                    if (! $skipBusy && count($rows) !== count($clientIds)) {
                        throw new NotFoundHttpException('Client not found.');
                    }

                    return $work($rows);
                });
            } catch (PDOException $e) {
                if ($attempt >= 3 || ! in_array((string) $e->getCode(), ['40P01', '40001'], true)
                    || DB::transactionLevel() > 0) {
                    throw $e;
                }

                usleep(random_int(5_000, 30_000) * $attempt);
            }
        }
    }
}
