<?php

declare(strict_types=1);

namespace App\Accounts;

use App\Wallet\Wallet;
use App\Wallet\WalletWriter;

final readonly class TopUp
{
    public function __construct(private AccountWrite $write, private WalletWriter $writer) {}

    public function execute(int $id, int $cents, ?string $key): Receipt
    {
        return $this->write->run($id, 'top-up', $cents, $key, function (Wallet $wallet) use ($cents) {
            if ($cents > PHP_INT_MAX - $wallet->balance()) {
                return Receipt::problem(409, 'balance_limit', 'Top-up would exceed the balance limit');
            }

            $ids = $this->writer->creditAndSettle($wallet, $cents);

            return Receipt::success($wallet, ['settled_invoice_ids' => $ids]);
        });
    }
}
