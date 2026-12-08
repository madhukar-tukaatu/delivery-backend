<?php

declare (strict_types = 1);

use Illuminate\Support\Facades\Route;
use Modules\Pickup\Http\Controllers\AdminPickupController;
use Modules\Pickup\Http\Controllers\GatewayPickupController;
use Modules\Pickup\Http\Controllers\PickupController;
use Modules\Pickup\Http\Controllers\PickupRunController;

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
        | REQUEST PICKUP
        |--------------------------------------------------------------------------
        |
        | The store calls this when it wants Tukaatu to perform
        | a physical pickup.
        |
        | Example:
        |
        | store_reference = PR-001
        |
        */

        Route::post(
            'pickups',
            [
                GatewayPickupController::class,
                'store',
            ]
        )->name('pickups.store');

        /*
        |--------------------------------------------------------------------------
        | GET PICKUP
        |--------------------------------------------------------------------------
        */

        Route::get(
            'pickups/{requestNumber}',
            [
                GatewayPickupController::class,
                'show',
            ]
        )->name('pickups.show');

        Route::post(
            'pickups/{requestNumber}/cancel',
            [
                GatewayPickupController::class,
                'cancel',
            ]
        )->name('pickups.cancel');

        Route::post(
            'pickups/{requestNumber}/confirm',
            [
                GatewayPickupController::class,
                'confirm',
            ]
        )->name('pickups.confirm');
    });

/*
|--------------------------------------------------------------------------
| ADMIN / BRANCH PICKUP MANAGEMENT
|--------------------------------------------------------------------------
*/

