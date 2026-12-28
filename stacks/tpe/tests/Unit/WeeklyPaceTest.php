<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Billing\WeeklyPace;
use PHPUnit\Framework\TestCase;

final class WeeklyPaceTest extends TestCase
{
    private const BUSY = ['visible' => 4, 'recent' => 4, 'busy' => 1, 'blocked' => 0, 'oldest_us' => 800, 'slow' => 0];
    private const IDLE = ['busy' => 0, 'recent' => 0, 'oldest_us' => 0] + self::BUSY;
    private const CALM = ['recent' => 4] + self::IDLE;

    public function test_lean_uses_three_waves_at_three_lanes_and_only_splits_full_parallel_pages(): void
    {
        $ids = array_map(fn (int $i) => 11 + 3 * $i, range(0, 499));
        $full = array_chunk($ids, 100);
        $dozen = [42, 42, 42, 42, 42, 42, 42, 42, 41, 41, 41, 41];
        $ten = array_fill(0, 10, 50);
        foreach ([2 => [84, 84, 83, 83, 83, 83], 3 => [56, 56, 56, 56, 56, 55, 55, 55, 55], 4 => $dozen, 5 => $ten] as $width => $expected) {
            $groups = WeeklyPace::lean($full, $width);
            self::assertSame($ids, array_merge(...$groups));
            self::assertSame($expected, array_map('count', $groups));
            self::assertSame(0, count($groups) % $width);
            foreach ([[], [[1]], array_chunk(range(1, 499), 100), array_chunk(range(1, 501), 100),
                array_chunk($ids, 50)] as $partial) {
                self::assertSame($partial, WeeklyPace::lean($partial, $width));
            }
        }
        foreach ([0, 1, 6] as $width) {
            self::assertSame($full, WeeklyPace::lean($full, $width));
        }
    }

    public function test_traffic_limits_width_even_without_currently_busy_sessions(): void
    {
        $pace = new WeeklyPace(5);
        self::assertSame(5, $pace->next(self::IDLE));
        for ($i = 0; $i < 9; ++$i) {
            self::assertSame([2, 3, 2, 3, 3][$i % 5], $pace->next(self::CALM));
        }
        self::assertSame(2, $pace->next(['busy' => 2] + self::BUSY));
        self::assertSame([3, 2, 3], array_map(fn () => $pace->next(self::CALM), range(1, 3)));
        self::assertSame(2, $pace->next(['oldest_us' => 7999] + self::BUSY));
        self::assertSame(1, $pace->next(['oldest_us' => 8000] + self::BUSY));
        self::assertSame(1, $pace->next(['visible' => 0] + self::IDLE));
    }

    public function test_bounded_ramp_and_immediate_backoff(): void
    {
        $pace = new WeeklyPace(5);
        self::assertSame([1, 1, 2, 2, 2, 2, 2], array_map(fn () => $pace->next(self::BUSY), range(1, 7)));
        self::assertSame(2, $pace->next(['busy' => 2] + self::BUSY));
        self::assertSame(1, $pace->next(['blocked' => 1] + self::BUSY));
        self::assertSame(1, $pace->next(self::BUSY));
        self::assertSame(1, $pace->next(self::BUSY));
        self::assertSame(2, $pace->next(self::BUSY));
    }

    public function test_missing_recent_density_yields_the_third_lane(): void
    {
        $pace = new WeeklyPace(3);
        self::assertSame(3, $pace->next(self::IDLE));
        self::assertSame(2, $pace->next(self::BUSY));
        self::assertSame([3, 2, 2, 3, 2, 3], array_map(
            fn ($s) => $pace->next($s), [self::CALM, self::CALM, self::BUSY, self::CALM, self::CALM, self::CALM]));
    }

    public function test_light_activity_allows_three_boosts_per_five_pages(): void
    {
        $pace = new WeeklyPace(3);
        $light = ['active18' => 4] + self::BUSY;
        self::assertSame([1, 1, 2, 3, 2, 3, 3], array_map(fn () => $pace->next($light), range(1, 7)));
        self::assertSame(2, $pace->next(['oldest_us' => 2000] + $light));
        self::assertSame(2, $pace->next(['active18' => 5] + $light));
        self::assertSame(2, $pace->next(['busy' => 2] + $light));
    }

