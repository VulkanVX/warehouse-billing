<?php

declare(strict_types=1);

namespace App\Wallet;

/** A client balance read under a row lock. Lifetime is one transaction attempt. */
final class Wallet
{
    public function __construct(public readonly int $clientId, private int $balance) {}

    public function balance(): int
    {
        return $this->balance;
    }

    /** @internal Called only by WalletWriter after persistence. */
    public function recorded(int $balance): void
    {
        $this->balance = $balance;
    }
}
