<?php

declare(strict_types=1);

namespace App\Billing;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Billing is due on Mondays at 08:00 in Vilnius. The scheduler asks every few
 * minutes whether that run is still owed, so an outage delays it, never skips it.
 */
final readonly class WeeklyRun
{
    private const int LOCK = 7_240_800;

    public function __construct(private CandidateClients $candidates, private InvoiceBatch $billing) {}

    public static function dueAt(): CarbonImmutable
    {
        $monday = CarbonImmutable::now('Europe/Vilnius')->startOfWeek(CarbonInterface::MONDAY)->setTime(8, 0);

        return ($monday->isFuture() ? $monday->subWeek() : $monday)->utc();
    }

    /** @return ?array The billing summary, or null when nothing is owed. */
    public function run(): ?array
    {
        // PostgreSQL releases this lock itself if the process dies.
        if (! DB::scalar('SELECT pg_try_advisory_lock(?)', [self::LOCK])) {
            return null;
        }

        try {
            $due = ['due_at' => self::dueAt()->toIso8601String()];
            $pending = DB::table('billing_runs')->where($due)->value('pending');
            if ($pending === '[]') {
                return null;
            }

            // No row means the run never finished, so scan everyone. Otherwise retry
            // only the clients that failed. Later arrivals wait for the next Monday.
            $summary = $this->billing->process($pending === null ? $this->candidates->scan() : $this->failed($pending));
            DB::table('billing_runs')->upsert($due + ['pending' => json_encode(array_keys($summary['errors']))], ['due_at']);

            return $summary;
        } finally {
            DB::scalar('SELECT pg_advisory_unlock(?)', [self::LOCK]);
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
