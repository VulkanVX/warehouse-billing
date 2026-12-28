<?php

declare(strict_types=1);

namespace App\Accounts;

use InvalidArgumentException;

final readonly class InvoicePage
{
    private function __construct(
        public int $limit,
        public bool $includeOrders,
        public ?string $issuedAt = null,
        public ?int $invoiceId = null,
    ) {}

    public static function from(int $clientId, array $query): self
    {
        $limit = $query['limit'] ?? '50';
        if (array_diff_key($query, ['limit' => true, 'cursor' => true, 'include_orders' => true])
            || ! is_scalar($limit) || ! preg_match('/\A(?:[1-9][0-9]?|100)\z/', (string) $limit)) {
            throw new InvalidArgumentException('Invalid page size or query parameters');
        }
        $includeOrders = match ($query['include_orders'] ?? '1') {
            '1' => true,
            '0' => false,
            default => throw new InvalidArgumentException('Expected include_orders to be 0 or 1'),
        };
        if (! array_key_exists('cursor', $query)) {
            return new self((int) $limit, $includeOrders);
        }

        $cursor = $query['cursor'];
        if (! is_string($cursor) || strlen($cursor) > 160) {
            throw new InvalidArgumentException('Invalid cursor');
        }
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        $parts = explode('|', (string) $decoded, 3);
        if (count($parts) !== 3
            || ! preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z\z/', $parts[0])
            || ! ctype_digit($parts[1]) || (int) $parts[1] < 1
            || ! hash_equals(self::cursor($clientId, $parts[0], (int) $parts[1]), $cursor)) {
            throw new InvalidArgumentException('Invalid cursor');
        }

        return new self((int) $limit, $includeOrders, $parts[0], (int) $parts[1]);
    }

    /** Sign with the client ID so an unrelated customer's cursor cannot be reused. */
    public static function cursor(int $clientId, string $issuedAt, int $invoiceId): string
    {
        $position = $issuedAt.'|'.$invoiceId;
        $mac = hash_hmac('sha256', "invoice-page|$clientId|$position", config('app.key'), true);

        return rtrim(strtr(base64_encode($position.'|'.$mac), '+/', '-_'), '=');
    }
}
