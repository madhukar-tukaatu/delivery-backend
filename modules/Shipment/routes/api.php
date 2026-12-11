<?php

declare (strict_types = 1);

use Illuminate\Support\Facades\Route;
use Modules\Shipment\Http\Controllers\Api\AdminNotificationController;
use Modules\Shipment\Http\Controllers\Api\AdminShipmentTaskController;
use Modules\Shipment\Http\Controllers\Api\MerchantShipmentController;
use Modules\Shipment\Http\Controllers\GatewayShipmentController;
use Modules\Shipment\Http\Controllers\ShipmentController;
use Modules\Shipment\Http\Controllers\ReturnRunController;
use Modules\Shipment\Http\Controllers\StaffDeliveryLifecycleController;
use Modules\Shipment\Http\Controllers\TransferController;

/*
|--------------------------------------------------------------------------
| Shipment API Routes
|--------------------------------------------------------------------------
|
| Shipment module owns:
|
| - Shipments
| - Shipment status
| - Delivery lifecycle
| - Staff
| - Shipment administration
|
| Pickup lifecycle belongs to the Pickup module.
|
|--------------------------------------------------------------------------
*/

/*
|--------------------------------------------------------------------------
| STAFF
|--------------------------------------------------------------------------
*/

/*
|--------------------------------------------------------------------------
| STAFF DELIVERIES
|--------------------------------------------------------------------------
| Moved to modules/Delivery/routes/api.php (single source of truth:
| StaffDeliveryController + DeliveryWorkflowService). Removed here to avoid
| duplicate v1/staff/deliveries/* URI + route-name registration.
|--------------------------------------------------------------------------
*/

/*
|--------------------------------------------------------------------------
| ADMIN / BRANCH MANAGEMENT
|--------------------------------------------------------------------------
*/

