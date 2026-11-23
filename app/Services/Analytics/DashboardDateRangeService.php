<?php

namespace App\Services\Analytics;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;

class DashboardDateRangeService
{
    /**
     * Resolve date range bounds from request query parameters.
     *
     * Supported ranges: today, 7d, 30d, ytd, all, custom (with start_date & end_date).
     *
     * @return array{
     *     key: string,
     *     from: ?Carbon,
     *     to: ?Carbon,
     *     start_date: ?string,
     *     end_date: ?string,
     *     label: string,
     *     is_filtered: bool
     * }
     */
    public function resolve(Request $request, string $default = 'all'): array
    {
        $validated = $request->validate([
            'range' => ['nullable', 'string', 'in:today,7d,30d,ytd,all,custom'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        $range = $validated['range'] ?? $default;
        $now = Carbon::now();

        if ($range === 'custom') {
            $startInput = $validated['start_date'] ?? null;
            $endInput = $validated['end_date'] ?? null;

            if ($startInput || $endInput) {
                $from = Carbon::parse($startInput ?? $endInput)->startOfDay();
                $to = Carbon::parse($endInput ?? $startInput)->endOfDay();

                if ($to->lt($from)) {
                    [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
                }

                $label = $from->isSameDay($to)
                    ? $from->format('M d, Y')
                    : $from->format('M d, Y').' – '.$to->format('M d, Y');

                return [
                    'key' => 'custom',
                    'from' => $from,
                    'to' => $to,
                    'start_date' => $from->toDateString(),
                    'end_date' => $to->toDateString(),
                    'label' => $label,
                    'is_filtered' => true,
                ];
            }

            // Fallback if custom was requested without dates
            $range = '30d';
        }

        return match ($range) {
            'today' => [
                'key' => 'today',
                'from' => $now->copy()->startOfDay(),
                'to' => $now->copy()->endOfDay(),
                'start_date' => $now->toDateString(),
                'end_date' => $now->toDateString(),
                'label' => 'Today',
                'is_filtered' => true,
            ],
            '7d' => [
                'key' => '7d',
                'from' => $now->copy()->subDays(6)->startOfDay(),
                'to' => $now->copy()->endOfDay(),
                'start_date' => $now->copy()->subDays(6)->toDateString(),
                'end_date' => $now->toDateString(),
                'label' => 'Last 7 days',
                'is_filtered' => true,
            ],
            '30d' => [
                'key' => '30d',
                'from' => $now->copy()->subDays(29)->startOfDay(),
                'to' => $now->copy()->endOfDay(),
                'start_date' => $now->copy()->subDays(29)->toDateString(),
                'end_date' => $now->toDateString(),
                'label' => 'Last 30 days',
                'is_filtered' => true,
            ],
            'ytd' => [
                'key' => 'ytd',
                'from' => $now->copy()->startOfYear(),
                'to' => $now->copy()->endOfDay(),
                'start_date' => $now->copy()->startOfYear()->toDateString(),
                'end_date' => $now->toDateString(),
                'label' => 'Year to date',
                'is_filtered' => true,
            ],
            default => [
                'key' => 'all',
                'from' => null,
                'to' => null,
                'start_date' => null,
                'end_date' => null,
                'label' => 'All time',
                'is_filtered' => false,
            ],
        };
    }

    /**
     * Apply optional date range bounds to an Eloquent or Query builder.
     */
    public function apply(Builder|QueryBuilder $query, ?Carbon $from, ?Carbon $to, string $column = 'created_at'): Builder|QueryBuilder
    {
        if ($from && $to) {
            $query->whereBetween($column, [$from, $to]);
        } elseif ($from) {
            $query->where($column, '>=', $from);
        } elseif ($to) {
            $query->where($column, '<=', $to);
        }

        return $query;
    }

    /**
     * Build evenly distributed trend buckets spanning the resolved date range.
     *
     * @return array<int, array{label: string, start: Carbon, end: Carbon, primary: float, secondary: float}>
     */
    public function buildBuckets(?Carbon $from, ?Carbon $to, ?Carbon $earliestAt = null): array
    {
        $now = Carbon::now();
        $start = $from
            ? $from->copy()
            : ($earliestAt ? $earliestAt->copy()->startOfDay() : $now->copy()->subDays(29)->startOfDay());
        $end = $to ? $to->copy() : $now->copy()->endOfDay();

        if ($end->lt($start)) {
            $end = $start->copy()->endOfDay();
        }

        $totalDays = (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;
        $buckets = [];

        if ($totalDays <= 1) {
            // Single-day view: 6 four-hour buckets across the day
            $dayStart = $start->copy()->startOfDay();
            for ($i = 0; $i < 6; $i++) {
                $bStart = $dayStart->copy()->addHours($i * 4);
                $bEnd = $i === 5
                    ? $dayStart->copy()->endOfDay()
                    : $dayStart->copy()->addHours(($i + 1) * 4)->subSecond();

                $buckets[] = [
                    'label' => $bStart->format('g A'),
                    'start' => $bStart,
                    'end' => $bEnd,
                    'primary' => 0.0,
                    'secondary' => 0.0,
                ];
            }

            return $buckets;
        }

        if ($totalDays <= 10) {
            // Short multi-day range: exact 1 bucket per calendar day
            $cursor = $start->copy()->startOfDay();
            for ($i = 0; $i < $totalDays; $i++) {
                $bStart = $cursor->copy()->startOfDay();
                $bEnd = $cursor->copy()->endOfDay();
                $buckets[] = [
                    'label' => $bStart->format('d M'),
                    'start' => $bStart,
                    'end' => $bEnd,
                    'primary' => 0.0,
                    'secondary' => 0.0,
                ];
                $cursor->addDay();
            }

            return $buckets;
        }

        // Longer range: 8 evenly spaced buckets
        $bucketCount = 8;
        $totalSeconds = max(1, $end->timestamp - $start->timestamp);
        $stepSeconds = $totalSeconds / $bucketCount;
        $spansMultipleYears = $start->year !== $end->year;

        for ($i = 0; $i < $bucketCount; $i++) {
            $bStart = Carbon::createFromTimestamp((int) floor($start->timestamp + ($stepSeconds * $i)), $start->getTimezone());
            $bEnd = $i === $bucketCount - 1
                ? $end->copy()
                : Carbon::createFromTimestamp((int) floor($start->timestamp + ($stepSeconds * ($i + 1))) - 1, $start->getTimezone());

            $label = $totalDays > 120
                ? ($spansMultipleYears ? $bEnd->format('M Y') : $bEnd->format('M d'))
                : $bEnd->format('d M');

            $buckets[] = [
                'label' => $label,
                'start' => $bStart,
                'end' => $bEnd,
                'primary' => 0.0,
                'secondary' => 0.0,
            ];
        }

        return $buckets;
    }

    /**
     * Add a timestamped record's values into the matching bucket.
     *
     * @param  array<int, array{label: string, start: Carbon, end: Carbon, primary: float, secondary: float}>  $buckets
     */
    public function addToBuckets(array &$buckets, Carbon $timestamp, float $primaryDelta, float $secondaryDelta = 0.0): void
    {
        $ts = $timestamp->timestamp;
        foreach ($buckets as &$bucket) {
            if ($ts >= $bucket['start']->timestamp && $ts <= $bucket['end']->timestamp) {
                $bucket['primary'] = round($bucket['primary'] + $primaryDelta, 2);
                $bucket['secondary'] = round($bucket['secondary'] + $secondaryDelta, 2);
                return;
            }
        }
    }

    /**
     * Format buckets for JSON API response.
     *
     * @param  array<int, array{label: string, start: Carbon, end: Carbon, primary: float, secondary: float}>  $buckets
     * @return array<int, array{label: string, primary: float, secondary: float}>
     */
    public function formatBuckets(array $buckets): array
    {
        return array_map(fn (array $b) => [
            'label' => $b['label'],
            'primary' => round($b['primary'], 2),
            'secondary' => round($b['secondary'], 2),
        ], $buckets);
    }
}
