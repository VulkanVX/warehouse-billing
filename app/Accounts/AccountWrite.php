<?php

declare(strict_types=1);

namespace App\Accounts;

use App\Shared\ClientTransaction;
use App\Wallet\Wallet;
use Closure;
use Illuminate\Support\Facades\DB;

final readonly class AccountWrite
{
    public function __construct(private ClientTransaction $transaction) {}

    /** @param Closure(Wallet): Receipt $apply */
    public function run(int $id, string $operation, int $cents, ?string $key, Closure $apply): Receipt
    {
        return $this->transaction->run($id, function (Wallet $wallet) use ($operation, $cents, $key, $apply) {
            if ($key === null) {
                return $apply($wallet);
            }

            // The client lock serializes even two first uses of a previously unseen key.
            $identity = ['client_id' => $wallet->clientId, 'key' => $key];
            $previous = DB::table('request_receipts')->where($identity)->first();
            if ($previous !== null) {
                if ($previous->operation !== $operation || (int) $previous->amount_cents !== $cents) {
                    return Receipt::problem(409, 'idempotency_conflict', 'Key already used for a different operation or amount');
                }

                return new Receipt((int) $previous->status, $previous->response_body);
            }

            $result = $apply($wallet);
            DB::table('request_receipts')->insert($identity + [
                'operation' => $operation,
                'amount_cents' => $cents,
                'status' => $result->status,
                'response_body' => $result->body,
            ]);

            return $result;
        });
    }
}