Route::prefix('v1/admin')
    ->name('admin.')
    ->middleware([
        'auth:sanctum',
        'branch.scope',
    ])
    ->group(function (): void {

        Route::middleware([
            'route.permission',
        ])->group(function (): void {

            /*
            |--------------------------------------------------------------------------
            | TRANSFERS (shipment branch handoffs)
            |--------------------------------------------------------------------------
            | These route names map to the dedicated shipment-transfer
            | permissions: transfers.view, transfers.dispatch, and
            | transfers.receive. The index route also declares the frontend menu
            | metadata consumed by `php artisan access:sync`.
            |--------------------------------------------------------------------------
            */

            Route::get('transfers', [TransferController::class, 'index'])
                ->name('transfers.index')
                ->adminMenu('Transfers', '/admin/transfers', 'dispatches', 65);

            Route::get('transfers/stats', [TransferController::class, 'stats'])
                ->name('transfers.stats');

            Route::get('transfers/network-overview', [TransferController::class, 'networkOverview'])
                ->name('transfers.network-overview');

            Route::get('transfers/summary', [TransferController::class, 'summary'])
                ->name('transfers.summary');

            Route::get('transfers/received', [TransferController::class, 'received'])
                ->name('transfers.received');

            Route::get('transfers/completed', [TransferController::class, 'completed'])
                ->name('transfers.completed');

            Route::get('transfers/history', [TransferController::class, 'history'])
                ->name('transfers.history');

            Route::get('transfers/available-routes', [TransferController::class, 'availableRoutes'])
                ->name('transfers.available-routes');

            Route::post('transfers/reconcile', [TransferController::class, 'reconcile'])
                ->name('transfers.reconcile');

            Route::post('transfers/assign-route', [TransferController::class, 'assignRoute'])
                ->name('transfers.assign-route');

            Route::post('transfers/dispatch', [TransferController::class, 'dispatch'])
                ->name('transfers.dispatch');

            // Live Transport Control Tower & Nepal network overview
            Route::get('transfers/network-overview', [TransferController::class, 'networkOverview'])
                ->name('transfers.network-overview');

            // Branch Transfer Requests (Vehicle request & transport manager queue)
            Route::get('transfers/requests', [TransferController::class, 'transferRequests'])
                ->name('transfers.requests.index');
            Route::post('transfers/requests', [TransferController::class, 'createTransferRequest'])
                ->name('transfers.requests.store');
            Route::post('transfers/requests/{transferRequest}/dispatch', [TransferController::class, 'dispatchTransferRequest'])
                ->whereNumber('transferRequest')
                ->name('transfers.requests.dispatch');

            // TR transfer containers (one per branch -> next hop trip).
            Route::get('transfers/containers', [TransferController::class, 'containers'])
                ->name('transfers.containers.index');
            // Open a TR from its bag-label barcode (receiving branch only).
            Route::get('transfers/containers/lookup', [TransferController::class, 'containerLookup'])
                ->name('transfers.containers.lookup.receive');
            Route::get('transfers/containers/{container}', [TransferController::class, 'containerShow'])
                ->whereNumber('container')
                ->name('transfers.containers.show');
            Route::post('transfers/containers/{container}/receive', [TransferController::class, 'containerReceive'])
                ->whereNumber('container')
                ->name('transfers.containers.receive');
            // Resolve a missing parcel (found / lost): part of receiving.
            Route::post('transfers/containers/{container}/items/{item}/resolve', [TransferController::class, 'containerResolveItem'])
                ->whereNumber(['container', 'item'])
                ->name('transfers.containers.items.resolve.receive');
            // Admin repair of a wrongly checked-in TR (maps to transfers.repair).
            Route::post('transfers/containers/{container}/repair', [TransferController::class, 'containerRepair'])
                ->whereNumber('container')
                ->name('transfers.containers.repair');
            Route::post('transfers/containers/{container}/dispatch', [TransferController::class, 'containerDispatch'])
                ->whereNumber('container')
                ->name('transfers.containers.dispatch');
            // Change the parcel list of an open TR before dispatch (maps to transfers.dispatch).
            Route::get('transfers/containers/{container}/candidates', [TransferController::class, 'containerCandidates'])
                ->whereNumber('container')
                ->name('transfers.containers.candidates.dispatch');
            Route::post('transfers/containers/{container}/items', [TransferController::class, 'containerAddItems'])
                ->whereNumber('container')
                ->name('transfers.containers.items.add.dispatch');
            Route::post('transfers/containers/{container}/items/remove', [TransferController::class, 'containerRemoveItems'])
                ->whereNumber('container')
                ->name('transfers.containers.items.remove.dispatch');
            Route::post('transfers/containers/{container}/auto-append', [TransferController::class, 'containerAutoAppend'])
                ->whereNumber('container')
                ->name('transfers.containers.auto_append.dispatch');
            // Cancel an open TR: part of dispatching (maps to transfers.dispatch).
            Route::post('transfers/containers/{container}/cancel', [TransferController::class, 'containerCancel'])
                ->whereNumber('container')
                ->name('transfers.containers.cancel.dispatch');
            Route::get('transfers/riders', [TransferController::class, 'riders'])
                ->name('transfers.riders.index');
            Route::get('transfers/shipments/{shipment}/hops', [TransferController::class, 'shipmentHops'])
                ->whereNumber('shipment')
                ->name('transfers.shipments.hops.show');

            Route::post('transfers/{shipment}/receive', [TransferController::class, 'receive'])
                ->name('transfers.receive');

            Route::post('transfers/{shipment}/receive-transit', [TransferController::class, 'receiveAtTransitHub'])
                ->name('transfers.receive-transit');

            /*
            |--------------------------------------------------------------------------
            | SHIPMENTS
            |--------------------------------------------------------------------------
            */

            Route::get(
                'shipments',
                [
                    ShipmentController::class,
                    'index',
                ]
            )->name('shipments.index');

            Route::post(
                'shipments',
                [
                    ShipmentController::class,
                    'store',
                ]
            )->name('shipments.store');

            Route::get(
                'shipments/{shipment}',
                [
                    ShipmentController::class,
                    'show',
                ]
            )->name('shipments.show');

            Route::put(
                'shipments/{shipment}',
                [
                    ShipmentController::class,
                    'update',
                ]
            )->name('shipments.update');

            Route::get(
                'shipments/{shipment}/delete-impact',
                [
                    ShipmentController::class,
                    'deleteImpact',
                ]
            )->name('shipments.delete_impact.delete');

            Route::delete(
                'shipments/{shipment}',
                [
                    ShipmentController::class,
                    'destroy',
                ]
            )->name('shipments.destroy');

            Route::post(
                'shipments/{shipment}/status',
                [
                    ShipmentController::class,
                    'status',
                ]
            )->name('shipments.status');

            Route::post(
                'shipments/{shipment}/cancel',
                [
                    ShipmentController::class,
                    'cancel',
                ]
            )->name('shipments.cancel');

            Route::post(
                'shipments/{shipment}/initiate-return',
                [
                    ShipmentController::class,
                    'initiateReturn',
                ]
            )->name('shipments.initiate-return');

            Route::post(
                'shipments/{shipment}/returned-to-origin',
                [
                    ShipmentController::class,
                    'returnedToOrigin',
                ]
            )->name('shipments.returned-to-origin');

            Route::post(
                'shipments/{shipment}/returned-to-merchant',
                [
                    ShipmentController::class,
                    'returnedToMerchant',
                ]
            )->name('shipments.returned-to-merchant');

            Route::post(
                'shipments/{shipment}/delivery-location/preview',
                [
                    ShipmentController::class,
                    'previewDeliveryLocation',
                ]
            )->name('shipments.delivery-location.preview');

            Route::match(
                ['PUT', 'POST'],
                'shipments/{shipment}/delivery-location',
                [
                    ShipmentController::class,
                    'updateDeliveryLocation',
                ]
            )->name('shipments.delivery-location');

            Route::post(
                'shipments/{shipment}/reconcile',
                [
                    ShipmentController::class,
                    'reconcile',
                ]
            )->name('shipments.reconcile');

            Route::post(
                'shipments/{shipment}/revert-status',
                [
                    ShipmentController::class,
                    'revertStatus',
                ]
            )->name('shipments.revert-status');

            /*
            |--------------------------------------------------------------------------
            | SHIPMENT TASKS
            |--------------------------------------------------------------------------
            */

            Route::get(
                'shipment-tasks',
                [
                    AdminShipmentTaskController::class,
                    'index',
                ]
            )->name('shipment-tasks.index');

            Route::post(
                'shipment-tasks/{id}/assign',
                [
                    AdminShipmentTaskController::class,
                    'assign',
                ]
            )->name('shipment-tasks.assign');

            Route::post(
                'shipment-tasks/{id}/status',
                [
                    AdminShipmentTaskController::class,
                    'updateStatus',
                ]
            )->name('shipment-tasks.status');

            /*
            |--------------------------------------------------------------------------
            | NOTIFICATIONS
            |--------------------------------------------------------------------------
            */

            Route::get(
                'notifications',
                [
                    AdminNotificationController::class,
                    'index',
                ]
            )->name('notifications.index');

            Route::post(
                'notifications/{id}/read',
                [
                    AdminNotificationController::class,
                    'markRead',
                ]
            )->name('notifications.read');

            Route::post(
                'notifications/read-all',
                [
                    AdminNotificationController::class,
                    'markAllRead',
                ]
            )->name('notifications.read-all');
        });

        /*
        |--------------------------------------------------------------------------
        | Return Runs (RR) — bulk RTO handover runs
        |--------------------------------------------------------------------------
        */
        Route::get('return-runs', [ReturnRunController::class, 'index'])->name('return-runs.index');
        Route::get('return-runs/ready', [ReturnRunController::class, 'ready'])->name('return-runs.ready');
        Route::get('return-runs/riders', [ReturnRunController::class, 'riders'])->name('return-runs.riders');
        Route::post('return-runs', [ReturnRunController::class, 'store'])->name('return-runs.store');
        Route::get('return-runs/{run}', [ReturnRunController::class, 'show'])->name('return-runs.show');
        Route::post('return-runs/{run}/assign-rider', [ReturnRunController::class, 'assignRider'])->name('return-runs.assign-rider');
        Route::post('return-runs/{run}/start', [ReturnRunController::class, 'start'])->name('return-runs.start');
        Route::post('return-runs/{run}/items/{item}/mark-returned', [ReturnRunController::class, 'markReturned'])->name('return-runs.items.returned');
        Route::post('return-runs/{run}/items/{item}/mark-failed', [ReturnRunController::class, 'markFailed'])->name('return-runs.items.failed');
        Route::post('return-runs/{run}/complete-all', [ReturnRunController::class, 'completeAll'])->name('return-runs.complete-all');
        Route::post('return-runs/{run}/close', [ReturnRunController::class, 'close'])->name('return-runs.close');
        Route::post('shipments/{shipment}/reopen-pickup', [ShipmentController::class, 'reopenForPickup'])->name('shipments.reopen-pickup');
    });

