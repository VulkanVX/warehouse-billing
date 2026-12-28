<?php

declare(strict_types=1);

namespace App\Accounts;

use App\Shared\EurAmount;
use App\Wallet\Wallet;

/** Preserve the status and exact JSON bytes for retries, including business declines. */
final readonly class Receipt
{
    public function __construct(public int $status, public string $body) {}

    public static function success(Wallet $wallet, array $extra = []): self
    {
        return new self(200, json_encode([
            'client_id' => $wallet->clientId,
            'currency' => 'EUR',
            'balance' => EurAmount::format($wallet->balance()),
        ] + $extra, JSON_THROW_ON_ERROR));
    }

    public static function problem(int $status, string $code, string $title, array $extra = []): self
    {
        return new self($status, json_encode([
            'type' => 'urn:warehouse:'.str_replace('_', '-', $code),
            'title' => $title,
            'status' => $status,
            'code' => $code,
        ] + $extra, JSON_THROW_ON_ERROR));
    }
}
