<?php

use Illuminate\Support\Facades\Route;
use Modules\Dispatch\Http\Controllers\DispatchController;
use Modules\Dispatch\Http\Controllers\TransportManagementController;

/*
|--------------------------------------------------------------------------
| Admin Dispatch Routes
|--------------------------------------------------------------------------
*/

Route::prefix('v1/admin')
    ->name('admin.')
    ->middleware(['auth:sanctum', 'branch.scope'])
    ->group(function () {

        Route::middleware(['route.permission'])->group(function () {

            /*
            |--------------------------------------------------------------------------
            | Dispatches
            |--------------------------------------------------------------------------
            | Auto generated permissions:
            | dispatches.view
            | dispatches.create
            | dispatches.receive
            */

            Route::get('dispatches', [DispatchController::class, 'index'])
                ->name('dispatches.index');

            Route::post('dispatches', [DispatchController::class, 'store'])
                ->name('dispatches.store');

            Route::post('dispatches/{dispatch}/receive', [DispatchController::class, 'receive'])
                ->name('dispatches.receive');

            // Trip transport cost entered by the dispatching branch (split per shipment).
            Route::get('dispatches/{dispatch}/transport-cost', [DispatchController::class, 'transportCost'])
                ->name('dispatches.transport-cost');
            Route::post('dispatches/{dispatch}/transport-cost', [DispatchController::class, 'updateTransportCost'])
                ->name('dispatches.transport-cost.update');
        });

        /*
        |--------------------------------------------------------------------------
        | Transport Management (Fleet, Drivers, Fares, Routes, Manifest Dispatch)
        |--------------------------------------------------------------------------
        */
        Route::prefix('transport')->name('transport.')->group(function () {
            Route::get('overview', [TransportManagementController::class, 'overview'])->name('overview');
            Route::get('vehicles', [TransportManagementController::class, 'vehicles'])->name('vehicles.index');
            Route::post('vehicles', [TransportManagementController::class, 'storeVehicle'])->name('vehicles.store');
            Route::put('vehicles/{vehicle}', [TransportManagementController::class, 'updateVehicle'])->name('vehicles.update');
            Route::delete('vehicles/{vehicle}', [TransportManagementController::class, 'destroyVehicle'])->name('vehicles.destroy');
            Route::get('drivers', [TransportManagementController::class, 'drivers'])->name('drivers.index');
            Route::get('fares', [TransportManagementController::class, 'fares'])->name('fares.index');
            Route::post('fares', [TransportManagementController::class, 'storeFare'])->name('fares.store');
            Route::put('fares/{fare}', [TransportManagementController::class, 'updateFare'])->name('fares.update');
            Route::delete('fares/{fare}', [TransportManagementController::class, 'destroyFare'])->name('fares.destroy');
            Route::get('routes', [TransportManagementController::class, 'routes'])->name('routes.index');
            Route::post('manifests/{manifest}/assign', [TransportManagementController::class, 'assignManifest'])->name('manifests.assign');
        });
    });