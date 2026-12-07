<?php

declare(strict_types=1);

namespace Modules\Shipment\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\CourierStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Shipment\Models\ReturnRun;
use Modules\Shipment\Models\ReturnRunItem;
use Modules\Shipment\Models\Shipment;
use Modules\Shipment\Services\ShipmentReturnService;

final class ReturnRunController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', 'active');
        $search = trim((string) $request->query('search', ''));
        $branchId = (int) $request->query('branch_id', 0);
        if ($branchId <= 0 && ! $this->isHq($request->user())) {
            $branchId = (int) ($request->user()?->branch_id ?? 0);
        }

        $query = ReturnRun::query()
            ->with(['branch:id,name,code', 'rider:id,name,phone'])
            ->when($branchId > 0, fn ($q) => $q->where('branch_id', $branchId))
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($w) use ($search): void {
                    $w->where('run_number', 'like', "%{$search}%")
                        ->orWhereHas('rider', fn ($rq) => $rq->where('name', 'like', "%{$search}%"));
                });
            });

        if ($status === 'active') {
            $query->whereIn('status', ReturnRun::ACTIVE_STATUSES);
        } elseif ($status !== 'all' && $status !== '') {
            $query->where('status', $status);
        }

        $runs = $query->orderByDesc('id')->paginate(20);

        $readyCount = $this->readyShipmentsQuery($branchId)->count();
        $byStatus = ReturnRun::query()
            ->when($branchId > 0, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $todayReturned = ReturnRunItem::query()
            ->where('status', 'returned')
            ->whereDate('returned_at', today())
            ->when($branchId > 0, fn ($q) => $q->whereHas('run', fn ($r) => $r->where('branch_id', $branchId)))
            ->count();

        return ApiResponse::success([
            'runs' => $runs,
            'stats' => [
                'ready' => $readyCount,
                'by_status' => $byStatus,
                'today_returned' => $todayReturned,
            ],
        ]);
    }

    public function ready(Request $request): JsonResponse
    {
        $branchId = (int) $request->query('branch_id', 0);
        if ($branchId <= 0 && ! $this->isHq($request->user())) {
            $branchId = (int) ($request->user()?->branch_id ?? 0);
        }

        $search = trim((string) $request->query('search', ''));
        $merchantId = (int) $request->query('merchant_id', 0);

        $list = $this->readyShipmentsQuery($branchId)
            ->with(['merchant:id,name,code,phone', 'originBranch:id,name,code'])
            ->when($merchantId > 0, fn ($q) => $q->where('merchant_id', $merchantId))
            ->when($search !== '', function ($q) use ($search): void {
                $q->where(function ($w) use ($search): void {
                    $w->where('tracking_number', 'like', "%{$search}%")
                        ->orWhere('receiver_name', 'like', "%{$search}%")
                        ->orWhereHas('merchant', fn ($mq) => $mq->where('name', 'like', "%{$search}%"));
                });
            })
            ->orderBy('merchant_id')
            ->orderByDesc('id')
            ->limit(250)
            ->get();

        return ApiResponse::success($list);
    }

    public function riders(Request $request): JsonResponse
    {
        $branchId = (int) $request->query('branch_id', 0);
        if ($branchId <= 0 && ! $this->isHq($request->user())) {
            $branchId = (int) ($request->user()?->branch_id ?? 0);
        }

        $riders = User::query()
            ->select(['id', 'name', 'phone', 'role', 'branch_id'])
            ->where('is_active', true)
            ->when($branchId > 0, fn ($q) => $q->where('branch_id', $branchId))
            ->where(function ($q): void {
                $q->whereIn('role', ['rider', 'driver', 'branch_staff', 'staff'])
                    ->orWhereHas('roles', fn ($r) => $r->whereIn('name', ['rider', 'driver', 'branch_staff']));
            })
            ->orderBy('name')
            ->limit(150)
            ->get();

        return ApiResponse::success($riders);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shipment_ids' => ['required', 'array', 'min:1'],
            'shipment_ids.*' => ['integer', 'exists:shipments,id'],
            'rider_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'vehicle_type' => ['nullable', 'string', 'max:32'],
            'vehicle_number' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);

        $run = DB::transaction(function () use ($request, $data): ReturnRun {
            $shipments = Shipment::query()
                ->whereIn('id', $data['shipment_ids'])
                ->where('status', CourierStatus::RETURNED_TO_ORIGIN)
                ->lockForUpdate()
                ->get();

            if ($shipments->isEmpty()) {
                throw ValidationException::withMessages([
                    'shipment_ids' => ['No eligible Returned-to-Origin shipments selected.'],
                ]);
            }

            $branchId = (int) ($data['branch_id'] ?? $shipments->first()->origin_branch_id ?? $request->user()?->branch_id ?? 0) ?: null;
            $nextId = ((int) ReturnRun::query()->max('id')) + 1;
            $runNumber = 'RR-' . str_pad((string) $nextId, 4, '0', STR_PAD_LEFT);

            $hasRider = ! empty($data['rider_user_id']);
            $run = ReturnRun::create([
                'run_number' => $runNumber,
                'branch_id' => $branchId,
                'rider_user_id' => $hasRider ? (int) $data['rider_user_id'] : null,
                'vehicle_type' => $data['vehicle_type'] ?? null,
                'vehicle_number' => $data['vehicle_number'] ?? null,
                'status' => $hasRider ? ReturnRun::STATUS_ASSIGNED : ReturnRun::STATUS_OPEN,
                'expected_count' => $shipments->count(),
                'returned_count' => 0,
                'failed_count' => 0,
                'notes' => $data['notes'] ?? null,
                'assigned_at' => $hasRider ? now() : null,
                'created_by' => $request->user()?->id,
            ]);

            $seq = 1;
            foreach ($shipments->sortBy('merchant_id') as $s) {
                ReturnRunItem::create([
                    'return_run_id' => $run->id,
                    'shipment_id' => $s->id,
                    'merchant_id' => $s->merchant_id,
                    'sequence' => $seq++,
                    'status' => 'queued',
                ]);
            }

            return $run->fresh(['branch:id,name,code', 'rider:id,name,phone', 'items.shipment', 'items.merchant:id,name,code,phone,address']);
        });

        return ApiResponse::success($run, "Return Run {$run->run_number} created.", 201);
    }

    public function show(ReturnRun $run): JsonResponse
    {
        $run->load([
            'branch:id,name,code',
            'rider:id,name,phone',
            'items.shipment',
            'items.merchant:id,name,code,phone,address',
        ]);

        return ApiResponse::success($run);
    }

    public function assignRider(Request $request, ReturnRun $run): JsonResponse
    {
        $data = $request->validate([
            'rider_user_id' => ['required', 'integer', 'exists:users,id'],
            'vehicle_type' => ['nullable', 'string', 'max:32'],
            'vehicle_number' => ['nullable', 'string', 'max:64'],
        ]);

        $run->update([
            'rider_user_id' => (int) $data['rider_user_id'],
            'vehicle_type' => $data['vehicle_type'] ?? $run->vehicle_type,
            'vehicle_number' => $data['vehicle_number'] ?? $run->vehicle_number,
            'status' => $run->status === ReturnRun::STATUS_OPEN ? ReturnRun::STATUS_ASSIGNED : $run->status,
            'assigned_at' => $run->assigned_at ?? now(),
        ]);

        return ApiResponse::success($run->fresh(['branch:id,name,code', 'rider:id,name,phone', 'items.shipment', 'items.merchant:id,name,code,phone']), 'Rider assigned to Return Run.');
    }

    public function start(ReturnRun $run): JsonResponse
    {
        if (! $run->rider_user_id) {
            throw ValidationException::withMessages(['rider' => ['Assign a rider before starting the Return Run.']]);
        }

        $run->update([
            'status' => ReturnRun::STATUS_IN_PROGRESS,
            'started_at' => $run->started_at ?? now(),
        ]);

        $run->items()->where('status', 'queued')->update(['status' => 'in_progress']);

        return ApiResponse::success($run->fresh(['branch:id,name,code', 'rider:id,name,phone', 'items.shipment', 'items.merchant:id,name,code,phone']), 'Return Run started.');
    }

    public function markReturned(
        Request $request,
        ReturnRun $run,
        ReturnRunItem $item,
        ShipmentReturnService $returnService
    ): JsonResponse {
        abort_unless((int) $item->return_run_id === (int) $run->id, 404);

        $data = $request->validate([
            'receiver_name' => ['nullable', 'string', 'max:120'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $shipment = $item->shipment;
        if ($shipment && $shipment->status !== CourierStatus::RETURNED_TO_MERCHANT) {
            $returnService->markReturnedToMerchant(
                shipment: $shipment,
                actor: $request->user(),
                data: [
                    'receiver_name' => $data['receiver_name'] ?? $item->merchant?->name ?? 'Store staff',
                    'remarks' => trim("Return Run {$run->run_number}" . (! empty($data['remarks']) ? " — {$data['remarks']}" : '')),
                ]
            );
        }

        $item->update([
            'status' => 'returned',
            'receiver_name' => $data['receiver_name'] ?? $item->merchant?->name ?? 'Store staff',
            'reason' => $data['remarks'] ?? null,
            'returned_at' => now(),
        ]);

        $this->recountRun($run);

        return ApiResponse::success($run->fresh(['branch:id,name,code', 'rider:id,name,phone', 'items.shipment', 'items.merchant:id,name,code,phone']), 'Parcel marked returned to store.');
    }

    public function markFailed(Request $request, ReturnRun $run, ReturnRunItem $item): JsonResponse
    {
        abort_unless((int) $item->return_run_id === (int) $run->id, 404);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $item->update([
            'status' => 'failed',
            'reason' => $data['reason'],
            'failed_at' => now(),
        ]);

        $this->recountRun($run);

        return ApiResponse::success($run->fresh(['branch:id,name,code', 'rider:id,name,phone', 'items.shipment', 'items.merchant:id,name,code,phone']), 'Return stop marked failed (remains at branch).');
    }

    public function completeAll(Request $request, ReturnRun $run, ShipmentReturnService $returnService): JsonResponse
    {
        $data = $request->validate([
            'receiver_name' => ['nullable', 'string', 'max:120'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $pendingItems = $run->items()->with(['shipment', 'merchant'])->whereIn('status', ['queued', 'in_progress'])->get();
        foreach ($pendingItems as $item) {
            if ($item->shipment && $item->shipment->status !== CourierStatus::RETURNED_TO_MERCHANT) {
                $returnService->markReturnedToMerchant(
                    shipment: $item->shipment,
                    actor: $request->user(),
                    data: [
                        'receiver_name' => $data['receiver_name'] ?? $item->merchant?->name ?? 'Store staff',
                        'remarks' => trim("Return Run {$run->run_number}" . (! empty($data['remarks']) ? " — {$data['remarks']}" : '')),
                    ]
                );
            }
            $item->update([
                'status' => 'returned',
                'receiver_name' => $data['receiver_name'] ?? $item->merchant?->name ?? 'Store staff',
                'returned_at' => now(),
            ]);
        }

        $this->recountRun($run);

        return ApiResponse::success($run->fresh(['branch:id,name,code', 'rider:id,name,phone', 'items.shipment', 'items.merchant:id,name,code,phone']), 'All remaining returns handed over to store.');
    }

    public function close(ReturnRun $run): JsonResponse
    {
        $run->update([
            'status' => ReturnRun::STATUS_CLOSED,
            'closed_at' => now(),
        ]);

        return ApiResponse::success($run->fresh(['branch:id,name,code', 'rider:id,name,phone', 'items.shipment', 'items.merchant:id,name,code,phone']), 'Return Run closed.');
    }

    private function recountRun(ReturnRun $run): void
    {
        $items = $run->items()->where('status', '!=', 'removed')->get();
        $returned = $items->where('status', 'returned')->count();
        $failed = $items->where('status', 'failed')->count();
        $pending = $items->whereIn('status', ['queued', 'in_progress'])->count();

        $updates = [
            'expected_count' => $items->count(),
            'returned_count' => $returned,
            'failed_count' => $failed,
        ];

        if ($pending === 0 && ! in_array($run->status, [ReturnRun::STATUS_CLOSED, ReturnRun::STATUS_CANCELLED], true)) {
            $updates['status'] = ReturnRun::STATUS_COMPLETED;
            $updates['completed_at'] = $run->completed_at ?? now();
        }

        $run->update($updates);
    }

    private function readyShipmentsQuery(int $branchId)
    {
        return Shipment::query()
            ->where('status', CourierStatus::RETURNED_TO_ORIGIN)
            ->when($branchId > 0, fn ($q) => $q->where(fn ($w) => $w->where('origin_branch_id', $branchId)->orWhere('current_branch_id', $branchId)))
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')
                    ->from('return_run_items as rri')
                    ->join('return_runs as rr', 'rr.id', '=', 'rri.return_run_id')
                    ->whereColumn('rri.shipment_id', 'shipments.id')
                    ->whereIn('rri.status', ['queued', 'in_progress'])
                    ->whereIn('rr.status', ReturnRun::ACTIVE_STATUSES);
            });
    }

    private function isHq(?User $user): bool
    {
        if (! $user) return false;
        return $user->isSuperAdmin()
            || in_array((string) $user->role, ['main_admin', 'admin', 'hq_admin', 'hq_manager', 'hq_operations_staff', 'transport_manager'], true);
    }
}
