<?php

declare(strict_types=1);

namespace App\Billing;

use LogicException;
use PDOException;
use Throwable;

/** Only static diagnostics safe to report from the command. */
final class BillingInvariant extends LogicException
{
    /**
     * Bad data, a lock, a timeout or an unreadable row can belong to one client.
     * A lost connection, a full disk, a missing table or a PHP error cannot.
     */
    public static function canIsolate(Throwable $error): bool
    {
        if (! $error instanceof PDOException) {
            return $error instanceof self;
        }
        $state = self::state($error);

        // 40003 leaves the outcome unknown. Retrying per client could understate collections.
        if ($state === '40003') {
            return false;
        }

        return $state === '57014' || in_array(substr($state, 0, 2), ['22', '23', '40', '55', '58', 'P0', 'XX'], true);
    }

    public static function reason(Throwable $error): string
    {
        $state = $error instanceof PDOException ? self::state($error) : '';

        return match (true) {
            $error instanceof self => $error->getMessage(),
            $state === '22003' => 'Amount exceeds storage limit',
            $state === '55P03' => 'Locked by another transaction',
            $state === '57014' => 'Database timeout',
            $state === '40P01', $state === '40001' => 'Transaction retries exhausted',
            self::canIsolate($error) => "Records rejected with SQLSTATE $state",
            $error instanceof PDOException => 'Database operation failed',
            default => 'Unexpected billing error',
        };
    }

    private static function state(PDOException $error): string
    {
        return (string) ($error->errorInfo[0] ?? $error->getCode());
    }
}
