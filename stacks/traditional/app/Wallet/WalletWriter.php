<?php

declare(strict_types=1);

namespace App\Wallet;

use App\Billing\SettleOpenInvoices;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class WalletWriter
{
    public function __construct(private SettleOpenInvoices $settle) {}

    public function open(Wallet $wallet, int $cents): void
    {
        if ($wallet->balance() !== 0) {
            throw new LogicException('Opening credit requires an empty wallet.');
        }

        $this->post($wallet, 'opening', $cents);
    }

    /** @return list<int> Invoice IDs settled by this credit, oldest first. */
    public function creditAndSettle(Wallet $wallet, int $cents): array
    {
        $this->post($wallet, 'top-up', $cents);
        $payment = $this->settle->afterCredit($wallet->clientId);
        if ($payment['balance'] !== null) {
            $wallet->recorded($payment['balance']);
        }

        return $payment['ids'];
    }

    public function charge(Wallet $wallet, int $cents): void
    {
        $this->post($wallet, 'charge', $cents);
    }

    private function post(Wallet $wallet, string $kind, int $amount): void
    {
        if (DB::transactionLevel() === 0 || $amount <= 0) {
            throw new LogicException('A positive amount and an active transaction are required.');
        }

        $delta = match ($kind) {
            'opening', 'top-up' => $amount,
            'charge' => -$amount,
        };
        $before = $wallet->balance();
        if ($delta < -$before || $delta > PHP_INT_MAX - $before) {
            throw new LogicException('Wallet balance out of bounds.');
        }

        $after = $before + $delta;
        $posted = DB::selectOne(<<<'SQL'
            WITH updated AS (
                UPDATE clients SET balance_cents = ?
                WHERE id = ? AND balance_cents = ?
                RETURNING id, balance_cents
            )
            INSERT INTO wallet_entries (client_id, kind, delta_cents, balance_after_cents)
            SELECT id, ?, ?, balance_cents FROM updated
            RETURNING balance_after_cents
            SQL, [$after, $wallet->clientId, $before, $kind, $delta], false);

        if ($posted === null || (int) $posted->balance_after_cents !== $after) {
            throw new LogicException('Missing or inconsistent wallet update.');
        }

        $wallet->recorded((int) $posted->balance_after_cents);
    }
}
