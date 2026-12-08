<?php

declare(strict_types=1);

namespace Modules\Pickup\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Modules\Pickup\Http\Requests\AddShipmentToPickupRequest;
use Modules\Pickup\Http\Requests\AssignPickupRequest;
use Modules\Pickup\Http\Requests\CollectShipmentRequest;
use Modules\Pickup\Http\Requests\FailPickupRequest;
use Modules\Pickup\Http\Requests\RejectShipmentRequest;
use Modules\Pickup\Http\Requests\TransferPickupRequest;
use Modules\Pickup\Models\PickupRequest as PickupRequestModel;
use Modules\Pickup\Services\PickupRequestService;
use Modules\Shipment\Models\Shipment;

final class PickupController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | INDEX
    |--------------------------------------------------------------------------
    */

    public function index(Request $request)
    {
        $user = $request->user();

        $query = PickupRequestModel::query()
            ->with([
                'merchant',
                'branch',
                'subBranch',
                'pickupBranch',
                'pickupSubBranch',
                'pickupLocation',
                'assignedStaff',
                'assignedBy',
                'pickedUpBy',
                'shipments',
            ]);

        /*
        |--------------------------------------------------------------------------
        | SUPER ADMIN / MAIN ADMIN
        |--------------------------------------------------------------------------
        */

        if (
            $user->isSuperAdmin()
            ||
            (method_exists($user, 'isHqUser') && $user->isHqUser())
            ||
            $user->hasAnyRole(['main_admin', 'hq_admin', 'hq_manager', 'hq_operations_staff'])
        ) {
            /*
             * Global access.
             */
        }

        /*
        |--------------------------------------------------------------------------
        | MERCHANT
        |--------------------------------------------------------------------------
        */

        elseif ($user->hasRole('merchant')) {
            $merchantId = (int) $user->merchant_id;

            if ($merchantId <= 0) {
                return ApiResponse::success([
                    'data' => [],
                    'current_page' => 1,
                    'per_page' => 20,
                    'total' => 0,
                ]);
            }

            $query->where(
                'merchant_id',
                $merchantId
            );
        }

        /*
        |--------------------------------------------------------------------------
        | BRANCH MANAGER
        |--------------------------------------------------------------------------
        */

        elseif (
            $user->hasRole('branch_manager')
            ||
            $user->hasRole('sub_branch_manager')
        ) {
            $branchId = (int) $user->branch_id;

            if ($branchId <= 0) {
                return ApiResponse::success([
                    'data' => [],
                    'current_page' => 1,
                    'per_page' => 20,
                    'total' => 0,
                ]);
            }

            $query->where(function ($q) use ($branchId): void {
                $q->where(
                    'pickup_branch_id',
                    $branchId
                )
                    ->orWhere(
                        'pickup_sub_branch_id',
                        $branchId
                    )
                    ->orWhere(
                        'branch_id',
                        $branchId
                    )
                    ->orWhere(
                        'sub_branch_id',
                        $branchId
                    );
            });
        }

        /*
        |--------------------------------------------------------------------------
        | RIDER
        |--------------------------------------------------------------------------
        */

        else {
            $query->where(
                'assigned_to',
                $user->id
            );
        }

        /*
        |--------------------------------------------------------------------------
        | STATUS
        |--------------------------------------------------------------------------
        */

        if ($request->filled('status')) {
            $query->where(
                'status',
                $request->string('status')->toString()
            );
        }

        /*
        |--------------------------------------------------------------------------
        | SEARCH
        |--------------------------------------------------------------------------
        */

        if ($request->filled('search')) {
            $search = trim(
                $request->string('search')->toString()
            );

            if ($search !== '') {
                $query->where(function ($q) use ($search): void {
                    $q->where(
                        'request_number',
                        'like',
                        "%{$search}%"
                    )
                        ->orWhere(
                            'store_reference',
                            'like',
                            "%{$search}%"
                        )
                        ->orWhere(
                            'pickup_name',
                            'like',
                            "%{$search}%"
                        )
                        ->orWhere(
                            'pickup_phone',
                            'like',
                            "%{$search}%"
                        );
                });
            }
        }

        /*
        |--------------------------------------------------------------------------
        | ADMIN BRANCH FILTER
        |--------------------------------------------------------------------------
        */

        if (
            $request->filled('branch_id')
            &&
            (
                $user->isSuperAdmin()
                ||
                (method_exists($user, 'isHqUser') && $user->isHqUser())
                ||
                $user->hasAnyRole(['main_admin', 'hq_admin', 'hq_manager', 'hq_operations_staff'])
            )
        ) {
            $branchId = (int) $request->input('branch_id');

            $query->where(function ($q) use ($branchId): void {
                $q->where(
                    'pickup_branch_id',
                    $branchId
                )
                    ->orWhere(
                        'pickup_sub_branch_id',
                        $branchId
                    )
                    ->orWhere(
                        'branch_id',
                        $branchId
                    )
                    ->orWhere(
                        'sub_branch_id',
                        $branchId
                    );
            });
        }

        /*
        |--------------------------------------------------------------------------
        | SUB BRANCH FILTER
        |--------------------------------------------------------------------------
        */

        if ($request->filled('sub_branch_id')) {
            $subBranchId = (int) $request->input(
                'sub_branch_id'
            );

            $query->where(function ($q) use ($subBranchId): void {
                $q->where(
                    'pickup_sub_branch_id',
                    $subBranchId
                )
                    ->orWhere(
                        'sub_branch_id',
                        $subBranchId
                    );
            });
        }

        /*
        |--------------------------------------------------------------------------
        | RIDER FILTER
        |--------------------------------------------------------------------------
        */

        if ($request->filled('assigned_to')) {
            $query->where(
                'assigned_to',
                (int) $request->input('assigned_to')
            );
        }

        /*
        |--------------------------------------------------------------------------
        | PAGINATION
        |--------------------------------------------------------------------------
        */

        $perPage = min(
            max(
                (int) $request->input('per_page', 20),
                1
            ),
            100
        );

        return ApiResponse::success(
            $query
                ->latest('id')
                ->paginate($perPage)
        );
    }


    /*
    |--------------------------------------------------------------------------
    | SHOW
    |--------------------------------------------------------------------------
    */

    public function show(
        Request $request,
        PickupRequestModel $pickup,
        PickupRequestService $service
    ) {
        $this->authorizePickupView(
            $request,
            $pickup
        );

        return ApiResponse::success(
            $service->attachCustody(
                $service->get($pickup)
            )
        );
    }


    /*
    |--------------------------------------------------------------------------
    | ADD SHIPMENT
    |--------------------------------------------------------------------------
    */

    public function addShipment(
        AddShipmentToPickupRequest $request,
        PickupRequestService $service
    ) {
        $shipment = Shipment::query()
            ->whereKey(
                $request->validated('shipment_id')
            )
            ->firstOrFail();

        $this->authorizeMerchantShipment(
            $request,
            $shipment
        );

        $item = $service->attachShipment(
            shipment: $shipment,
            userId: $request->user()->id,
            remarks: $request->validated('remarks')
        );

        return ApiResponse::success(
            $item->load([
                'pickupRequest',
                'shipment',
            ]),
            'Shipment added to pickup request successfully.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | ASSIGN
    |--------------------------------------------------------------------------
    */

    public function assign(
        AssignPickupRequest $request,
        PickupRequestModel $pickup,
        PickupRequestService $service
    ) {
        $this->authorizeManagement(
            $request,
            $pickup
        );

        $staff = User::query()
            ->findOrFail(
                $request->validated('staff_id')
            );

        $pickup = $service->assign(
            pickup: $pickup,
            staff: $staff,
            assignedBy: $request->user()
        );

        return ApiResponse::success(
            $pickup,
            'Pickup rider assigned successfully.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | TRANSFER
    |--------------------------------------------------------------------------
    */

    public function transfer(
        TransferPickupRequest $request,
        PickupRequestModel $pickup,
        PickupRequestService $service
    ) {
        $this->authorizeManagement(
            $request,
            $pickup
        );

        $staff = User::query()
            ->findOrFail(
                $request->validated('staff_id')
            );

        $pickup = $service->transfer(
            pickup: $pickup,
            newStaff: $staff,
            transferredBy: $request->user(),
            reason: $request->validated('reason')
        );

        return ApiResponse::success(
            $pickup,
            'Pickup transferred successfully.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | ACCEPT
    |--------------------------------------------------------------------------
    */

    public function accept(
        Request $request,
        PickupRequestModel $pickup,
        PickupRequestService $service
    ) {
        $pickup = $service->accept(
            pickup: $pickup,
            user: $request->user()
        );

        return ApiResponse::success(
            $pickup,
            'Pickup accepted by rider.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | START
    |--------------------------------------------------------------------------
    */

    public function start(
        Request $request,
        PickupRequestModel $pickup,
        PickupRequestService $service
    ) {
        $pickup = $service->start(
            pickup: $pickup,
            user: $request->user()
        );

        return ApiResponse::success(
            $pickup,
            'Rider has started the pickup.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | ARRIVE
    |--------------------------------------------------------------------------
    */

    public function arrive(
        Request $request,
        PickupRequestModel $pickup,
        PickupRequestService $service
    ) {
        $pickup = $service->arrive(
            pickup: $pickup,
            user: $request->user()
        );

        return ApiResponse::success(
            $pickup,
            'Rider arrival recorded.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | COLLECT SHIPMENT
    |--------------------------------------------------------------------------
    */

    public function collectShipment(
        CollectShipmentRequest $request,
        PickupRequestModel $pickup,
        Shipment $shipment,
        PickupRequestService $service
    ) {
        $item = $service->collectShipment(
            pickup: $pickup,
            shipment: $shipment,
            user: $request->user(),
            remarks: $request->validated('remarks')
        );

        return ApiResponse::success(
            $item,
            'Shipment collected successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | DETACH UNCOLLECTED / MISSING SHIPMENT
    |--------------------------------------------------------------------------
    */

    public function detachShipment(
        Request $request,
        PickupRequestModel $pickup,
        Shipment $shipment,
        PickupRequestService $service
    ) {
        $validated = $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $updated = $service->detachUncollectedShipment(
            pickup: $pickup,
            shipment: $shipment,
            actor: $request->user(),
            reason: trim((string) ($validated['reason'] ?? '')) ?: 'Parcel missing / not ready at merchant'
        );

        return ApiResponse::success(
            $updated,
            'Uncollected shipment detached from pickup.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | COMPLETE
    |--------------------------------------------------------------------------
    */

    public function startTransit(
        Request $request,
        PickupRequestModel $pickup,
        PickupRequestService $service
    ) {
        $pickup = $service->startTransit(
            pickup: $pickup,
            user: $request->user()
        );

        return ApiResponse::success(
            $pickup,
            'Pickup completed successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | CANCEL
    |--------------------------------------------------------------------------
    */

    public function cancel(
        Request $request,
        PickupRequestModel $pickup,
        PickupRequestService $service
    ) {
        $validated = $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        $pickup = $service->cancelByRider(
            pickup: $pickup,
            user: $request->user(),
            reason: $validated['reason']
        );

        return ApiResponse::success(
            $pickup,
            'Pickup cancelled successfully.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | RECEIVE
    |--------------------------------------------------------------------------
    */

    public function receiveShipment(
        Request $request,
        PickupRequestModel $pickup,
        Shipment $shipment,
        PickupRequestService $service
    ) {
        $this->authorizePickupView(
            $request,
            $pickup
        );

        $item = $service->receiveShipment(
            pickup: $pickup,
            shipment: $shipment,
            staff: $request->user()
        );

        return ApiResponse::success(
            $item,
            'Shipment received at origin branch successfully.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | REJECT (branch verification discrepancy)
    |--------------------------------------------------------------------------
    */

    public function rejectShipment(
        RejectShipmentRequest $request,
        PickupRequestModel $pickup,
        Shipment $shipment,
        PickupRequestService $service
    ) {
        $this->authorizePickupView(
            $request,
            $pickup
        );

        $item = $service->rejectShipment(
            pickup: $pickup,
            shipment: $shipment,
            staff: $request->user(),
            reason: $request->validated('reason'),
            type: $request->rejectionType()
        );

        return ApiResponse::success(
            $item,
            'Shipment rejected at origin branch.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | FAIL
    |--------------------------------------------------------------------------
    */

    public function fail(
        FailPickupRequest $request,
        PickupRequestModel $pickup,
        PickupRequestService $service
    ) {
        $pickup = $service->fail(
            pickup: $pickup,
            user: $request->user(),
            reason: $request->validated('reason')
        );

        return ApiResponse::success(
            $pickup,
            'Pickup marked as failed.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | VIEW AUTHORIZATION
    |--------------------------------------------------------------------------
    */

    private function authorizePickupView(
        Request $request,
        PickupRequestModel $pickup
    ): void {
        $user = $request->user();

        if (
            $user->isSuperAdmin()
            ||
            (method_exists($user, 'isHqUser') && $user->isHqUser())
            ||
            $user->hasAnyRole(['main_admin', 'hq_admin', 'hq_manager', 'hq_operations_staff'])
        ) {
            return;
        }

        if ($user->hasRole('merchant')) {
            abort_unless(
                (int) $pickup->merchant_id
                ===
                (int) $user->merchant_id,
                403
            );

            return;
        }

        if (
            $user->hasRole('branch_manager')
            ||
            $user->hasRole('sub_branch_manager')
        ) {
            $branchId = (int) $user->branch_id;

            abort_unless(
                $branchId === (int) $pickup->pickup_branch_id
                ||
                $branchId === (int) $pickup->pickup_sub_branch_id
                ||
                $branchId === (int) $pickup->branch_id
                ||
                $branchId === (int) $pickup->sub_branch_id,
                403
            );

            return;
        }

        abort_unless(
            (int) $pickup->assigned_to
            ===
            (int) $user->id,
            403
        );
    }


    /*
    |--------------------------------------------------------------------------
    | MANAGEMENT AUTHORIZATION
    |--------------------------------------------------------------------------
    */

    private function authorizeManagement(
        Request $request,
        PickupRequestModel $pickup
    ): void {
        $user = $request->user();

        if (
            $user->isSuperAdmin()
            ||
            (method_exists($user, 'isHqUser') && $user->isHqUser())
            ||
            $user->hasAnyRole(['main_admin', 'hq_admin', 'hq_manager', 'hq_operations_staff'])
        ) {
            return;
        }

        if (
            $user->hasRole('branch_manager')
            ||
            $user->hasRole('sub_branch_manager')
        ) {
            $branchId = (int) $user->branch_id;

            abort_unless(
                $branchId === (int) $pickup->pickup_branch_id
                ||
                $branchId === (int) $pickup->pickup_sub_branch_id
                ||
                $branchId === (int) $pickup->branch_id
                ||
                $branchId === (int) $pickup->sub_branch_id,
                403
            );

            return;
        }

        abort(403);
    }


    /*
    |--------------------------------------------------------------------------
    | MERCHANT SHIPMENT AUTHORIZATION
    |--------------------------------------------------------------------------
    */

    private function authorizeMerchantShipment(
        Request $request,
        Shipment $shipment
    ): void {
        $user = $request->user();

        if (
            $user->isSuperAdmin()
            ||
            (method_exists($user, 'isHqUser') && $user->isHqUser())
            ||
            $user->hasAnyRole(['main_admin', 'hq_admin', 'hq_manager', 'hq_operations_staff'])
        ) {
            return;
        }

        abort_unless(
            $user->hasRole('merchant'),
            403
        );

        abort_unless(
            (int) $shipment->merchant_id
            ===
            (int) $user->merchant_id,
            403
        );
    }
}