Route::prefix('v1/admin')
    ->name('admin.')
    ->middleware([
        'auth:sanctum',
        'branch.scope',
    ])
    ->group(function (): void {

        /*
        |--------------------------------------------------------------------------
        | PR PICKUP RUNS (Containers for multi-stop pickups)
        |--------------------------------------------------------------------------
        */
        Route::get('pickups/runs', [PickupRunController::class, 'index'])
            ->middleware(['route.permission:pickups.view'])
            ->name('pickups.runs.index');

        Route::get('pickups/runs/stats', [PickupRunController::class, 'stats'])
            ->middleware(['route.permission:pickups.view'])
            ->name('pickups.runs.stats');

        Route::get('pickups/runs/ready', [PickupRunController::class, 'ready'])
            ->middleware(['route.permission:pickups.view'])
            ->name('pickups.runs.ready.index');

        Route::get('pickups/runs/riders', [PickupRunController::class, 'riders'])
            ->middleware(['route.permission:pickups.view'])
            ->name('pickups.runs.riders.index');

        Route::get('pickups/runs/lookup', [PickupRunController::class, 'lookup'])
            ->middleware(['route.permission:pickups.view'])
            ->name('pickups.runs.lookup.show');

        Route::get('pickups/runs/{run}', [PickupRunController::class, 'show'])
            ->whereNumber('run')
            ->middleware(['route.permission:pickups.view'])
            ->name('pickups.runs.show');

        Route::post('pickups/runs', [PickupRunController::class, 'store'])
            ->middleware(['route.permission:pickups.assign'])
            ->name('pickups.runs.store.assign');

        Route::post('pickups/runs/{run}/items', [PickupRunController::class, 'addItems'])
            ->whereNumber('run')
            ->middleware(['route.permission:pickups.assign'])
            ->name('pickups.runs.items.add.assign');

        Route::post('pickups/runs/{run}/items/remove', [PickupRunController::class, 'removeItems'])
            ->whereNumber('run')
            ->middleware(['route.permission:pickups.assign'])
            ->name('pickups.runs.items.remove.assign');

        Route::post('pickups/runs/{run}/rider', [PickupRunController::class, 'assignRider'])
            ->whereNumber('run')
            ->middleware(['route.permission:pickups.assign'])
            ->name('pickups.runs.rider.assign');

        Route::post('pickups/runs/{run}/sequence', [PickupRunController::class, 'sequence'])
            ->whereNumber('run')
            ->middleware(['route.permission:pickups.assign'])
            ->name('pickups.runs.sequence.assign');

        Route::post('pickups/runs/{run}/dispatch', [PickupRunController::class, 'dispatch'])
            ->whereNumber('run')
            ->middleware(['route.permission:pickups.assign'])
            ->name('pickups.runs.dispatch.assign');

        Route::post('pickups/runs/{run}/close', [PickupRunController::class, 'close'])
            ->whereNumber('run')
            ->middleware(['route.permission:pickups.assign'])
            ->name('pickups.runs.close.assign');

        Route::post('pickups/runs/{run}/cancel', [PickupRunController::class, 'cancel'])
            ->whereNumber('run')
            ->middleware(['route.permission:pickups.assign'])
            ->name('pickups.runs.cancel.assign');

        Route::put('pickups/runs/{run}', [PickupRunController::class, 'update'])
            ->whereNumber('run')
            ->middleware(['route.permission'])
            ->name('pickups.runs.update');

        Route::get('pickups/runs/{run}/delete-impact', [PickupRunController::class, 'deleteImpact'])
            ->whereNumber('run')
            ->middleware(['route.permission'])
            ->name('pickups.runs.delete_impact.delete');

        Route::delete('pickups/runs/{run}', [PickupRunController::class, 'destroy'])
            ->whereNumber('run')
            ->middleware(['route.permission'])
            ->name('pickups.runs.destroy');

        Route::post('pickups/runs/{run}/receive-shipment', [PickupRunController::class, 'receiveShipment'])
            ->whereNumber('run')
            ->middleware(['route.permission:pickups.assign'])
            ->name('pickups.runs.receive_shipment.assign');

        Route::post('pickups/runs/{run}/receive-all', [PickupRunController::class, 'receiveAll'])
            ->whereNumber('run')
            ->middleware(['route.permission:pickups.assign'])
            ->name('pickups.runs.receive_all.assign');


        Route::get(
            'pickups',
            [
                AdminPickupController::class,
                'index',
            ]
        )
            ->middleware([
                'route.permission:pickups.view',
            ])
            ->name('pickups.index');

        /*
        |--------------------------------------------------------------------------
        | SUMMARY / REPORTS
        |--------------------------------------------------------------------------
        |
        | MUST be declared before pickups/{pickup} so "summary" is not treated
        | as a pickup id.
        |--------------------------------------------------------------------------
        */

        Route::get(
            'pickups/summary',
            [
                AdminPickupController::class,
                'summary',
            ]
        )
            ->middleware([
                'route.permission:pickups.view',
            ])
            ->name('pickups.summary');

        Route::get(
            'pickups/{pickup}',
            [
                AdminPickupController::class,
                'show',
            ]
        )
            ->middleware([
                'route.permission:pickups.view',
            ])
            ->name('pickups.show');

        Route::put(
            'pickups/{pickup}',
            [
                AdminPickupController::class,
                'update',
            ]
        )
            ->middleware([
                'route.permission',
            ])
            ->name('pickups.update');

        Route::get(
            'pickups/{pickup}/delete-impact',
            [
                AdminPickupController::class,
                'deleteImpact',
            ]
        )
            ->middleware([
                'route.permission',
            ])
            ->name('pickups.delete_impact.delete');

        Route::delete(
            'pickups/{pickup}',
            [
                AdminPickupController::class,
                'destroy',
            ]
        )
            ->middleware([
                'route.permission',
            ])
            ->name('pickups.destroy');

        Route::get(
            'pickups/{pickup}/assignable-staff',
            [
                AdminPickupController::class,
                'assignableStaff',
            ]
        )
            ->middleware([
                'route.permission:pickups.assignable_staff',
            ])
            ->name('pickups.assignable-staff');

        Route::post(
            'pickups/{pickup}/assign',
            [
                AdminPickupController::class,
                'assign',
            ]
        )
            ->middleware([
                'route.permission:pickups.assign',
            ])
            ->name('pickups.assign');

        Route::post(
            'pickups/{pickup}/transfer',
            [
                AdminPickupController::class,
                'transfer',
            ]
        )
            ->middleware([
                'route.permission:pickups.transfer',
            ])
            ->name('pickups.transfer');

        Route::post(
            'pickups/{pickup}/fail',
            [
                AdminPickupController::class,
                'fail',
            ]
        )
            ->middleware([
                'route.permission:pickups.failed',
            ])
            ->name('pickups.fail');

        Route::post(
            'pickups/{pickup}/shipments/{shipment}/receive',
            [
                AdminPickupController::class,
                'receiveShipment',
            ]
        )
            ->middleware([
                'route.permission:pickups.receive',
            ])
            ->name('pickups.shipments.receive');

        Route::post(
            'pickups/{pickup}/shipments/{shipment}/reject',
            [
                AdminPickupController::class,
                'rejectShipment',
            ]
        )
            ->middleware([
                'route.permission:pickups.receive',
            ])
            ->name('pickups.shipments.reject');

        Route::post(
            'pickups/{pickup}/shipments/{shipment}/detach',
            [
                AdminPickupController::class,
                'detachShipment',
            ]
        )
            ->middleware([
                'route.permission:pickups.receive',
            ])
            ->name('pickups.shipments.detach');

        // Fix pickup status: preview / apply (see AdminPickupController::reconcile).
        Route::post(
            'pickups/{pickup}/reconcile',
            [
                AdminPickupController::class,
                'reconcile',
            ]
        )
            ->middleware([
                'route.permission:pickups.receive',
            ])
            ->name('pickups.reconcile');

        Route::post(
            'pickups/{pickup}/resend-callback',
            [
                AdminPickupController::class,
                'resendCallback',
            ]
        )
            ->middleware([
                'route.permission:pickups.assign',
            ])
            ->name('pickups.resend-callback');
    });

