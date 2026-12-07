<?php

declare(strict_types=1);

namespace Modules\Dispatch\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Modules\Dispatch\Models\DispatchManifest;
use Modules\Dispatch\Models\TransportFare;
use Modules\Dispatch\Models\TransportVehicle;

final class TransportManagementController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        $vehicles = TransportVehicle::query()
            ->with(['driver:id,name,phone,email,role', 'homeBranch:id,name,code'])
            ->orderByDesc('id')
            ->get();

        $fares = TransportFare::query()
            ->with(['fromBranch:id,name,code', 'toBranch:id,name,code'])
            ->orderByDesc('id')
            ->get();

        $manifests = DispatchManifest::query()
            ->with(['fromBranch:id,name,code', 'toBranch:id,name,code'])
            ->withCount('items')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $routesCount = Schema::hasTable('branch_transfer_routes')
            ? DB::table('branch_transfer_routes')->where('is_active', true)->count()
            : 0;
        $lanesCount = Schema::hasTable('branch_transfer_lanes')
            ? DB::table('branch_transfer_lanes')->where('is_active', true)->count()
            : 0;

        $drivers = $this->queryDrivers();

        return ApiResponse::success([
            'stats' => [
                'total_vehicles' => $vehicles->count(),
                'active_vehicles' => $vehicles->where('status', 'active')->count(),
                'on_trip_vehicles' => $vehicles->where('status', 'on_trip')->count(),
                'maintenance_vehicles' => $vehicles->where('status', 'maintenance')->count(),
                'drivers_count' => $drivers->count(),
                'active_fares' => $fares->where('is_active', true)->count(),
                'active_routes' => $routesCount,
                'active_lanes' => $lanesCount,
                'open_manifests' => $manifests->whereIn('status', ['open', 'draft', 'staged'])->count(),
                'in_transit_manifests' => $manifests->whereIn('status', ['dispatched', 'in_transit'])->count(),
            ],
            'vehicles' => $vehicles,
            'fares' => $fares,
            'manifests' => $manifests,
            'drivers' => $drivers,
        ]);
    }

    public function vehicles(): JsonResponse
    {
        $vehicles = TransportVehicle::query()
            ->with(['driver:id,name,phone,email,role', 'homeBranch:id,name,code'])
            ->orderByDesc('id')
            ->get();

        return ApiResponse::success($vehicles);
    }

    public function storeVehicle(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:32', Rule::unique('transport_vehicles', 'code')],
            'plate_number' => ['required', 'string', 'max:64', Rule::unique('transport_vehicles', 'plate_number')],
            'name' => ['required', 'string', 'max:120'],
            'vehicle_type' => ['required', 'string', 'in:bike,van,pickup,truck,bus_cargo,flight,other'],
            'max_parcels' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_weight_kg' => ['nullable', 'numeric', 'min:1', 'max:1000000'],
            'assigned_driver_id' => ['nullable', 'integer', 'exists:users,id'],
            'home_branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'status' => ['nullable', 'string', 'in:active,on_trip,maintenance,inactive'],
            'fuel_type' => ['nullable', 'string', 'max:32'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if (empty($data['code'])) {
            $next = ((int) TransportVehicle::withTrashed()->max('id')) + 1;
            $data['code'] = 'VEH-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
        }

        $vehicle = TransportVehicle::create($data);

        return ApiResponse::success(
            $vehicle->load(['driver:id,name,phone,email,role', 'homeBranch:id,name,code']),
            'Vehicle added to fleet.',
            201
        );
    }

    public function updateVehicle(Request $request, TransportVehicle $vehicle): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:32', Rule::unique('transport_vehicles', 'code')->ignore($vehicle->id)],
            'plate_number' => ['sometimes', 'required', 'string', 'max:64', Rule::unique('transport_vehicles', 'plate_number')->ignore($vehicle->id)],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'vehicle_type' => ['sometimes', 'required', 'string', 'in:bike,van,pickup,truck,bus_cargo,flight,other'],
            'max_parcels' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_weight_kg' => ['nullable', 'numeric', 'min:1', 'max:1000000'],
            'assigned_driver_id' => ['nullable', 'integer', 'exists:users,id'],
            'home_branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'status' => ['nullable', 'string', 'in:active,on_trip,maintenance,inactive'],
            'fuel_type' => ['nullable', 'string', 'max:32'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $vehicle->update($data);

        return ApiResponse::success(
            $vehicle->fresh(['driver:id,name,phone,email,role', 'homeBranch:id,name,code']),
            'Vehicle updated.'
        );
    }

    public function destroyVehicle(TransportVehicle $vehicle): JsonResponse
    {
        $vehicle->delete();

        return ApiResponse::success(null, 'Vehicle removed from active fleet.');
    }

    public function drivers(): JsonResponse
    {
        return ApiResponse::success($this->queryDrivers());
    }

    public function fares(): JsonResponse
    {
        $fares = TransportFare::query()
            ->with(['fromBranch:id,name,code', 'toBranch:id,name,code'])
            ->orderByDesc('id')
            ->get();

        return ApiResponse::success($fares);
    }

    public function storeFare(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'from_branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'to_branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'route_id' => ['nullable', 'integer'],
            'vehicle_type' => ['required', 'string', 'in:bike,van,pickup,truck,bus_cargo,flight,other'],
            'pricing_mode' => ['required', 'string', 'in:flat_trip,per_kg,per_parcel,hybrid'],
            'base_fare' => ['required', 'numeric', 'min:0'],
            'per_kg_rate' => ['nullable', 'numeric', 'min:0'],
            'per_parcel_rate' => ['nullable', 'numeric', 'min:0'],
            'fuel_surcharge' => ['nullable', 'numeric', 'min:0'],
            'estimated_hours' => ['nullable', 'numeric', 'min:0', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $fare = TransportFare::create($data);

        return ApiResponse::success(
            $fare->load(['fromBranch:id,name,code', 'toBranch:id,name,code']),
            'Transport fare saved.',
            201
        );
    }

    public function updateFare(Request $request, TransportFare $fare): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'from_branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'to_branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'route_id' => ['nullable', 'integer'],
            'vehicle_type' => ['sometimes', 'required', 'string', 'in:bike,van,pickup,truck,bus_cargo,flight,other'],
            'pricing_mode' => ['sometimes', 'required', 'string', 'in:flat_trip,per_kg,per_parcel,hybrid'],
            'base_fare' => ['sometimes', 'required', 'numeric', 'min:0'],
            'per_kg_rate' => ['nullable', 'numeric', 'min:0'],
            'per_parcel_rate' => ['nullable', 'numeric', 'min:0'],
            'fuel_surcharge' => ['nullable', 'numeric', 'min:0'],
            'estimated_hours' => ['nullable', 'numeric', 'min:0', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $fare->update($data);

        return ApiResponse::success(
            $fare->fresh(['fromBranch:id,name,code', 'toBranch:id,name,code']),
            'Transport fare updated.'
        );
    }

    public function destroyFare(TransportFare $fare): JsonResponse
    {
        $fare->delete();

        return ApiResponse::success(null, 'Transport fare deleted.');
    }

    public function routes(): JsonResponse
    {
        $routes = Schema::hasTable('branch_transfer_routes')
            ? DB::table('branch_transfer_routes')->orderByDesc('id')->limit(100)->get()
            : collect();

        $lanes = Schema::hasTable('branch_transfer_lanes')
            ? DB::table('branch_transfer_lanes')->orderByDesc('id')->limit(150)->get()
            : collect();

        return ApiResponse::success([
            'routes' => $routes,
            'lanes' => $lanes,
        ]);
    }

    public function assignManifest(Request $request, DispatchManifest $manifest): JsonResponse
    {
        $data = $request->validate([
            'vehicle_id' => ['nullable', 'integer', 'exists:transport_vehicles,id'],
            'driver_id' => ['nullable', 'integer', 'exists:users,id'],
            'fare_id' => ['nullable', 'integer', 'exists:transport_fares,id'],
            'vehicle_number' => ['nullable', 'string', 'max:64'],
            'driver_name' => ['nullable', 'string', 'max:120'],
            'driver_phone' => ['nullable', 'string', 'max:40'],
            'transport_cost' => ['nullable', 'numeric', 'min:0'],
            'seal_number' => ['nullable', 'string', 'max:64'],
        ]);

        $vehicle = ! empty($data['vehicle_id'])
            ? TransportVehicle::query()->with('driver')->find($data['vehicle_id'])
            : null;
        $driver = ! empty($data['driver_id'])
            ? User::query()->find($data['driver_id'])
            : $vehicle?->driver;
        $fare = ! empty($data['fare_id'])
            ? TransportFare::query()->find($data['fare_id'])
            : null;

        if ($vehicle) {
            $manifest->vehicle_number = $data['vehicle_number'] ?? $vehicle->plate_number;
            if (Schema::hasColumn('dispatch_manifests', 'vehicle_type')) {
                $manifest->vehicle_type = $vehicle->vehicle_type;
            }
            if ($vehicle->status === 'active') {
                $vehicle->update(['status' => 'on_trip']);
            }
        } elseif (! empty($data['vehicle_number'])) {
            $manifest->vehicle_number = $data['vehicle_number'];
        }

        if ($driver) {
            $manifest->driver_name = $data['driver_name'] ?? $driver->name;
            if (Schema::hasColumn('dispatch_manifests', 'driver_phone')) {
                $manifest->driver_phone = $data['driver_phone'] ?? $driver->phone;
            }
        } else {
            if (! empty($data['driver_name'])) {
                $manifest->driver_name = $data['driver_name'];
            }
            if (! empty($data['driver_phone']) && Schema::hasColumn('dispatch_manifests', 'driver_phone')) {
                $manifest->driver_phone = $data['driver_phone'];
            }
        }

        if (! empty($data['seal_number'])) {
            $manifest->seal_number = $data['seal_number'];
        }

        if ($fare && Schema::hasColumn('dispatch_manifests', 'transport_cost')) {
            $itemCount = (int) $manifest->items()->count();
            $manifest->transport_cost = $data['transport_cost'] ?? $fare->estimateCost(0, $itemCount);
        } elseif (isset($data['transport_cost']) && Schema::hasColumn('dispatch_manifests', 'transport_cost')) {
            $manifest->transport_cost = (float) $data['transport_cost'];
        }

        $manifest->save();

        return ApiResponse::success(
            $manifest->fresh(['fromBranch:id,name,code', 'toBranch:id,name,code']),
            'Vehicle, driver, and fare assigned to transfer manifest.'
        );
    }

    private function queryDrivers()
    {
        $drivers = User::query()
            ->select(['id', 'name', 'phone', 'email', 'role', 'branch_id', 'is_active'])
            ->where(function ($q): void {
                $q->whereIn('role', ['rider', 'driver', 'transport_manager', 'branch_staff', 'staff'])
                    ->orWhereHas('roles', fn ($r) => $r->whereIn('name', ['rider', 'driver', 'transport_manager', 'branch_staff']));
            })
            ->where('is_active', true)
            ->orderBy('name')
            ->limit(200)
            ->get();

        $vehiclesByDriver = TransportVehicle::query()
            ->whereNotNull('assigned_driver_id')
            ->get()
            ->keyBy('assigned_driver_id');

        return $drivers->map(function (User $u) use ($vehiclesByDriver) {
            $v = $vehiclesByDriver->get($u->id);
            return [
                'id' => $u->id,
                'name' => $u->name,
                'phone' => $u->phone,
                'email' => $u->email,
                'role' => $u->role,
                'branch_id' => $u->branch_id,
                'vehicle' => $v ? [
                    'id' => $v->id,
                    'code' => $v->code,
                    'plate_number' => $v->plate_number,
                    'name' => $v->name,
                    'vehicle_type' => $v->vehicle_type,
                    'status' => $v->status,
                ] : null,
            ];
        })->values();
    }
}
