<?php

declare(strict_types=1);

namespace App\Accounts;

use App\Shared\EurAmount;
use App\Wallet\Wallet;
use App\Wallet\WalletWriter;

final readonly class Charge
{
    public function __construct(private AccountWrite $write, private WalletWriter $writer) {}

    public function execute(int $id, int $cents, ?string $key): Receipt
    {
        return $this->write->run($id, 'charge', $cents, $key, function (Wallet $wallet) use ($cents) {
            if ($cents > $wallet->balance()) {
                return Receipt::problem(409, 'insufficient_funds', 'Insufficient funds', [
                    'currency' => 'EUR',
                    'balance' => EurAmount::format($wallet->balance()),
                    'requested' => EurAmount::format($cents),
                    'shortfall' => EurAmount::format($cents - $wallet->balance()),
                ]);
            }

            $this->writer->charge($wallet, $cents);

            return Receipt::success($wallet);
        });
    }
}