/*
|--------------------------------------------------------------------------
| INTERNAL MERCHANT PORTAL
|--------------------------------------------------------------------------
*/

Route::prefix('v1/merchant')
    ->name('merchant.')
    ->middleware([
        'auth:sanctum',
        'role:merchant',
        'branch.scope',
    ])
    ->group(function (): void {

        Route::middleware([
            'route.permission',
        ])->group(function (): void {

            Route::post(
                'shipments',
                [
                    MerchantShipmentController::class,
                    'store',
                ]
            )->name('shipments.store');
        });
    });

/*
|--------------------------------------------------------------------------
| EXTERNAL STORE MANAGER / GATEWAY
|--------------------------------------------------------------------------
*/

Route::prefix('v1/gateway')
    ->name('gateway.')
    ->middleware([
        'merchant.api-key',
    ])
    ->group(function (): void {

        /*
        |--------------------------------------------------------------------------
        | CREATE SHIPMENT
        |--------------------------------------------------------------------------
        |
        | This NEVER creates a pickup.
        |
        | If an open pickup already exists, the new shipment is
        | automatically attached to it by ShipmentService.
        |
        */

        Route::post(
            'shipments',
            [
                GatewayShipmentController::class,
                'store',
            ]
        )->name('shipments.store');

        /*
        |--------------------------------------------------------------------------
        | GET SHIPMENT
        |--------------------------------------------------------------------------
        */

        Route::get(
            'shipments/{trackingNumber}',
            [
                GatewayShipmentController::class,
                'show',
            ]
        )->name('shipments.show');

        /*
        |--------------------------------------------------------------------------
        | CANCEL SHIPMENT
        |--------------------------------------------------------------------------
        */

        Route::post('shipments/{trackingNumber}/unassign', [GatewayShipmentController::class, 'unassign'])->name('shipments.unassign');

        Route::post(
            'shipments/{trackingNumber}/cancel',
            [
                GatewayShipmentController::class,
                'cancel',
            ]
        )->name('shipments.cancel');

        Route::post(
            'shipments/{trackingNumber}/initiate-return',
            [
                GatewayShipmentController::class,
                'initiateReturn',
            ]
        )->name('shipments.initiate-return');

        /*
        |--------------------------------------------------------------------------
        | UPDATE DELIVERY LOCATION & RECALCULATE CHARGE
        |--------------------------------------------------------------------------
        */

        Route::post(
            'shipments/{trackingNumber}/delivery-location/preview',
            [
                GatewayShipmentController::class,
                'previewDeliveryLocation',
            ]
        )->name('shipments.delivery-location.preview');

        Route::post(
            'shipments/{trackingNumber}/delivery-location',
            [
                GatewayShipmentController::class,
                'updateDeliveryLocation',
            ]
        )->name('shipments.delivery-location');
    });

