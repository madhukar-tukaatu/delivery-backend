<?php

declare(strict_types=1);

namespace Modules\Pickup\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Pickup\Models\PickupRequest;
use Modules\Pickup\Models\PickupRun;
use Modules\Pickup\Models\PickupRunItem;
use Modules\Pickup\Services\PickupCallbackService;
use Modules\Pickup\Services\PickupRequestService;
use Modules\Shipment\Models\Shipment;

final class AdminPickupController extends Controller
{
    public function __construct(
        private readonly PickupRequestService $pickupRequestService,
        private readonly PickupCallbackService $callbackService,
    ) {
    }

    /*
    |--------------------------------------------------------------------------
    | INDEX 
    |--------------------------------------------------------------------------
    */

    public function index(
        Request $request
    ): JsonResponse {
        $user = $request->user();

        $perPage = min(
            max(
                (int) $request->input('per_page', 20),
                1
            ),
            100
        );

        $page = max(
            (int) $request->input('page', 1),
            1
        );

        $search = trim(
            (string) $request->input('search', '')
        );

        $status = trim(
            (string) $request->input('status', '')
        );

        $dateFrom = trim(
            (string) $request->input('date_from', '')
        );

        $dateTo = trim(
            (string) $request->input('date_to', '')
        );

        $merchantId = (int) $request->input('merchant_id', 0);

        $query = PickupRequest::query()
            ->with([
                'merchant:id,name,code,phone,email,external_store_id,marketplace_id',
                'pickupLocation',
                'assignedStaff:id,name,email,phone,branch_id,role',
                'shipments',
            ]);

        $this->applyBranchScope(
            $query,
            $user
        );

        /*
        |--------------------------------------------------------------------------
        | Search
        |--------------------------------------------------------------------------
        */

        if ($search !== '') {
            $query->where(
                function (Builder $q) use ($search): void {
                    $like = '%' . $search . '%';

                    $q->where(
                        'request_number',
                        'like',
                        $like
                    )
                    ->orWhere(
                        'store_reference',
                        'like',
                        $like
                    )
                    ->orWhere(
                        'pickup_name',
                        'like',
                        $like
                    )
                    ->orWhere(
                        'pickup_phone',
                        'like',
                        $like
                    )
                    ->orWhereHas(
                        'merchant',
                        function (
                            Builder $merchantQuery
                        ) use ($like): void {
                            $merchantQuery
                                ->where(
                                    'name',
                                    'like',
                                    $like
                                )
                                ->orWhere(
                                    'phone',
                                    'like',
                                    $like
                                )
                                ->orWhere(
                                    'email',
                                    'like',
                                    $like
                                );
                        }
                    )
                    ->orWhereHas(
                        'pickupLocation',
                        function (
                            Builder $locationQuery
                        ) use ($like): void {
                            $locationQuery
                                ->where(
                                    'name',
                                    'like',
                                    $like
                                )
                                ->orWhere(
                                    'address',
                                    'like',
                                    $like
                                )
                                ->orWhere(
                                    'phone',
                                    'like',
                                    $like
                                );
                        }
                    );
                }
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Status
        |--------------------------------------------------------------------------
        */

        if ($status !== '') {
            /*
            |--------------------------------------------------------------------------
            | Support a single status ("assigned") or a comma-separated group
            | ("assigned,accepted,started,arrived") so a UI tab can represent a
            | whole phase of the pickup lifecycle.
            |--------------------------------------------------------------------------
            */
            $statuses = array_values(
                array_filter(
                    array_map(
                        'trim',
                        explode(',', $status)
                    ),
                    static fn (string $value): bool => $value !== ''
                )
            );

            if (count($statuses) > 1) {
                $query->whereIn('status', $statuses);
            } else {
                $query->where('status', $statuses[0]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Merchant filter
        |--------------------------------------------------------------------------
        */

        if ($merchantId > 0) {
            $query->where('merchant_id', $merchantId);
        }

        /*
        |--------------------------------------------------------------------------
        | Date range (inclusive) on created_at
        |--------------------------------------------------------------------------
        */

        if ($dateFrom !== '') {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        /*
        |--------------------------------------------------------------------------
        | Order
        |--------------------------------------------------------------------------
        */

        $query
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        /*
        |--------------------------------------------------------------------------
        | Pagination
        |--------------------------------------------------------------------------
        */

        $paginator = $query->paginate(
            $perPage,
            ['*'],
            'page',
            $page
        );

        return ApiResponse::success(
            $paginator,
            'Pickup requests retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | SHOW
    |--------------------------------------------------------------------------
    */

    public function show(
        Request $request,
        PickupRequest $pickup
    ): JsonResponse {
        $this->authorizePickup(
            $request,
            $pickup
        );

        $pickup->load([
            'merchant',
            'pickupLocation',
            'assignedStaff',
            'assignedBy',
            'pickedUpBy',
            'pickupBranch',
            'pickupSubBranch',
            'shipments',
        ]);

        $this->pickupRequestService->attachCustody($pickup);

        return ApiResponse::success(
            $pickup,
            'Pickup request retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | RECONCILE (Fix pickup status)
    |--------------------------------------------------------------------------
    |
    | POST /api/v1/admin/pickups/{pickup}/reconcile
    | { apply: bool, receive_corrected: bool }
    |
    | apply=false (default) only previews. Lines the pickup up with where its
    | parcels really are: closes lines whose parcel already left on a TR,
    | puts wrongly "in transit" parcels back to picked up, then completes the
    | pickup when every line is resolved. Audited.
    |--------------------------------------------------------------------------
    */

    public function reconcile(
        Request $request,
        PickupRequest $pickup
    ): JsonResponse {
        $this->authorizePickup(
            $request,
            $pickup
        );

        $data = $request->validate([
            'apply' => ['nullable', 'boolean'],
            'receive_corrected' => ['nullable', 'boolean'],
        ]);

        $report = $this->pickupRequestService->reconcile(
            pickup: $pickup,
            actorId: (int) $request->user()->id,
            apply: (bool) ($data['apply'] ?? false),
            receiveCorrected: (bool) ($data['receive_corrected'] ?? false),
        );

        $fresh = PickupRequest::query()->findOrFail($pickup->id);
        $fresh->load([
            'merchant',
            'pickupLocation',
            'assignedStaff',
            'assignedBy',
            'pickedUpBy',
            'pickupBranch',
            'pickupSubBranch',
            'shipments',
        ]);
        $this->pickupRequestService->attachCustody($fresh);
        $report['pickup'] = $fresh;

        return ApiResponse::success(
            $report,
            $report['applied']
                ? ($report['changes'] > 0 ? 'Pickup status fixed.' : 'Nothing to fix.')
                : 'Preview only. Nothing changed yet.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | ASSIGNABLE STAFF
    |--------------------------------------------------------------------------
    */

    public function assignableStaff(
        Request $request,
        PickupRequest $pickup
    ): JsonResponse {
        $this->authorizePickup(
            $request,
            $pickup
        );

        $pickupBranchId = $this->pickupBranchId(
            $pickup
        );

        /*
        |--------------------------------------------------------------------------
        | IMPORTANT:
        | Do NOT select sub_branch_id.
        |--------------------------------------------------------------------------
        */

        $query = User::query()
            ->select([
                'id',
                'name',
                'email',
                'phone',
                'branch_id',
                'is_active',
            ])
            ->where(
                'is_active',
                true
            )
            ->whereHas(
                'roles',
                function (
                    Builder $roleQuery
                ): void {
                    $roleQuery->whereIn(
                        'name',
                        [
                            'rider',
                            'pickup_rider',
                            'staff',
                            'delivery_staff',
                        ]
                    );
                }
            );

        if ($pickupBranchId !== null) {
            $query->where(
                'branch_id',
                $pickupBranchId
            );
        }

        $staff = $query
            ->orderBy('name')
            ->get();

        return ApiResponse::success(
            $staff,
            'Assignable staff retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | ASSIGN
    |--------------------------------------------------------------------------
    */

    public function assign(
        Request $request,
        PickupRequest $pickup
    ): JsonResponse {
        $this->authorizePickup(
            $request,
            $pickup
        );

        $validated = $request->validate([
            'staff_id' => [
                'required',
                'integer',
                'exists:users,id',
            ],
        ]);

        /*
        |--------------------------------------------------------------------------
        | IMPORTANT:
        | Do NOT select sub_branch_id.
        |--------------------------------------------------------------------------
        */

        $staff = User::query()
            ->select([
                'id',
                'name',
                'email',
                'phone',
                'branch_id',
                'is_active',
            ])
            ->whereKey(
                $validated['staff_id']
            )
            ->where(
                'is_active',
                true
            )
            ->first();

        if (! $staff) {
            return ApiResponse::error(
                'Selected staff member is not active or does not exist.',
                422
            );
        }

        if (! $staff->hasAnyRole([
            'rider',
            'pickup_rider',
            'staff',
            'delivery_staff',
        ])) {
            return ApiResponse::error(
                'Selected staff member cannot be assigned to a pickup.',
                422
            );
        }

        $pickupBranchId = $this->pickupBranchId(
            $pickup
        );

        if (
            $pickupBranchId !== null
            &&
            $staff->branch_id !== null
            &&
            (int) $staff->branch_id !==
            (int) $pickupBranchId
        ) {
            return ApiResponse::error(
                'The selected staff member does not belong to the pickup branch.',
                422
            );
        }

        $updatedPickup =
            $this->pickupRequestService->assign(
                $pickup,
                $staff,
                $request->user()
            );

        $updatedPickup->load([
            'merchant',
            'pickupLocation',
            'assignedStaff',
            'assignedBy',
            'pickedUpBy',
            'shipments',
        ]);

        return ApiResponse::success(
            $updatedPickup,
            'Pickup assigned successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | TRANSFER
    |--------------------------------------------------------------------------
    */

    public function transfer(
        Request $request,
        PickupRequest $pickup
    ): JsonResponse {
        $this->authorizePickup(
            $request,
            $pickup
        );

        $validated = $request->validate([
            'staff_id' => [
                'required',
                'integer',
                'exists:users,id',
            ],

            'remarks' => [
                'nullable',
                'string',
                'max:2000',
            ],
        ]);

        $staff = User::query()
            ->select([
                'id',
                'name',
                'email',
                'phone',
                'branch_id',
                'is_active',
            ])
            ->whereKey(
                $validated['staff_id']
            )
            ->where(
                'is_active',
                true
            )
            ->first();

        if (! $staff) {
            return ApiResponse::error(
                'Selected staff member is not active or does not exist.',
                422
            );
        }

        if (! $staff->hasAnyRole([
            'rider',
            'pickup_rider',
            'staff',
            'delivery_staff',
        ])) {
            return ApiResponse::error(
                'Selected staff member cannot receive a pickup transfer.',
                422
            );
        }

        $pickupBranchId = $this->pickupBranchId(
            $pickup
        );

        if (
            $pickupBranchId !== null
            &&
            $staff->branch_id !== null
            &&
            (int) $staff->branch_id !==
            (int) $pickupBranchId
        ) {
            return ApiResponse::error(
                'The selected staff member does not belong to the pickup branch.',
                422
            );
        }

        $updatedPickup =
            $this->pickupRequestService->transfer(
                $pickup,
                $staff,
                $request->user(),
                trim(
                    (string) (
                        $validated['remarks']
                        ?? 'Pickup transferred.'
                    )
                )
            );

        $updatedPickup->load([
            'merchant',
            'pickupLocation',
            'assignedStaff',
            'assignedBy',
            'pickedUpBy',
            'shipments',
        ]);

        return ApiResponse::success(
            $updatedPickup,
            'Pickup transferred successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | FAIL
    |--------------------------------------------------------------------------
    */

    public function fail(
        Request $request,
        PickupRequest $pickup
    ): JsonResponse {
        $this->authorizePickup(
            $request,
            $pickup
        );

        $validated = $request->validate([
            'reason' => [
                'required',
                'string',
                'max:2000',
            ],
        ]);

        $updatedPickup =
            $this->pickupRequestService->fail(
                $pickup,
                $request->user(),
                $validated['reason']
            );

        $updatedPickup->load([
            'merchant',
            'pickupLocation',
            'assignedStaff',
            'assignedBy',
            'pickedUpBy',
            'shipments',
        ]);

        return ApiResponse::success(
            $updatedPickup,
            'Pickup marked as failed successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | RECEIVE SHIPMENT
    |--------------------------------------------------------------------------
    |
    | POST:
    | /api/v1/admin/pickups/{pickup}/shipments/{shipment}/receive
    |--------------------------------------------------------------------------
    */

    public function receiveShipment(
        Request $request,
        PickupRequest $pickup,
        int $shipment
    ): JsonResponse {
        $this->authorizePickup(
            $request,
            $pickup
        );

        /*
        |--------------------------------------------------------------------------
        | FIX:
        |
        | Route gives us shipment ID.
        | Service requires Shipment model.
        |--------------------------------------------------------------------------
        */

        $shipmentModel = Shipment::query()
            ->whereKey($shipment)
            ->first();

        if (! $shipmentModel) {
            return ApiResponse::error(
                'Shipment not found.',
                404
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Make sure shipment belongs to pickup.
        |--------------------------------------------------------------------------
        */

        $belongsToPickup =
            $pickup->activeShipments()
                ->where(
                    'shipment_id',
                    $shipmentModel->id
                )
                ->exists();

        if (! $belongsToPickup) {
            return ApiResponse::error(
                'Shipment does not belong to this pickup request.',
                422
            );
        }

        $weightData = $request->validate([
            'actual_weight' => ['sometimes', 'nullable', 'numeric', 'min:0.01'],
            'weight' => ['sometimes', 'nullable', 'numeric', 'min:0.01'],
            'length_cm' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'width_cm' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'height_cm' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);

        $updatedItem =
            $this->pickupRequestService->receiveShipment(
                $pickup,
                $shipmentModel,
                $request->user(),
                $weightData
            );

        $pickup->load([
            'merchant',
            'pickupLocation',
            'assignedStaff',
            'assignedBy',
            'pickedUpBy',
            'shipments',
        ]);

        $pickup->refresh()->load('shipments');
        $this->pickupRequestService->attachCustody($pickup);

        return ApiResponse::success(
            [
                'pickup' => $pickup,
                'shipment' => $updatedItem->shipment,
                'pickup_shipment' => $updatedItem,
            ],
            'Shipment received successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | REJECT SHIPMENT (branch verification discrepancy)
    |--------------------------------------------------------------------------
    */

    public function rejectShipment(
        Request $request,
        PickupRequest $pickup,
        int $shipment
    ): JsonResponse {
        $this->authorizePickup(
            $request,
            $pickup
        );

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'type' => ['nullable', 'string', 'in:missing,damaged,mismatch,other'],
        ]);

        $shipmentModel = Shipment::query()
            ->whereKey($shipment)
            ->first();

        if (! $shipmentModel) {
            return ApiResponse::error(
                'Shipment not found.',
                404
            );
        }

        $belongsToPickup =
            $pickup->activeShipments()
                ->where(
                    'shipment_id',
                    $shipmentModel->id
                )
                ->exists();

        if (! $belongsToPickup) {
            return ApiResponse::error(
                'Shipment does not belong to this pickup request.',
                422
            );
        }

        $updatedItem =
            $this->pickupRequestService->rejectShipment(
                $pickup,
                $shipmentModel,
                $request->user(),
                $validated['reason'],
                $validated['type'] ?? 'other'
            );

        $pickup->load([
            'merchant',
            'pickupLocation',
            'assignedStaff',
            'assignedBy',
            'pickedUpBy',
            'shipments',
        ]);

        $pickup->refresh()->load('shipments');
        $this->pickupRequestService->attachCustody($pickup);

        return ApiResponse::success(
            [
                'pickup' => $pickup,
                'shipment' => $updatedItem->shipment,
                'pickup_shipment' => $updatedItem,
            ],
            'Shipment rejected at origin branch.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | DETACH UNCOLLECTED SHIPMENT
    |--------------------------------------------------------------------------
    */

    public function detachShipment(
        Request $request,
        PickupRequest $pickup,
        int $shipment
    ): JsonResponse {
        $this->authorizePickup($request, $pickup);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $shipmentModel = Shipment::query()->whereKey($shipment)->first();
        if (! $shipmentModel) {
            return ApiResponse::error('Shipment not found.', 404);
        }

        $updatedPickup = $this->pickupRequestService->detachUncollectedShipment(
            pickup: $pickup,
            shipment: $shipmentModel,
            actor: $request->user(),
            reason: trim((string) ($validated['reason'] ?? '')) ?: 'Detached by branch manager (not collected)'
        );

        $this->pickupRequestService->attachCustody($updatedPickup);

        return ApiResponse::success(
            ['pickup' => $updatedPickup],
            'Uncollected shipment detached from pickup.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | RESEND CALLBACK
    |--------------------------------------------------------------------------
    |
    | POST:
    | /api/v1/admin/pickups/{pickup}/resend-callback
    |
    | Body:
    |   event       (required) one of PickupCallbackService::RESENDABLE_EVENTS
    |   shipment_id  (required only for shipment.* events)
    |
    | Re-queues a pickup callback to the store partner using the pickup's
    | current state. Useful when a callback previously failed (e.g. the store
    | returned 422) and needs to be replayed after the issue is resolved.
    |--------------------------------------------------------------------------
    */

    public function resendCallback(
        Request $request,
        PickupRequest $pickup
    ): JsonResponse {
        $this->authorizePickup(
            $request,
            $pickup
        );

        $validated = $request->validate([
            'event' => [
                'required',
                'string',
                'in:' . implode(
                    ',',
                    PickupCallbackService::RESENDABLE_EVENTS
                ),
            ],

            'shipment_id' => [
                'nullable',
                'integer',
                'exists:shipments,id',
            ],
        ]);

        $event = $validated['event'];

        $shipmentModel = null;

        /*
        |--------------------------------------------------------------------------
        | Shipment-scoped events need a shipment that belongs to this pickup.
        |--------------------------------------------------------------------------
        */
        if (str_starts_with($event, 'shipment.')) {
            if (empty($validated['shipment_id'])) {
                return ApiResponse::error(
                    'A shipment_id is required to resend a shipment event.',
                    422
                );
            }

            $shipmentModel = Shipment::query()
                ->whereKey($validated['shipment_id'])
                ->first();

            if (! $shipmentModel) {
                return ApiResponse::error(
                    'Shipment not found.',
                    404
                );
            }

            $belongsToPickup = $pickup->shipments()
                ->where(
                    'shipment_id',
                    $shipmentModel->id
                )
                ->exists();

            if (! $belongsToPickup) {
                return ApiResponse::error(
                    'Shipment does not belong to this pickup request.',
                    422
                );
            }
        }

        $pickup->load([
            'merchant',
            'pickupLocation',
            'assignedStaff',
            'shipments',
        ]);

        $this->callbackService->resend(
            pickup: $pickup,
            event: $event,
            shipment: $shipmentModel
        );

        return ApiResponse::success(
            [
                'event' => $event,
                'pickup_id' => $pickup->id,
                'shipment_id' => $shipmentModel?->id,
            ],
            'Callback re-queued successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | SUMMARY / REPORTS
    |--------------------------------------------------------------------------
    |
    | GET /api/v1/admin/pickups/summary
    |
    | Optional query params: date_from, date_to, merchant_id.
    |
    | Returns:
    |  - total
    |  - by_status: { requested: n, assigned: n, ... }
    |  - by_merchant: [ { merchant_id, merchant_name, total, by_status } ]
    |--------------------------------------------------------------------------
    */

    public function summary(
        Request $request
    ): JsonResponse {
        $user = $request->user();

        $dateFrom = trim((string) $request->input('date_from', ''));
        $dateTo = trim((string) $request->input('date_to', ''));
        $merchantId = (int) $request->input('merchant_id', 0);

        $base = PickupRequest::query();

        $this->applyBranchScope($base, $user);

        if ($merchantId > 0) {
            $base->where('merchant_id', $merchantId);
        }

        if ($dateFrom !== '') {
            $base->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $base->whereDate('created_at', '<=', $dateTo);
        }

        /*
        |--------------------------------------------------------------------------
        | Counts by status
        |--------------------------------------------------------------------------
        */

        $byStatusRows = (clone $base)
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $byStatus = [];

        foreach ($byStatusRows as $statusKey => $count) {
            $byStatus[(string) $statusKey] = (int) $count;
        }

        $total = array_sum($byStatus);

        /*
        |--------------------------------------------------------------------------
        | Counts by merchant (with per-status breakdown)
        |--------------------------------------------------------------------------
        */

        $merchantRows = (clone $base)
            ->select(
                'merchant_id',
                'status',
                DB::raw('COUNT(*) as total')
            )
            ->groupBy('merchant_id', 'status')
            ->get();

        $merchantMap = [];

        foreach ($merchantRows as $row) {
            $mid = (int) $row->merchant_id;

            if (! isset($merchantMap[$mid])) {
                $merchantMap[$mid] = [
                    'merchant_id' => $mid,
                    'merchant_name' => null,
                    'total' => 0,
                    'by_status' => [],
                ];
            }

            $merchantMap[$mid]['by_status'][(string) $row->status] = (int) $row->total;
            $merchantMap[$mid]['total'] += (int) $row->total;
        }

        /*
        | Resolve merchant names in one query.
        */
        if (! empty($merchantMap)) {
            $names = DB::table('merchants')
                ->whereIn('id', array_keys($merchantMap))
                ->pluck('name', 'id');

            foreach ($merchantMap as $mid => &$entry) {
                $entry['merchant_name'] = $names[$mid] ?? ('Merchant #' . $mid);
            }
            unset($entry);
        }

        $byMerchant = array_values($merchantMap);

        usort(
            $byMerchant,
            static fn (array $a, array $b): int => $b['total'] <=> $a['total']
        );

        return ApiResponse::success(
            [
                'total' => $total,
                'by_status' => $byStatus,
                'by_merchant' => $byMerchant,
                'filters' => [
                    'date_from' => $dateFrom ?: null,
                    'date_to' => $dateTo ?: null,
                    'merchant_id' => $merchantId ?: null,
                ],
            ],
            'Pickup summary retrieved successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | BRANCH SCOPE
    |--------------------------------------------------------------------------
    */

    private function applyBranchScope(
        Builder $query,
        ?User $user
    ): void {
        if ($user === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($this->isGlobalAdmin($user)) {
            return;
        }

        $branchId = $this->userBranchId(
            $user
        );

        if ($branchId === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(
            'pickup_branch_id',
            $branchId
        );
    }

    /*
    |--------------------------------------------------------------------------
    | AUTHORIZE
    |--------------------------------------------------------------------------
    */

    private function authorizePickup(
        Request $request,
        PickupRequest $pickup
    ): void {
        $user = $request->user();

        if ($user === null) {
            abort(
                401,
                'Unauthenticated.'
            );
        }

        if ($this->isGlobalAdmin($user)) {
            return;
        }

        $userBranchId = $this->userBranchId(
            $user
        );

        $pickupBranchId = $this->pickupBranchId(
            $pickup
        );

        if (
            $userBranchId === null
            ||
            $pickupBranchId === null
            ||
            (int) $userBranchId !==
            (int) $pickupBranchId
        ) {
            abort(
                403,
                'You are not authorized to access this pickup.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | GLOBAL ADMIN
    |--------------------------------------------------------------------------
    */

    private function isGlobalAdmin(
        User $user
    ): bool {
        if ($user->isSuperAdmin() || (method_exists($user, 'isHqUser') && $user->isHqUser())) {
            return true;
        }

        return $user->hasAnyRole([
            'super_admin',
            'admin',
            'main_admin',
            'hq_admin',
            'hq_manager',
            'hq_operations_staff',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | USER BRANCH
    |--------------------------------------------------------------------------
    |
    | ONLY branch_id.
    |--------------------------------------------------------------------------
    */

    private function userBranchId(
        User $user
    ): ?int {
        if ($user->branch_id === null) {
            return null;
        }

        return (int) $user->branch_id;
    }

    /*
    |--------------------------------------------------------------------------
    | PICKUP BRANCH
    |--------------------------------------------------------------------------
    */

    private function pickupBranchId(
        PickupRequest $pickup
    ): ?int {
        if (
            $pickup->pickup_branch_id === null
        ) {
            return null;
        }

        return (int) $pickup->pickup_branch_id;
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE / DELETE IMPACT / DESTROY
    |--------------------------------------------------------------------------
    */

    public function update(Request $request, PickupRequest $pickup): JsonResponse
    {
        $user = $request->user();
        if (! $this->isHqOrAdmin($user)) {
            $branchId = $this->userBranchId($user);
            if (! $branchId || $this->pickupBranchId($pickup) !== $branchId) {
                return ApiResponse::error('Forbidden for this branch pickup.', 403);
            }
        }

        $data = $request->validate([
            'pickup_name' => ['nullable', 'string', 'max:150'],
            'pickup_phone' => ['nullable', 'string', 'max:40'],
            'pickup_address' => ['nullable', 'string', 'max:500'],
            'pickup_area' => ['nullable', 'string', 'max:120'],
            'pickup_city' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'parcel_quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $pickup->update(array_filter($data, fn ($v) => $v !== null));

        return ApiResponse::success(
            $pickup->fresh(['merchant', 'pickupLocation', 'assignedStaff', 'shipments']),
            'Pickup request updated.'
        );
    }

    public function deleteImpact(Request $request, PickupRequest $pickup): JsonResponse
    {
        $user = $request->user();
        if (! $this->isHqOrAdmin($user)) {
            $branchId = $this->userBranchId($user);
            if (! $branchId || $this->pickupBranchId($pickup) !== $branchId) {
                return ApiResponse::error('Forbidden for this branch pickup.', 403);
            }
        }

        $shipmentsCount = $pickup->shipments()->count();
        $run = $pickup->pickup_run_id ? PickupRun::query()->find($pickup->pickup_run_id) : null;

        $blocking = [];
        $warnings = [];

        if (in_array((string) $pickup->status, ['picked_up', 'received', 'completed'], true)) {
            $blocking[] = "Pickup {$pickup->request_number} is already {$pickup->status}.";
        }
        if ($run && in_array((string) $run->status, ['in_progress', 'closed'], true)) {
            $blocking[] = "Pickup Run {$run->run_number} is {$run->status}.";
        } elseif ($run) {
            $warnings[] = "Pickup will be removed from Pickup Run {$run->run_number} and run counts recalculated.";
        }
        if ($shipmentsCount > 0) {
            $warnings[] = "{$shipmentsCount} linked shipment(s) will be detached from this pickup request (shipments themselves are preserved).";
        }

        return ApiResponse::success([
            'can_delete' => empty($blocking),
            'requires_force' => ! empty($blocking),
            'blocking_reasons' => $blocking,
            'warnings' => $warnings,
            'impact' => [
                'shipments_count' => $shipmentsCount,
                'pickup_run' => $run ? ['id' => $run->id, 'run_number' => $run->run_number, 'status' => $run->status] : null,
            ],
        ]);
    }

    public function destroy(Request $request, PickupRequest $pickup): JsonResponse
    {
        $user = $request->user();
        if (! $this->isHqOrAdmin($user)) {
            $branchId = $this->userBranchId($user);
            if (! $branchId || $this->pickupBranchId($pickup) !== $branchId) {
                return ApiResponse::error('Forbidden for this branch pickup.', 403);
            }
        }

        $force = $request->boolean('force', false);
        if (in_array((string) $pickup->status, ['picked_up', 'received', 'completed'], true) && ! ($force && $user->isSuperAdmin())) {
            return ApiResponse::error("Cannot delete pickup in status {$pickup->status} without Super Admin force delete.", 422);
        }

        DB::transaction(function () use ($pickup): void {
            if (\Illuminate\Support\Facades\Schema::hasTable('pickup_request_shipments')) {
                DB::table('pickup_request_shipments')->where('pickup_request_id', $pickup->id)->delete();
            }

            if ($pickup->pickup_run_id) {
                $runId = (int) $pickup->pickup_run_id;
                PickupRunItem::query()->where('pickup_request_id', $pickup->id)->delete();
                if ($run = PickupRun::query()->find($runId)) {
                    $active = $run->items()->where('status', '!=', PickupRunItem::STATUS_REMOVED)->get();
                    $run->update([
                        'expected_count' => $active->count(),
                        'picked_up_count' => $active->where('status', PickupRunItem::STATUS_PICKED_UP)->count(),
                        'failed_count' => $active->where('status', PickupRunItem::STATUS_FAILED)->count(),
                    ]);
                }
            }

            $pickup->delete();
        });

        return ApiResponse::success(null, 'Pickup request deleted.');
    }
}