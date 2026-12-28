<?php

declare(strict_types=1);

namespace App\Billing;

/** One instance per scheduled scan. A signal can only change the next wave's width. */
final class WeeklyPace
{
    private int $lanes = 1;
    private int $calm = 0;
    private int $capacity = 0;
    private bool $traffic = false;
    private int $shortPages = 0;

    public function balance(): bool
    {
        return $this->traffic && $this->limit === 2;
    }

    public function shortGroups(): bool
    {
        return $this->shortPages > 0;
    }

    public function __construct(private readonly int $limit) {}

    /**
     * Normally give each lane three groups per full page (two at the five-lane
     * ceiling). Keep wallet order intact and leave sparse pages alone.
     *
     * @param list<list<int>> $groups
     * @return list<list<int>>
     */
    public static function lean(array $groups, int $width, bool $short = false, bool $balance = false): array
    {
        if ($width < 2 || $width > 5 || count($groups) !== 5) {
            return $groups;
        }
        foreach ($groups as $ids) {
            if (count($ids) !== WeeklyRun::WALLETS_PER_TRANSACTION) {
                return $groups;
            }
        }

        // Bursts use nine smaller groups. waves() decides which can overlap.
        $slots = $width === 5 ? 10 : ($short && $width === 2 ? 9 : 3 * $width);
        $ids = array_merge(...$groups);
        $base = intdiv(count($ids), $slots);
        $extra = count($ids) % $slots;
        // On regular two-lane payment pages give more work to the solo
        // transaction. Six commits and all original wallet IDs are preserved.
        $sizes = $balance && $slots === 6 && count($ids) === 500
            ? [77, 77, 96, 77, 77, 96] : [];
        $result = [];
        $offset = 0;
        for ($i = 0; $i < $slots; ++$i) {
            $size = $sizes[$i] ?? ($base + (int) ($i < $extra));
            $result[] = array_slice($ids, $offset, $size);
            $offset += $size;
        }

        return $result;
    }

    /**
     * With two lanes and continuous payments, alternate a pair with a solo
     * group. Keep the existing transaction boundaries and never wait on a
     * timer. Partial pages and quiet periods use all available lanes.
     *
     * @param list<list<int>> $groups
     * @return list<list<list<int>>>
     */
    public function waves(array $groups, int $width): array
    {
        if (! $this->traffic || $this->limit !== 2 || $width !== 2 || ! in_array(count($groups), [6, 9], true)) {
            return array_chunk($groups, $width);
        }

        $waves = [];
        foreach (array_chunk($groups, 3) as [$first, $second, $last]) {
            $waves[] = [$first, $second];
            $waves[] = [$last];
        }

        return $waves;
    }

    /** @param array{visible:int,recent:int,active18?:int,active10?:int,busy:int,blocked:int,oldest_us:int,slow:int} $sample */
    public function next(array $sample): int
    {
        // Count distinct recent HTTP sessions, never requests. A busy period
        // changes lock duration for a few pages without an extra database call.
        $this->traffic = (bool) $sample['recent'];
        $dense = ($sample['active18'] ?? 0) >= 6 || ($sample['active10'] ?? 0) >= 4;
        $this->shortPages = $dense ? 14 : max(0, $this->shortPages - 1);
        if (!$sample['visible'] || $sample['blocked'] || $sample['slow'] || $sample['oldest_us'] >= 8000
            || $sample['busy'] >= 3) {
            $this->capacity = $this->calm = 0;
            return $this->lanes = 1;
        }

        // Without traffic allow the existing idle fast path. While payments
        // continue, leave headroom and increase only after consecutive calm pages.
        if (!$sample['recent']) {
            $this->capacity = $this->calm = $this->shortPages = 0;
            return $this->lanes = $this->limit;
        }
        // Keep two lanes after the initial ramp.
        // On contention, reserve more execution capacity for HTTP.
        if ($this->lanes < 2 && ++$this->calm < 3) {
            return $this->lanes;
        }
        $this->calm = 0;
        $light = $sample['busy'] === 1 && ($sample['active18'] ?? 6) <= 4 && $sample['oldest_us'] < 2000;
        // Allow a third lane on three of every five light pages. A denied
        // promotion discards excess capacity so it cannot produce a burst.
        if (($sample['busy'] && ! $light) || $this->shortGroups()) {
            $this->capacity = 3;
            return $this->lanes = min($this->limit, 2);
        }
        $this->capacity += 3;
        $canBoost = $this->capacity >= 5;
        $this->capacity %= 5;
        return $this->lanes = min($this->limit, $canBoost ? 3 : 2);
    }
}