Route::prefix('v1/gateway')->middleware('merchant.api-key')->group(function () {
    Route::get('shipments/{trackingNumber}/returns', [\Modules\Shipment\Http\Controllers\ReverseReturnController::class, 'shipmentReturns'])->name('gateway.returns.shipment.index');
    Route::post('shipments/{trackingNumber}/returns', [\Modules\Shipment\Http\Controllers\ReverseReturnController::class, 'book'])->name('gateway.returns.book');
    Route::get('returns/{id}', [\Modules\Shipment\Http\Controllers\ReverseReturnController::class, 'merchantShow'])->name('gateway.returns.show');
    Route::post('returns/{id}/{action}', [\Modules\Shipment\Http\Controllers\ReverseReturnController::class, 'merchantAction'])->name('gateway.returns.confirm');
});
Route::prefix('v1/admin')->middleware(['auth:sanctum','branch.scope','route.permission'])->group(function () {
    Route::get('return-requests', [\Modules\Shipment\Http\Controllers\ReverseReturnController::class, 'index'])->name('admin.deliveries.returns.index');
    Route::get('reverse-return-runs', [\Modules\Shipment\Http\Controllers\ReverseReturnController::class, 'runs'])->name('admin.deliveries.return-runs.index');
    Route::get('reverse-return-runs/{id}', [\Modules\Shipment\Http\Controllers\ReverseReturnController::class, 'showRun'])->name('admin.deliveries.return-runs.show');
    Route::post('reverse-return-runs', [\Modules\Shipment\Http\Controllers\ReverseReturnController::class, 'createRun'])->name('admin.deliveries.return-runs.assign');
    Route::post('return-requests/{id}/{action}', [\Modules\Shipment\Http\Controllers\ReverseReturnController::class, 'branchAction'])->name('admin.deliveries.returns.assign');
});
Route::prefix('v1/staff')->middleware('auth:sanctum')->group(function () {
    Route::get('returns', [\Modules\Shipment\Http\Controllers\ReverseReturnController::class, 'staffIndex'])->name('staff.returns.index');
    Route::post('returns/{id}/{action}', [\Modules\Shipment\Http\Controllers\ReverseReturnController::class, 'staffAction'])->name('staff.returns.action');
});
