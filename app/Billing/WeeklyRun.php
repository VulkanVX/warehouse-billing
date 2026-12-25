<?php

declare(strict_types=1);

namespace App\Billing;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Billing is due on Mondays at 08:00 in Vilnius. The scheduler asks every few
 * minutes whether the latest run is owed. One scan covers missed weeks.
 */
final readonly class WeeklyRun
{
    private const int LOCK = 7_240_800;

    // Keep scanning 500 candidates at a time, but release wallet locks sooner.
    public const int WALLETS_PER_TRANSACTION = 100;

    public function __construct(private CandidateClients $candidates, private InvoiceBatch $billing) {}

    public static function dueAt(): CarbonImmutable
    {
        $now = CarbonImmutable::now('Europe/Vilnius');
        $monday = $now->startOfWeek(CarbonInterface::MONDAY)->setTime(8, 0);

        return ($monday->greaterThan($now) ? $monday->subWeek() : $monday)->utc();
    }

    /** @return ?array The billing summary, or null when nothing is owed. */
    public function run(): ?array
    {
        // PostgreSQL releases this lock itself if the process dies.
        if (! DB::scalar('SELECT pg_try_advisory_lock(?)', [self::LOCK], false)) {
            return null;
        }

        $owner = DB::connection()->getPdo();
        $workers = null;
        try {
            $due = ['due_at' => self::dueAt()->toIso8601String()];
            $pending = DB::table('billing_runs')->where($due)->value('pending');
            if ($pending === '[]') {
                return null;
            }

            // No row means the run never finished, so scan everyone. Otherwise retry
            // only the clients that failed, including any new arrivals for them.
            $pages = $pending === null ? $this->candidates->scan() : $this->failed($pending);
            if ($pending === null && WeeklyWorkers::enabled()) {
                $workers = new WeeklyWorkers($owner, self::LOCK);
            }
            $summary = $this->billing->scheduled($owner)->process($pages, self::WALLETS_PER_TRANSACTION, $workers);
            $workers?->finish();
            // Laravel can reconnect between groups. Check ownership inside a short
            // transaction so the checkpoint itself cannot retry on a new session.
            DB::transaction(function () use ($owner, $due, $summary) {
                if (DB::connection()->getPdo() !== $owner) {
                    throw new RuntimeException('Lost the weekly billing session.');
                }
                DB::table('billing_runs')->upsert($due + ['pending' => json_encode(array_keys($summary['errors']))], ['due_at']);
            });

            return $summary;
        } finally {
            $workers?->abort();
            if (DB::connection()->getRawPdo() === $owner) {
                $unlock = $workers?->shared ? 'pg_advisory_unlock_shared' : 'pg_advisory_unlock';
                DB::scalar("SELECT {$unlock}(?)", [self::LOCK], false);
            }
        }
    }

    /** @return iterable<array<int, int>> */
    private function failed(string $pending): iterable
    {
        foreach (array_chunk(json_decode($pending, flags: JSON_THROW_ON_ERROR), CandidateClients::PAGE_SIZE) as $ids) {
            yield array_fill_keys(DB::table('clients')->whereIn('id', $ids)->orderBy('id')->pluck('id')->all(), 0);
        }
    }
}