/*
|--------------------------------------------------------------------------
| MERCHANT PORTAL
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

        Route::get(
            'pickups',
            [
                PickupController::class,
                'index',
            ]
        )
            ->middleware([
                'route.permission:pickups.view',
            ])
            ->name('pickups.index');

        Route::get(
            'pickups/{pickup}',
            [
                PickupController::class,
                'show',
            ]
        )
            ->middleware([
                'route.permission:pickups.view',
            ])
            ->name('pickups.show');

        Route::post(
            'pickups/shipments',
            [
                PickupController::class,
                'addShipment',
            ]
        )
            ->middleware([
                'route.permission:pickups.create',
            ])
            ->name('pickups.shipments.store');
    });

/*
|--------------------------------------------------------------------------
| STAFF / RIDER
|--------------------------------------------------------------------------
*/

Route::prefix('v1/staff')
    ->name('staff.')
    ->middleware([
        'auth:sanctum',
        'branch.scope',
    ])
    ->group(function (): void {

        // PR pickup runs assigned to the rider
        Route::get('pickups/runs', [PickupRunController::class, 'staffIndex'])
            ->middleware(['route.permission:pickups.view'])
            ->name('pickups.runs.index');

        Route::get('pickups/runs/{run}', [PickupRunController::class, 'staffShow'])
            ->whereNumber('run')
            ->middleware(['route.permission:pickups.view'])
            ->name('pickups.runs.show');

        Route::post('pickups/runs/{run}/start', [PickupRunController::class, 'staffStart'])
            ->whereNumber('run')
            ->middleware(['route.permission:pickups.start'])
            ->name('pickups.runs.start'); // maps to pickups.start (riders/pickup staff hold it; .status would require pickups.status)

        // Rider finishes the run; the ".start" suffix maps it to pickups.start too.
        Route::post('pickups/runs/{run}/finish', [PickupRunController::class, 'staffFinish'])
            ->whereNumber('run')
            ->middleware(['route.permission:pickups.start'])
            ->name('pickups.runs.finish.start');


        /*
        |--------------------------------------------------------------------------
        | PICKUP LIST
        |--------------------------------------------------------------------------
        */

        Route::get(
            'pickups',
            [
                PickupController::class,
                'index',
            ]
        )
            ->middleware([
                'route.permission:pickups.view',
            ])
            ->name('pickups.index');

        /*
        |--------------------------------------------------------------------------
        | PICKUP DETAILS
        |--------------------------------------------------------------------------
        */

        Route::get(
            'pickups/{pickup}',
            [
                PickupController::class,
                'show',
            ]
        )
            ->middleware([
                'route.permission:pickups.view',
            ])
            ->name('pickups.show');

        /*
        |--------------------------------------------------------------------------
        | ACCEPT
        |--------------------------------------------------------------------------
        */

        Route::post(
            'pickups/{pickup}/accept',
            [
                PickupController::class,
                'accept',
            ]
        )
            ->middleware([
                'route.permission:pickups.accept',
            ])
            ->name('pickups.accept');

        /*
        |--------------------------------------------------------------------------
        | START
        |--------------------------------------------------------------------------
        */

        Route::post(
            'pickups/{pickup}/start',
            [
                PickupController::class,
                'start',
            ]
        )
            ->middleware([
                'route.permission:pickups.start',
            ])
            ->name('pickups.start');

        /*
        |--------------------------------------------------------------------------
        | ARRIVE
        |--------------------------------------------------------------------------
        */

        Route::post(
            'pickups/{pickup}/arrive',
            [
                PickupController::class,
                'arrive',
            ]
        )
            ->middleware([
                'route.permission:pickups.arrive',
            ])
            ->name('pickups.arrive');

        /*
        |--------------------------------------------------------------------------
        | COLLECT SHIPMENT
        |--------------------------------------------------------------------------
        */

        Route::post(
            'pickups/{pickup}/shipments/{shipment}/collect',
            [
                PickupController::class,
                'collectShipment',
            ]
        )
            ->middleware([
                'route.permission:pickups.collect',
            ])
            ->name('pickups.shipments.collect');

        Route::post(
            'pickups/{pickup}/shipments/{shipment}/detach',
            [
                PickupController::class,
                'detachShipment',
            ]
        )
            ->middleware([
                'route.permission:pickups.collect',
            ])
            ->name('pickups.shipments.detach');

        /*
        |--------------------------------------------------------------------------
        | START TRANSIT TO BRANCH
        |--------------------------------------------------------------------------
        */

        Route::post(
            'pickups/{pickup}/start-transit',
            [
                PickupController::class,
                'startTransit',
            ]
        )
            ->middleware([
                'route.permission:pickups.complete',
            ])
            ->name('pickups.startTransit');

        /*
        |--------------------------------------------------------------------------
        | CANCEL PICKUP
        |--------------------------------------------------------------------------
        */

        Route::post(
            'pickups/{pickup}/cancel',
            [
                PickupController::class,
                'cancel',
            ]
        )
            ->middleware([
                'route.permission:pickups.view',
            ])
            ->name('pickups.cancel');

        /*
        |--------------------------------------------------------------------------
        | RECEIVE SHIPMENT
        |--------------------------------------------------------------------------
        */

        Route::post(
            'pickups/{pickup}/shipments/{shipment}/receive',
            [
                PickupController::class,
                'receiveShipment',
            ]
        )
            ->middleware([
                'route.permission:pickups.receive',
            ])
            ->name('pickups.shipments.receive');

        /*
        |--------------------------------------------------------------------------
        | REJECT SHIPMENT (branch verification discrepancy)
        |--------------------------------------------------------------------------
        */

        Route::post(
            'pickups/{pickup}/shipments/{shipment}/reject',
            [
                PickupController::class,
                'rejectShipment',
            ]
        )
            ->middleware([
                'route.permission:pickups.receive',
            ])
            ->name('pickups.shipments.reject');

        /*
        |--------------------------------------------------------------------------
        | FAIL PICKUP
        |--------------------------------------------------------------------------
        */

        Route::post(
            'pickups/{pickup}/fail',
            [
                PickupController::class,
                'fail',
            ]
        )
            ->middleware([
                'route.permission:pickups.failed',
            ])
            ->name('pickups.fail');
    });
