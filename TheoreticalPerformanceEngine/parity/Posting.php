<?php

declare(strict_types=1);

namespace App\Accounts;

use App\Shared\ClientTransaction;
use App\Wallet\Wallet;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Test-only bridge. Keep the actual Laravel transaction, retries, savepoints,
 * connection, commit events and SQLSTATE error mapping used by v1.5 tests.
 */
abstract readonly class Posting
{
    abstract protected function operation(): string;

    public function __construct(private ClientTransaction $transaction) {}

    final public function execute(int $id, int $cents, ?string $key): Receipt
    {
        if (!app()->environment('testing') || DB::connection()->getDatabaseName() !== 'warehouse_test') {
            throw new RuntimeException('TPE parity requires the isolated test database.');
        }

        return $this->transaction->run($id, function (Wallet $wallet) use ($cents, $key) {
            $r = DB::selectOne(
                'SELECT * FROM tpe.post(?, ?, ?, ?)',
                [$wallet->clientId, $this->operation(), $cents, $key],
                false,
            );
            return new Receipt((int) $r->http, $r->body);
        });
    }
}
