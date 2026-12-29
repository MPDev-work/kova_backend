<?php

namespace App\Services\Analytics;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;

class DashboardDateRangeService
{
    public function resolve(Request $request, string $default = 'all'): array
    {
        $validated = $request->validate([
            'range' => ['nullable', 'string', 'in:today,7d,30d,year,ytd,all,custom'],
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
            'year' => [
                'key' => 'year',
                'from' => $now->copy()->startOfYear(),
                'to' => $now->copy()->endOfYear(),
                'start_date' => $now->copy()->startOfYear()->toDateString(),
                'end_date' => $now->copy()->endOfYear()->toDateString(),
                'label' => 'This year',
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

    public function buildBuckets(?Carbon $from, ?Carbon $to, ?Carbon $earliestAt = null, ?string $rangeKey = null): array
    {
        $now = Carbon::now();
        $start = $from
            ? $from->copy()
            : ($earliestAt ? $earliestAt->copy()->startOfDay() : $now->copy()->subDays(29)->startOfDay());
        $end = $to ? $to->copy() : $now->copy()->endOfDay();

        if ($end->lt($start)) {
            $end = $start->copy()->endOfDay();
        }

        $buckets = [];

        if ($rangeKey === 'year') {
            $year = $start->year;
            $tz = $start->getTimezone();
            for ($month = 1; $month <= 12; $month++) {
                $bStart = Carbon::create($year, $month, 1, 0, 0, 0, $tz)->startOfMonth();
                $bEnd = $bStart->copy()->endOfMonth();
                $buckets[] = [
                    'label' => $bStart->format('M'),
                    'start' => $bStart,
                    'end' => $bEnd,
                    'primary' => 0.0,
                    'secondary' => 0.0,
                ];
            }

            return $buckets;
        }

        $totalDays = (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;

        if ($totalDays <= 1) {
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

        if ($totalDays <= 31) {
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

        $bucketCount = 12;
        $totalSeconds = max(1, $end->timestamp - $start->timestamp);
        $stepSeconds = $totalSeconds / $bucketCount;
        $spansMultipleYears = $start->year !== $end->year;

        for ($i = 0; $i < $bucketCount; $i++) {
            $bStart = Carbon::createFromTimestamp((int) floor($start->timestamp + ($stepSeconds * $i)), $start->getTimezone());
            $bEnd = $i === $bucketCount - 1
                ? $end->copy()
                : Carbon::createFromTimestamp((int) floor($start->timestamp + ($stepSeconds * ($i + 1))) - 1, $start->getTimezone());

            $label = $totalDays > 120
                ? ($spansMultipleYears ? $bEnd->format('M Y') : $bEnd->format('M'))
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

    public function formatBuckets(array $buckets): array
    {
        return array_map(fn (array $b) => [
            'label' => $b['label'],
            'primary' => round($b['primary'], 2),
            'secondary' => round($b['secondary'], 2),
        ], $buckets);
    }
}