    public function test_dense_activity_limits_wallet_lock_span_without_losing_ids(): void
    {
        $pace = new WeeklyPace(3);
        $pace->next(self::IDLE);
        self::assertSame(2, $pace->next(['active18' => 6] + self::CALM));
        $ids = range(1, 500);
        $groups = WeeklyPace::lean(array_chunk($ids, 100), 2, $pace->shortGroups());
        self::assertSame($ids, array_merge(...$groups));
        self::assertSame([2, 2, 2, 2, 1], array_map('count', array_chunk($groups, 2)));
        self::assertSame(56, max(array_map('count', $groups)));
        for ($i = 0; $i < 13; ++$i) {
            self::assertSame(2, $pace->next(self::CALM));
        }
        self::assertSame(3, $pace->next(self::CALM));
        self::assertFalse($pace->shortGroups());
    }

    public function test_four_active_connections_can_trigger_burst_mode_without_a_third_lane(): void
    {
        $pace = new WeeklyPace(2);
        $pace->next(self::IDLE);
        self::assertSame(2, $pace->next(['active10' => 3] + self::CALM));
        self::assertFalse($pace->shortGroups());
        self::assertSame(2, $pace->next(['active10' => 4] + self::CALM));
        self::assertTrue($pace->shortGroups());
        self::assertSame(1, $pace->next(['blocked' => 1] + self::BUSY));
        self::assertSame(2, $pace->next(self::IDLE));
        self::assertFalse($pace->shortGroups());
    }

    public function test_pairs_and_solo_waves_preserve_all_groups_and_quiet_dispatch(): void
    {
        $pace = new WeeklyPace(2);
        $pace->next(self::IDLE);
        $full = array_chunk(range(1, 500), 100);
        foreach ([false, true] as $dense) {
            $groups = WeeklyPace::lean($full, 2, $dense);
            $pace->next(self::IDLE);
            self::assertSame(array_chunk($groups, 2), $pace->waves($groups, 2));
            $pace->next(['active10' => $dense ? 4 : 2] + self::CALM);
            $waves = $pace->waves($groups, 2);
            self::assertSame($groups, array_merge(...$waves));
            self::assertSame($dense ? [2, 1, 2, 1, 2, 1] : [2, 1, 2, 1], array_map('count', $waves));
            self::assertSame(array_chunk($full, 2), $pace->waves($full, 2));
        }
    }

    public function test_balancing_limits_only_full_two_lane_pages_without_reordering(): void
    {
        $pace = new WeeklyPace(2);
        $pace->next(self::IDLE);
        self::assertFalse($pace->balance());
        $pace->next(self::CALM);
        self::assertTrue($pace->balance());
        $ids = range(5, 1502, 3);
        $full = array_chunk($ids, 100);
        $split = WeeklyPace::lean($full, 2, false, $pace->balance());
        self::assertSame([77, 77, 96, 77, 77, 96], array_map('count', $split));
        self::assertSame($ids, array_merge(...$split));
        self::assertSame(WeeklyPace::lean($full, 2, true), WeeklyPace::lean($full, 2, true, true));
        $partial = array_chunk(range(1, 499), 100);
        self::assertSame($partial, WeeklyPace::lean($partial, 2, false, true));
    }

    public function test_unavailable_or_stalled_sessions_reduce_width(): void
    {
        $pace = new WeeklyPace(5);
        foreach ([['visible' => 0], ['oldest_us' => 8000], ['busy' => 3], ['blocked' => 1], ['slow' => 1]] as $signal) {
            self::assertSame(5, $pace->next(self::IDLE));
            self::assertSame(1, $pace->next($signal + self::BUSY));
        }
    }

    public function test_limit_wins_over_the_target_width(): void
    {
        foreach (range(1, 5) as $limit) {
            $pace = new WeeklyPace($limit);
            self::assertSame($limit, $pace->next(self::IDLE));
            for ($i = 0; $i < 9; ++$i) {
                self::assertLessThanOrEqual($limit, $pace->next(self::BUSY));
            }
        }
    }
}
