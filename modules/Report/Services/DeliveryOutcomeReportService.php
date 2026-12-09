<?php

declare(strict_types=1);

namespace Modules\Report\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Delivery\Models\DeliveryAssignment;

final class DeliveryOutcomeReportService
{
    public function generate(User $user, array $filters): array
    {
        $from = CarbonImmutable::parse(
            $filters['date_from'] ?? now()->startOfMonth()->toDateString()
        )->startOfDay();

        $to = CarbonImmutable::parse(
            $filters['date_to'] ?? now()->toDateString()
        )->endOfDay();

        $query = DeliveryAssignment::query()
            ->with([
                'rider:id,name',
                'staff:id,name',
            ])
            ->whereIn('status', ['delivered', 'failed'])
            ->where(function (Builder $query) use ($from, $to): void {
                $query->whereBetween('delivered_at', [$from, $to])
                    ->orWhereBetween('failed_at', [$from, $to]);
            });

        $effectiveBranchId = $this->applyBranchScope(
            $query,
            $user,
            isset($filters['branch_id']) ? (int) $filters['branch_id'] : null
        );

        $rows = $query->orderBy('id')->get();

        $delivered = $rows->where('status', 'delivered')->values();
        $failed = $rows->where('status', 'failed')->values();

        $durations = $delivered
            ->map(fn (DeliveryAssignment $assignment) => $this->deliveryMinutes($assignment))
            ->filter(fn ($minutes) => $minutes !== null)
            ->values();

        return [
            'filters' => [
                'date_from' => $from->toDateString(),
                'date_to' => $to->toDateString(),
                'branch_id' => $effectiveBranchId,
            ],

            'summary' => [
                'completed_assignments' => $rows->count(),
                'delivered' => $delivered->count(),
                'failed' => $failed->count(),
                'delivery_success_rate' => $rows->isEmpty()
                    ? 0.0
                    : round(($delivered->count() / $rows->count()) * 100, 2),
                'average_delivery_minutes' => $durations->isEmpty()
                    ? null
                    : round((float) $durations->avg(), 1),
            ],

            'daily' => $rows
                ->groupBy(fn (DeliveryAssignment $assignment) => (
                    $assignment->delivered_at ?? $assignment->failed_at
                )?->toDateString() ?? 'unknown')
                ->map(fn (Collection $assignments, string $date) => [
                    'date' => $date,
                    'completed' => $assignments->count(),
                    'delivered' => $assignments->where('status', 'delivered')->count(),
                    'failed' => $assignments->where('status', 'failed')->count(),
                ])
                ->sortBy('date')
                ->values()
                ->all(),

            'riders' => $rows
                ->groupBy(fn (DeliveryAssignment $assignment) => (
                    $assignment->rider_id ?? $assignment->delivery_staff_id ?? 0
                ))
                ->map(function (Collection $assignments, $riderId): array {
                    $first = $assignments->first();
                    $rider = $first->rider ?? $first->staff;
                    $completed = $assignments->count();
                    $deliveredCount = $assignments->where('status', 'delivered')->count();

                    return [
                        'rider_id' => (int) $riderId ?: null,
                        'rider_name' => $rider?->name ?? 'Unassigned',
                        'completed' => $completed,
                        'delivered' => $deliveredCount,
                        'failed' => $assignments->where('status', 'failed')->count(),
                        'success_rate' => $completed === 0
                            ? 0.0
                            : round(($deliveredCount / $completed) * 100, 2),
                    ];
                })
                ->sortByDesc('completed')
                ->values()
                ->all(),

            'failure_reasons' => $failed
                ->groupBy(fn (DeliveryAssignment $assignment) => (
                    trim((string) $assignment->failure_reason) ?: 'Not specified'
                ))
                ->map(fn (Collection $assignments, string $reason) => [
                    'reason' => $reason,
                    'count' => $assignments->count(),
                ])
                ->sortByDesc('count')
                ->values()
                ->all(),
        ];
    }

    private function applyBranchScope(
        Builder $query,
        User $user,
        ?int $requestedBranchId
    ): ?int {
        if (! $user->isSuperAdmin() && $user->branch_type !== 'main') {
            if (! $user->branch_id) {
                $query->whereRaw('1 = 0');

                return null;
            }

            $query->where('branch_id', $user->branch_id);

            return (int) $user->branch_id;
        }

        if ($requestedBranchId) {
            $query->where('branch_id', $requestedBranchId);
        }

        return $requestedBranchId;
    }

    private function deliveryMinutes(DeliveryAssignment $assignment): ?int
    {
        if (! $assignment->out_for_delivery_at || ! $assignment->delivered_at) {
            return null;
        }

        $minutes = (int) $assignment->out_for_delivery_at
            ->diffInMinutes($assignment->delivered_at, false);

        return $minutes >= 0 ? $minutes : null;
    }
}