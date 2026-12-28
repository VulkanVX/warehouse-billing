<?php

declare(strict_types=1);

namespace App\Billing;

use Illuminate\Support\Facades\DB;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * Owned by one scheduled InvoiceBatch. Only the two fixed one-row summaries
 * are reused. Neither bound values nor results can be shared across workers.
 */
final class WeeklyStatements
{
    /** @var array<string, PDOStatement> */
    private array $statements = [];

    public function __construct(private readonly PDO $owner) {}

    /** @param list<string|null> $bindings */
    public function summary(string $sql, array $bindings): object
    {
        $connection = DB::connection();
        if ($connection->getRawPdo() !== $this->owner || ! $this->owner->inTransaction()) {
            throw new RuntimeException('Lost the weekly transaction.');
        }

        $start = hrtime(true);
        try {
            $stmt = $this->statements[$sql] ??= $this->owner->prepare($sql, [
                PDO::PGSQL_ATTR_DISABLE_PREPARES => false,
            ]);
            $stmt->execute($bindings);
            $result = $stmt->fetch(PDO::FETCH_OBJ);
            $stmt->closeCursor();
        } catch (Throwable $e) {
            // PostgreSQL may have aborted the transaction. Only the existing
            // transaction policy can decide if an operation is safe to retry.
            unset($this->statements[$sql]);
            throw $e;
        }

        $connection->logQuery($sql, $bindings, (hrtime(true) - $start) / 1e6);
        if (! is_object($result)) {
            throw new BillingInvariant('Missing weekly statement result');
        }

        return $result;
    }
}
