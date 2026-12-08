<?php

declare(strict_types=1);

namespace Modules\Shipment\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\CourierStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Shipment\Models\Shipment;
use Modules\Shipment\Services\ShipmentReturnService;
use Modules\Shipment\Services\ShipmentService;
use Throwable;

final class GatewayShipmentController extends Controller
{
    public function __construct(
        private readonly ShipmentService $shipmentService,
    ) {
    }

    /**
     * Create shipment from external Store Manager.
     *
     * POST /api/v1/gateway/shipments
     *
     * IMPORTANT:
     *
     * Shipment creation does NOT require a pickup request.
     *
     * If an open pickup already exists for this merchant +
     * pickup location, ShipmentService will automatically attach
     * the newly-created shipment to that pickup.
     *
     * Otherwise the shipment remains awaiting_pickup until
     * the merchant requests a pickup.
     */
    public function store(Request $request): JsonResponse
    {
        $merchantId = (int) $request
            ->attributes
            ->get('merchant_id');

        abort_unless(
            $merchantId > 0,
            401,
            'Invalid merchant authentication.'
        );

        $data = $request->validate([
            'merchant_order_id' => [
                'required',
                'string',
                'max:100',
            ],

            'pickup_location_id' => [
                'required',
                'integer',
                'min:1',
            ],

            'receiver_name' => [
                'required',
                'string',
                'max:150',
            ],

            'receiver_phone' => [
                'required',
                'string',
                'max:30',
            ],

            'receiver_email' => [
                'nullable',
                'email',
                'max:150',
            ],

            'delivery_address' => [
                'required',
                'string',
                'max:500',
            ],

            'delivery_city' => [
                'nullable',
                'string',
                'max:100',
            ],

            'delivery_area' => [
                'nullable',
                'string',
                'max:100',
            ],

            'delivery_lat' => [
                'required',
                'numeric',
                'between:-90,90',
            ],

            'delivery_lng' => [
                'required',
                'numeric',
                'between:-180,180',
            ],

            'service_type' => [
                'required',
                'string',
                'max:50',
            ],

            'packet' => [
                'required',
                'array',
            ],

            'packet.description' => [
                'nullable',
                'string',
                'max:1000',
            ],

            'packet.quantity' => [
                'required',
                'integer',
                'min:1',
            ],

            'packet.weight' => [
                'nullable',
                'numeric',
                'min:0.01',
            ],

            'packet.declared_value' => [
                'required',
                'numeric',
                'min:0',
            ],

            'packet.parcel_type' => [
                'required',
                'string',
                'max:50',
            ],

            'packet.fragile' => [
                'required',
                'boolean',
            ],

            'packet.products' => [
                'nullable',
                'array',
                'max:100',
            ],

            'packet.products.*.product_id' => [
                'nullable',
                'string',
                'max:100',
            ],

            'packet.products.*.name' => [
                'required',
                'string',
                'max:255',
            ],

            'packet.products.*.quantity' => [
                'required',
                'integer',
                'min:1',
            ],

            'packet.products.*.unit_price' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'packet.products.*.unit_weight' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'packet.products.*.parcel_type' => [
                'nullable',
                'string',
                'max:50',
            ],

            'payment_type' => [
                'required',
                'string',
                'max:50',
            ],

            'delivery_charge_paid_by' => [
                'required',
                'string',
                'max:50',
            ],

            'delivery_free_by' => [
                'nullable',
                'in:none,store,marketplace',
            ],

            'self_drop' => [
                'nullable',
                'boolean',
            ],

            'special_instructions' => [
                'nullable',
                'string',
                'max:1000',
            ],

            'delivery_charge' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'shipping_charge' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'pod_amount' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'delivery_charge_breakdown' => [
                'nullable',
                'array',
            ],

            'pod_charge' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'pickup_lat' => [
                'nullable',
                'numeric',
                'between:-90,90',
            ],

            'pickup_lng' => [
                'nullable',
                'numeric',
                'between:-180,180',
            ],

            'remarks' => [
                'nullable',
                'string',
                'max:1000',
            ],
        ]);

        $data['pickup_location_id'] =
            (int) $data['pickup_location_id'];

        $data['delivery_lat'] =
            (float) $data['delivery_lat'];

        $data['delivery_lng'] =
            (float) $data['delivery_lng'];

        if (isset($data['pickup_lat']) && is_numeric($data['pickup_lat'])) {
            $data['pickup_lat'] = (float) $data['pickup_lat'];
        }

        if (isset($data['pickup_lng']) && is_numeric($data['pickup_lng'])) {
            $data['pickup_lng'] = (float) $data['pickup_lng'];
        }

        if (isset($data['delivery_charge']) && is_numeric($data['delivery_charge'])) {
            $data['delivery_charge'] = (float) $data['delivery_charge'];
        } elseif (isset($data['shipping_charge']) && is_numeric($data['shipping_charge'])) {
            $data['delivery_charge'] = (float) $data['shipping_charge'];
        }

        $data['self_drop'] =
            (bool) ($data['self_drop'] ?? false);

        // Resolve packet weight: sum product weights if items are present so
        // multi-item shipments are correctly weighed and not undercharged.
        $packetProducts = $data['packet']['products'] ?? [];
        $totalProductWeight = 0.0;
        $hasItemWeights = false;

        if (is_array($packetProducts) && !empty($packetProducts)) {
            foreach ($packetProducts as $prod) {
                if (!is_array($prod)) continue;
                $unitW = (float) (
                    $prod['unit_weight']
                    ?? $prod['weight']
                    ?? $prod['actual_weight_kg']
                    ?? 1.0
                );
                $qty = max(1, (int) ($prod['quantity'] ?? 1));
                if ($unitW > 0) {
                    $totalProductWeight += $unitW * $qty;
                    $hasItemWeights = true;
                }
            }
        }

        $explicitWeight = (float) ($data['packet']['weight'] ?? 0);
        if ($hasItemWeights && $totalProductWeight > 0) {
            $data['packet']['weight'] = $explicitWeight > 0 ? max($explicitWeight, $totalProductWeight) : $totalProductWeight;
        } elseif ($explicitWeight <= 0) {
            $data['packet']['weight'] = 1.0;
        }

        $data['order_source'] =
            'store_manager';

        try {
            /*
            |--------------------------------------------------------------------------
            | Shipment batching logic:
            |
            | If merchant has an OPEN pickup (not yet collected):
            | - New shipments automatically JOIN that pickup (same PR)
            | - This is handled by PickupWorkflowService::createForShipment()
            |
            | If merchant's last pickup is COLLECTED or terminal (COMPLETED/FAILED):
            | - New shipments will CREATE a NEW pickup request
            | - This is the normal flow for next batch
            |
            | We don't need to block here - just let the system work naturally.
            | The only time we block is if there's an error condition.
            |--------------------------------------------------------------------------
            */

            $shipment = $this->shipmentService->createFromGateway(
                merchantId: $merchantId,
                data: $data,
            );

            return ApiResponse::success(
                $shipment,
                'Shipment created successfully.',
                201
            );

        } catch (ValidationException $e) {

            return response()->json([
                'success' => false,
                'message' => 'Shipment validation failed.',
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {

            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Unable to create shipment.',
                'errors' => [
                    'exception' => $e->getMessage(),
                ],
            ], 422);
        }
    }

    /**
     * GET /api/v1/gateway/shipments/{trackingNumber}
     */
    public function show(
        Request $request,
        string $trackingNumber
    ): JsonResponse {
        $merchantId = (int) $request
            ->attributes
            ->get('merchant_id');

        abort_unless(
            $merchantId > 0,
            401,
            'Invalid merchant authentication.'
        );

        $shipment = Shipment::query()
            ->where('merchant_id', $merchantId)
            ->where('tracking_number', $trackingNumber)
            ->with([
                'trackingEvents',
                'originBranch',
                'originSubBranch',
                'destinationBranch',
                'destinationSubBranch',
                'routeSteps.fromBranch',
                'routeSteps.toBranch',
                'pickupRequests',
            ])
            ->firstOrFail();

        return ApiResponse::success(
            $shipment,
            'Shipment retrieved successfully.'
        );
    }

    /**
     * POST /api/v1/gateway/shipments/{trackingNumber}/cancel
     */
    public function unassign(Request $request, string $trackingNumber): JsonResponse
    {
        $data = $request->validate(['reason' => 'nullable|string|max:1000']);
        $shipment = Shipment::withTrashed()->where('merchant_id', (int) $request->attributes->get('merchant_id'))
            ->where('tracking_number', $trackingNumber)->firstOrFail();
        return ApiResponse::success($this->shipmentService->unassignFromGateway($shipment, $data['reason'] ?? null));
    }

    public function cancel(
        Request $request,
        string $trackingNumber
    ): JsonResponse {
        $merchantId = (int) $request
            ->attributes
            ->get('merchant_id');

        abort_unless(
            $merchantId > 0,
            401,
            'Invalid merchant authentication.'
        );

        $shipment = Shipment::query()
            ->where('merchant_id', $merchantId)
            ->where('tracking_number', $trackingNumber)
            ->firstOrFail();

        $cancellableStatuses = [
            CourierStatus::BOOKED,
            CourierStatus::AWAITING_PICKUP,
            CourierStatus::PICKUP_ASSIGNED,
        ];

        if (! in_array(
            $shipment->status,
            $cancellableStatuses,
            true
        )) {
            return ApiResponse::error(
                'Shipment cannot be cancelled after pickup or dispatch.',
                422
            );
        }

        try {
            $updated = $this->shipmentService->cancelFromGateway(
                shipment: $shipment,
                reason: $request->input('reason', 'Shipment cancelled by store.')
            );

            return ApiResponse::success(
                $updated,
                'Shipment cancelled successfully.'
            );

        } catch (ValidationException $e) {

            return response()->json([
                'success' => false,
                'message' => 'Shipment cancellation failed.',
                'errors' => $e->errors(),
            ], 422);
        }
    }

    /**
     * POST /api/v1/gateway/shipments/{trackingNumber}/initiate-return
     */
    public function initiateReturn(
        Request $request,
        string $trackingNumber,
        ShipmentReturnService $returnService
    ): JsonResponse {
        $merchantId = (int) $request
            ->attributes
            ->get('merchant_id');

        abort_unless(
            $merchantId > 0,
            401,
            'Invalid merchant authentication.'
        );

        $shipment = Shipment::query()
            ->where('merchant_id', $merchantId)
            ->where('tracking_number', $trackingNumber)
            ->firstOrFail();

        $reason = (string) ($request->input('reason', 'Return requested by store.'));

        try {
            $updated = $returnService->initiateReturn(
                shipment: $shipment,
                reason: $reason,
                source: 'store_api'
            );

            return ApiResponse::success(
                $updated,
                'Return initiated successfully.'
            );

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Return initiation failed.',
                'errors' => $e->errors(),
            ], 422);
        }
    }

    /**
     * POST /api/v1/gateway/shipments/{trackingNumber}/delivery-location/preview
     */
    public function previewDeliveryLocation(
        Request $request,
        string $trackingNumber
    ): JsonResponse {
        $merchantId = (int) $request
            ->attributes
            ->get('merchant_id');

        abort_unless(
            $merchantId > 0,
            401,
            'Invalid merchant authentication.'
        );

        $shipment = Shipment::query()
            ->where('merchant_id', $merchantId)
            ->where(function ($q) use ($trackingNumber) {
                $q->where('tracking_number', $trackingNumber)
                  ->orWhere('merchant_order_id', $trackingNumber);
            })
            ->firstOrFail();

        $data = $request->validate([
            'delivery_lat'      => ['required', 'numeric', 'between:-90,90'],
            'delivery_lng'      => ['required', 'numeric', 'between:-180,180'],
            'delivery_address'  => ['nullable', 'string', 'max:500'],
            'delivery_city'     => ['nullable', 'string', 'max:100'],
            'delivery_area'     => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $preview = $this->shipmentService->previewDeliveryLocationRecalculation(
                shipment: $shipment,
                data: $data
            );

            return ApiResponse::success(
                $preview,
                'Delivery location recalculation previewed.'
            );
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Delivery location preview failed.',
                'errors'  => $e->errors(),
            ], 422);
        }
    }

    /**
     * POST /api/v1/gateway/shipments/{trackingNumber}/delivery-location
     */
    public function updateDeliveryLocation(
        Request $request,
        string $trackingNumber
    ): JsonResponse {
        $merchantId = (int) $request
            ->attributes
            ->get('merchant_id');

        abort_unless(
            $merchantId > 0,
            401,
            'Invalid merchant authentication.'
        );

        $shipment = Shipment::query()
            ->where('merchant_id', $merchantId)
            ->where(function ($q) use ($trackingNumber) {
                $q->where('tracking_number', $trackingNumber)
                  ->orWhere('merchant_order_id', $trackingNumber);
            })
            ->firstOrFail();

        $data = $request->validate([
            'delivery_lat'      => ['required', 'numeric', 'between:-90,90'],
            'delivery_lng'      => ['required', 'numeric', 'between:-180,180'],
            'delivery_address'  => ['nullable', 'string', 'max:500'],
            'delivery_city'     => ['nullable', 'string', 'max:100'],
            'delivery_area'     => ['nullable', 'string', 'max:100'],
            'receiver_name'     => ['nullable', 'string', 'max:150'],
            'receiver_phone'    => ['nullable', 'string', 'max:50'],
            'receiver_email'    => ['nullable', 'email', 'max:150'],
            'preview_only'      => ['nullable', 'boolean'],
            'dry_run'           => ['nullable', 'boolean'],
            'reassign_rider'    => ['nullable', 'boolean'],
        ]);

        try {
            if ($request->boolean('preview_only') || $request->boolean('dry_run')) {
                $preview = $this->shipmentService->previewDeliveryLocationRecalculation(
                    shipment: $shipment,
                    data: $data
                );

                return ApiResponse::success(
                    $preview,
                    'Delivery location recalculation previewed (dry run).'
                );
            }

            $updated = $this->shipmentService->updateDeliveryLocation(
                shipment: $shipment,
                data: $data,
                userId: null
            );

            $payload = $updated->toArray();
            if (isset($updated->pricing_update)) {
                $payload['pricing_update'] = $updated->pricing_update;
            }

            return ApiResponse::success(
                $payload,
                'Delivery location updated and delivery charge recalculated successfully.'
            );
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Delivery location update failed.',
                'errors'  => $e->errors(),
            ], 422);
        }
    }
}

