<?php

declare(strict_types=1);

namespace Modules\Shipment\Services;

use App\Support\CourierStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Merchant\Models\Merchant;
use Modules\Pickup\Services\GatewayPickupService;
use Modules\Pickup\Services\PickupService;
use Modules\Shipment\Models\Shipment;
use Modules\Shipment\Services\BranchAssignmentService;
use Modules\Shipment\Services\MerchantPickupLocationResolver;
use Modules\Shipment\Services\ShipmentNumberService;
use Modules\Shipment\Services\CheckoutDeliveryChargeResolver;

final class ShipmentService
{
    public function __construct(
        private readonly MerchantPickupLocationResolver $pickupResolver,
        private readonly BranchAssignmentService $branchAssignment,
        private readonly ShipmentNumberService $shipmentNumberService,
        private readonly GatewayPickupService $pickupService,
        private readonly ShipmentRoutePlannedCallbackService $routePlannedCallback,
        private readonly CheckoutDeliveryChargeResolver $checkoutDeliveryChargeResolver,
    ) {
    }

    /*
    |--------------------------------------------------------------------------
    | GATEWAY SHIPMENT
    |--------------------------------------------------------------------------
    |
    | Store Manager -> Tukaatu Express
    |
    | IMPORTANT:
    |
    | Shipment creation NEVER creates a pickup.
    |
    | If an active pickup already exists:
    |
    |     shipment -> active pickup
    |
    | If no active pickup exists:
    |
    |     shipment -> AWAITING_PICKUP
    |
    */

    public function createFromGateway(
        int $merchantId,
        array $data
    ): Shipment {
        $merchant = Merchant::query()
            ->find($merchantId);

        if (! $merchant) {
            throw ValidationException::withMessages([
                'merchant' => [
                    'Authenticated merchant was not found.',
                ],
            ]);
        }

        if (! $merchant->isActive()) {
            throw ValidationException::withMessages([
                'merchant' => [
                    'Merchant account is not active.',
                ],
            ]);
        }

        $packet = $data['packet'] ?? null;

        if (! is_array($packet)) {
            throw ValidationException::withMessages([
                'packet' => [
                    'Packet details are required.',
                ],
            ]);
        }

        $products = $packet['products'] ?? [];

        if (! is_array($products)) {
            $products = [];
        }

        return DB::transaction(
            function () use (
                $merchant,
                $data,
                $packet,
                $products
            ): Shipment {
                /*
                |--------------------------------------------------------------------------
                | IDEMPOTENCY
                |--------------------------------------------------------------------------
                */

                $existing = Shipment::query()
                    ->where(
                        'merchant_id',
                        $merchant->id
                    )
                    ->where(
                        'merchant_order_id',
                        $data['merchant_order_id']
                    )
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    /*
                    |--------------------------------------------------------------------------
                    | Retry-safe reconciliation.
                    |--------------------------------------------------------------------------
                    |
                    | If the first request created the shipment but the caller
                    | retries, we still attempt to attach it to an active pickup.
                    |
                    */

                    if (
                        ! $existing->self_drop
                        &&
                        $existing->pickup_location_id
                        &&
                        $existing->status
                        === CourierStatus::AWAITING_PICKUP
                    ) {
                        $this->pickupService
                            ->attachShipmentToOpenPickup(
                                merchantId:
                                    (int) $merchant->id,

                                pickupLocationId:
                                    (int) $existing->pickup_location_id,

                                shipment:
                                    $existing,
                            );
                    }

                    return $existing->fresh([
                        'pickupRequests',
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | PICKUP LOCATION
                |--------------------------------------------------------------------------
                */

                $pickupLocation =
                    $this->pickupResolver->resolve(
                        $merchant,
                        $data
                    );

                /*
                |--------------------------------------------------------------------------
                | SELF DROP
                |--------------------------------------------------------------------------
                */

                $selfDrop = filter_var(
                    $data['self_drop'] ?? false,
                    FILTER_VALIDATE_BOOLEAN
                );

                if (
                    ! $pickupLocation
                    &&
                    ! $selfDrop
                ) {
                    throw ValidationException::withMessages([
                        'pickup_location_id' => [
                            'Pickup location could not be resolved.',
                        ],
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | OWNERSHIP
                |--------------------------------------------------------------------------
                */

                if (
                    $pickupLocation
                    &&
                    isset($pickupLocation->merchant_id)
                    &&
                    (int) $pickupLocation->merchant_id
                    !== (int) $merchant->id
                ) {
                    throw ValidationException::withMessages([
                        'pickup_location_id' => [
                            'Pickup location does not belong to this merchant.',
                        ],
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | PICKUP COORDINATES
                |--------------------------------------------------------------------------
                */

                $pickupCoordinates =
                    $this->branchAssignment->pickupCoordinates(
                        $pickupLocation,
                        $merchant
                    );

                /*
                |--------------------------------------------------------------------------
                | ORIGIN
                |--------------------------------------------------------------------------
                */

                $origin =
                    $this->branchAssignment->resolveOrigin(
                        $merchant,
                        $pickupLocation
                    );

                if (! $origin['branch_id']) {
                    throw ValidationException::withMessages([
                        'pickup_location_id' => [
                            'Unable to determine origin branch.',
                        ],
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | DESTINATION
                |--------------------------------------------------------------------------
                */

                $destination =
                    $this->branchAssignment->resolveDestination([
                        'latitude' =>
                            $data['delivery_lat'],

                        'longitude' =>
                            $data['delivery_lng'],

                        'city' =>
                            $data['delivery_city'] ?? null,

                        'area' =>
                            $data['delivery_area'] ?? null,
                    ]);

                if (! $destination['branch_id']) {
                    throw ValidationException::withMessages([
                        'delivery_lat' => [
                            'Unable to determine destination branch.',
                        ],
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | ROUTE
                |--------------------------------------------------------------------------
                */

                $deliveryLat = isset($data['delivery_lat']) && is_numeric($data['delivery_lat']) ? (float) $data['delivery_lat'] : null;
                $deliveryLng = isset($data['delivery_lng']) && is_numeric($data['delivery_lng']) ? (float) $data['delivery_lng'] : null;
                $serviceType = (string) ($data['service_type'] ?? 'standard');

                $route =
                    $this->branchAssignment->buildRoute(
                        $origin,
                        $destination,
                        $deliveryLat,
                        $deliveryLng,
                        $serviceType
                    );

                /*
                |--------------------------------------------------------------------------
                | TRACKING NUMBER
                |--------------------------------------------------------------------------
                */

                $trackingNumber =
                    $this->shipmentNumberService
                        ->generate();

                /*
                |--------------------------------------------------------------------------
                | PRODUCTS
                |--------------------------------------------------------------------------
                */

                $packetProducts =
                    $this->buildPacketProducts(
                        $products,
                        $trackingNumber
                    );

                /*
                |--------------------------------------------------------------------------
                | CHARGES (pod amount, delivery charge, total collectable)
                |--------------------------------------------------------------------------
                */

                $data['merchant_id'] = (int) $merchant->id;
                $charges = $this->resolveCharges($data, $pickupCoordinates);

                if (! empty($charges['breakdown']) && empty($data['delivery_charge_breakdown'])) {
                    $data['delivery_charge_breakdown'] = $charges['breakdown'];
                }

                /*
                |--------------------------------------------------------------------------
                | SHIPMENT DATA
                |--------------------------------------------------------------------------
                */

                $shipmentData = [
                    'tracking_number' =>
                        $trackingNumber,

                    'merchant_id' =>
                        $merchant->id,

                    'merchant_order_id' =>
                        $data['merchant_order_id'],

                    'order_source' =>
                        'store_manager',

                    'pickup_location_id' =>
                        $pickupLocation?->id,

                    'pickup_lat' =>
                        $pickupCoordinates['lat'],

                    'pickup_lng' =>
                        $pickupCoordinates['lng'],

                    'origin_branch_id' =>
                        $origin['branch_id'],

                    'origin_sub_branch_id' =>
                        $origin['sub_branch_id'] ?? null,

                    'receiver_name' =>
                        $data['receiver_name'],

                    'receiver_phone' =>
                        $data['receiver_phone'],

                    'receiver_email' =>
                        $data['receiver_email'] ?? null,

                    'delivery_address' =>
                        $data['delivery_address'] ?? null,

                    'delivery_city' =>
                        $data['delivery_city'] ?? null,

                    'delivery_area' =>
                        $data['delivery_area'] ?? null,

                    'delivery_lat' =>
                        $data['delivery_lat'],

                    'delivery_lng' =>
                        $data['delivery_lng'],

                    'destination_branch_id' =>
                        $destination['branch_id'],

                    'destination_sub_branch_id' =>
                        $destination['sub_branch_id'] ?? null,

                    'route_id' =>
                        $route['route_id'] ?? null,

                    'service_type' =>
                        $data['service_type'],

                    'parcel_type' =>
                        $packet['parcel_type'],

                    'description' =>
                        $packet['description'] ?? null,

                    'quantity' =>
                        $packet['quantity'],

                    'weight' =>
                        $charges['weight'] ?? $packet['weight'],

                    'actual_weight' =>
                        $charges['weight'] ?? $packet['weight'],

                    'chargeable_weight' =>
                        $charges['weight'] ?? $packet['weight'],

                    'declared_value' =>
                        $packet['declared_value'],

                    'fragile' =>
                        $packet['fragile'],

                    'packet_products' =>
                        $packetProducts,

                    'payment_type' =>
                        $data['payment_type'],

                    /*
                    |--------------------------------------------------------------------------
                    | POD amount + delivery charge + total collectable
                    |--------------------------------------------------------------------------
                    |
                    | pod_amount: the goods value collected on delivery (0 for
                    |   prepaid).
                    | delivery_charge: the shipping fee.
                    | total_collectable_amount: what the rider physically collects
                    |   from the customer = pod_amount + (delivery_charge only when
                    |   the customer pays the delivery charge).
                    |--------------------------------------------------------------------------
                    */
                    'pod_amount' =>
                        $charges['pod_amount'],

                    'delivery_charge' =>
                        $charges['delivery_charge'],

                    'pod_charge' =>
                        $charges['pod_charge'] ?? ($data['pod_charge'] ?? 0),

                    'delivery_charge_breakdown' =>
                        $charges['breakdown'] ?? ($data['delivery_charge_breakdown'] ?? null),

                    'total_collectable_amount' =>
                        $charges['total_collectable_amount'],

                    'delivery_charge_paid_by' =>
                        $charges['paid_by'] ?? ($data['delivery_charge_paid_by'] ?? 'merchant'),

                    'delivery_free_by' =>
                        $charges['free_by'] ?? \Modules\Settlement\Services\SettlementWorkflowService::resolveFreeBy($data, true),

                    'self_drop' =>
                        $selfDrop,

                    'special_instructions' =>
                        $data['special_instructions'] ?? null,

                    'remarks' =>
                        $data['remarks'] ?? null,

                    'status' =>
                        CourierStatus::AWAITING_PICKUP,
                ];

                /*
                |--------------------------------------------------------------------------
                | OPTIONAL COLUMNS
                |--------------------------------------------------------------------------
                */

                $columns =
                    $this->shipmentColumns();

                if (
                    array_key_exists(
                        'requires_transfer',
                        $columns
                    )
                ) {
                    $shipmentData['requires_transfer'] =
                        (bool) (
                            $route['requires_transfer']
                            ?? false
                        );
                }

                if (array_key_exists('route_id', $columns) && !empty($route['route_id'])) {
                    if (\Illuminate\Support\Facades\DB::table('delivery_routes')->where('id', $route['route_id'])->exists()) {
                        $shipmentData['route_id'] = $route['route_id'];
                    }
                }

                if (array_key_exists('transfer_route_id', $columns) && !empty($route['transfer_route_id'])) {
                    $shipmentData['transfer_route_id'] = $route['transfer_route_id'];
                }

                if (array_key_exists('path_text', $columns) && !empty($route['path_text'])) {
                    $shipmentData['path_text'] = $route['path_text'];
                }

                if (
                    array_key_exists(
                        'route_distance_km',
                        $columns
                    )
                ) {
                    $shipmentData['route_distance_km'] =
                        $route['total_distance_km'] ?? $route['distance_km'] ?? 0;
                }

                if (array_key_exists('last_mile_fee', $columns)) {
                    $shipmentData['last_mile_fee'] = round((float) (
                        data_get($charges, 'breakdown.breakdown.extra_delivery_distance.total')
                        ?? data_get($charges, 'breakdown.distance.charge')
                        ?? data_get($charges, 'distance_fee')
                        ?? 0
                    ), 2);
                }

                if (array_key_exists('route_fee', $columns)) {
                    $shipmentData['route_fee'] = round((float) (
                        data_get($charges, 'breakdown.breakdown.route_base_rate.total')
                        ?? data_get($charges, 'breakdown.base_rate')
                        ?? data_get($charges, 'base_fee')
                        ?? 0
                    ), 2);
                }

                if (array_key_exists('weight_fee', $columns)) {
                    $shipmentData['weight_fee'] = round((float) (
                        data_get($charges, 'breakdown.breakdown.additional_weight.total')
                        ?? data_get($charges, 'breakdown.weight_summary.total_weight_charge')
                        ?? data_get($charges, 'breakdown.weight.charge')
                        ?? data_get($charges, 'weight_fee')
                        ?? 0
                    ), 2);
                }

                if (array_key_exists('pickup_fee', $columns)) {
                    $shipmentData['pickup_fee'] = round((float) (
                        data_get($charges, 'breakdown.breakdown.pickup_minimum.charge')
                        ?? data_get($charges, 'pickup_fee')
                        ?? 0
                    ), 2);
                }

                /*
                |--------------------------------------------------------------------------
                | SCHEMA PROTECTION
                |--------------------------------------------------------------------------
                */

                $shipmentData =
                    $this->filterShipmentColumns(
                        $shipmentData
                    );

                /*
                |--------------------------------------------------------------------------
                | CREATE SHIPMENT
                |--------------------------------------------------------------------------
                */

                $shipment =
                    Shipment::query()->create(
                        $shipmentData
                    );

                /*
                |--------------------------------------------------------------------------
                | INITIAL TRACKING
                |--------------------------------------------------------------------------
                */

                $this->createTrackingEvent(
                    shipment: $shipment,
                    oldStatus: null,
                    newStatus:
                        CourierStatus::AWAITING_PICKUP,
                    description:
                        'Shipment created successfully. Awaiting pickup.'
                );

                /*
                |--------------------------------------------------------------------------
                | SEND ROUTE PLANNED CALLBACK
                |--------------------------------------------------------------------------
                |
                | Notify merchant about shipment route: origin, transits, destination,
                | with real distances and estimated hours from transfer lanes.
                |
                */

                $this->routePlannedCallback->sendRoutePlanned($shipment);

                /*
                |--------------------------------------------------------------------------
                | AUTOMATIC ACTIVE PICKUP BATCHING
                |--------------------------------------------------------------------------
                |
                | This DOES NOT create a pickup.
                |
                | It only searches for an existing active pickup.
                |
                */

                if (
                    $pickupLocation
                    &&
                    ! $selfDrop
                ) {
                    $this->pickupService
                        ->attachShipmentToOpenPickup(
                            merchantId:
                                (int) $merchant->id,

                            pickupLocationId:
                                (int) $pickupLocation->id,

                            shipment:
                                $shipment,
                        );
                }

                return $shipment->fresh([
                    'pickupRequests',
                ]);
            }
        );
    }

    /*
    |--------------------------------------------------------------------------
    | MANUAL SHIPMENT CREATION
    |--------------------------------------------------------------------------
    */

    public function create(
        array $data,
        ?int $userId = null,
        ?int $merchantId = null,
        string $source = 'manual'
    ): Shipment {
        if ($merchantId !== null) {
            $data['merchant_id'] = $merchantId;
        }

        if (
            ! empty($data['merchant_id'])
            &&
            isset($data['pickup_location_id'])
            &&
            isset($data['delivery_lat'])
            &&
            isset($data['delivery_lng'])
            &&
            isset($data['packet'])
        ) {
            return $this->createFromGateway(
                (int) $data['merchant_id'],
                $data
            );
        }

        return DB::transaction(
            function () use (
                $data,
                $userId,
                $source
            ): Shipment {
                $trackingNumber =
                    $data['tracking_number']
                    ??
                    $this->shipmentNumberService
                        ->generate();

                $data['delivery_free_by'] = \Modules\Settlement\Services\SettlementWorkflowService::resolveFreeBy($data, true);

                $shipmentData = array_merge(
                    $data,
                    [
                        'tracking_number' =>
                            $trackingNumber,

                        'order_source' =>
                            $source,

                        'status' =>
                            $data['status']
                            ??
                            CourierStatus::AWAITING_PICKUP,
                    ]
                );

                unset(
                    $shipmentData['packet']
                );

                $shipmentData =
                    $this->filterShipmentColumns(
                        $shipmentData
                    );

                $shipment =
                    Shipment::query()->create(
                        $shipmentData
                    );

                $this->createTrackingEvent(
                    shipment: $shipment,
                    oldStatus: null,
                    newStatus: $shipment->status,
                    description:
                        'Shipment created.'
                );

                /*
                |--------------------------------------------------------------------------
                | Manual creation can also join an active pickup when the
                | necessary merchant/location information is available.
                |--------------------------------------------------------------------------
                */

                if (
                    $shipment->merchant_id
                    &&
                    $shipment->pickup_location_id
                    &&
                    ! $shipment->self_drop
                    &&
                    $shipment->status
                    === CourierStatus::AWAITING_PICKUP
                ) {
                    $this->pickupService
                        ->attachShipmentToOpenPickup(
                            merchantId:
                                (int) $shipment->merchant_id,

                            pickupLocationId:
                                (int) $shipment->pickup_location_id,

                            shipment:
                                $shipment,
                        );
                }

                return $shipment->fresh([
                    'pickupRequests',
                ]);
            }
        );
    }

    /*
    |--------------------------------------------------------------------------
    | PACKET PRODUCTS
    |--------------------------------------------------------------------------
    */

    private function buildPacketProducts(
        array $products,
        string $packetTrackingNumber
    ): array {
        if ($products === []) {
            return [];
        }

        $packetProducts = [];

        foreach (
            array_values($products)
            as $index => $product
        ) {
            $productNumber = $index + 1;

            $productTrackingNumber =
                sprintf(
                    '%s-%02d',
                    $packetTrackingNumber,
                    $productNumber
                );

            $packetProducts[] = [
                'product_tracking_number' =>
                    $productTrackingNumber,

                'product_id' =>
                    isset($product['product_id'])
                        ? (string) $product['product_id']
                        : null,

                'name' =>
                    isset($product['name'])
                        ? (string) $product['name']
                        : null,

                'quantity' =>
                    (int) (
                        $product['quantity'] ?? 1
                    ),

                'unit_price' =>
                    isset($product['unit_price'])
                        ? (float) $product['unit_price']
                        : null,

                'unit_weight' =>
                    isset($product['unit_weight'])
                        ? (float) $product['unit_weight']
                        : null,

                'parcel_type' =>
                    $product['parcel_type']
                    ??
                    $product['package_type']
                    ??
                    $product['parcelType']
                    ??
                    null,
            ];
        }

        return $packetProducts;
    }

    /*
    |--------------------------------------------------------------------------
    | TRACKING EVENT
    |--------------------------------------------------------------------------
    */

    private function createTrackingEvent(
        Shipment $shipment,
        ?string $oldStatus,
        string $newStatus,
        string $description
    ): void {
        $table = 'tracking_events';

        if (
            ! DB::getSchemaBuilder()
                ->hasTable($table)
        ) {
            return;
        }

        $columns =
            DB::getSchemaBuilder()
                ->getColumnListing($table);

        $data = [
            'shipment_id' =>
                $shipment->id,

            'tracking_number' =>
                $shipment->tracking_number,

            'old_status' =>
                $oldStatus,

            'status' =>
                $newStatus,

            'merchant_status' =>
                CourierStatus::merchantStatus(
                    $newStatus
                ),

            'branch_id' =>
                $shipment->current_branch_id
                ??
                $shipment->origin_branch_id,

            'sub_branch_id' =>
                $shipment->current_sub_branch_id
                ??
                $shipment->origin_sub_branch_id,

            'location_text' =>
                null,

            'description' =>
                $description,

            'visibility' =>
                'public',

            'created_by' =>
                null,

            'created_at' =>
                now(),

            'updated_at' =>
                now(),
        ];

        $data =
            array_intersect_key(
                $data,
                array_flip($columns)
            );

        DB::table($table)->insert($data);
    }

    /*
    |--------------------------------------------------------------------------
    | SHIPMENT COLUMNS
    |--------------------------------------------------------------------------
    */

    /*
    |--------------------------------------------------------------------------
    | Resolve charges for a shipment.
    |
    | pod_amount:
    |   Goods value collected on delivery. 0 for prepaid. For POD it is read
    |   from pod_amount (or the nested payment.pod_amount shape).
    |
    | delivery_charge:
    |   The shipping fee from PricingEngine final_price or explicit quote
    |   delivery_charge. Config base_fee (80) fallback is disabled.
    |
    | total_collectable_amount:
    |   What the rider physically collects from the customer =
    |     pod_amount + (delivery_charge only when the customer pays it).
    |
    | @return array{pod_amount: float, delivery_charge: float, total_collectable_amount: float}
    |--------------------------------------------------------------------------
    */
    private function resolveCharges(array $data, array $pickupCoordinates = []): array
    {
        $type = strtolower((string) ($data['payment_type'] ?? 'prepaid'));

        $podAmount = 0.0;

        if ($type === 'pod') {
            // Prefer an explicit pod_amount; otherwise fall back to the
            // packet's collectable value: declared_value, else the sum of
            // product (unit_price x quantity). Ensures a POD order always
            // stores a non-zero amount to collect.
            $explicit = $data['pod_amount']
                ?? data_get($data, 'payment.pod_amount')
                ?? data_get($data, 'packet.pod_amount');

            if ($explicit !== null) {
                $podAmount = round((float) $explicit, 2);
            } else {
                $podAmount = round((float) $this->packetCollectableValue($data), 2);
            }
        }

        $priced = $this->checkoutDeliveryChargeResolver->resolveFromPayload(
            $data,
            $pickupCoordinates,
            preferExplicitQuote: true
        );
        $deliveryCharge = round((float) $priced['delivery_charge'], 2);

        $freeBy = \Modules\Settlement\Services\SettlementWorkflowService::normalizeFreeBy(
            $data['delivery_free_by'] ?? data_get($data, 'payment.delivery_free_by') ?? 'none'
        );

        $defaultPaidBy = in_array($freeBy, ['marketplace', 'admin'], true)
            ? 'admin'
            : 'merchant';

        $paidBy = strtolower((string) ($data['delivery_charge_paid_by'] ?? $defaultPaidBy));

        $customerPaysDelivery = ($freeBy === 'none' && $paidBy === 'customer');

        // Check if podAmount already represents the gross customer total (products + delivery),
        // e.g. when the store passed the order grand total into declared_value or pod_amount.
        $productsTotal = 0.0;
        $products = data_get($data, 'packet.products', []);
        if (is_array($products)) {
            foreach ($products as $p) {
                $productsTotal += (float) ($p['unit_price'] ?? 0) * max(1, (int) ($p['quantity'] ?? 1));
            }
        }

        if ($customerPaysDelivery && $productsTotal > 0 && $podAmount > $productsTotal) {
            $diff = round($podAmount - $productsTotal, 2);
            if ($diff > 0) {
                if (abs($diff - $deliveryCharge) < 0.01 || $diff > $deliveryCharge) {
                    // podAmount is already the gross total (products + delivery)
                    $totalCollectable = $podAmount;
                    if ($diff > $deliveryCharge) {
                        $deliveryCharge = $diff;
                    }
                } else {
                    $totalCollectable = $podAmount + $deliveryCharge;
                }
            } else {
                $totalCollectable = $podAmount + $deliveryCharge;
            }
        } else {
            $totalCollectable = $podAmount
                + ($customerPaysDelivery ? $deliveryCharge : 0.0);
        }

        return [
            'pod_amount' => $podAmount,
            'delivery_charge' => $deliveryCharge,
            'total_collectable_amount' => round($totalCollectable, 2),
            'weight' => $priced['weight'] ?? (float) ($data['packet']['weight'] ?? 1.0),
            'breakdown' => $priced['breakdown'] ?? null,
            'pricing_source' => $priced['source'] ?? null,
            'pod_charge' => round((float) ($priced['pod_charge'] ?? $data['pod_charge'] ?? 0), 2),
            'paid_by' => $paidBy,
            'free_by' => $freeBy,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Collectable value of the packet.
    |
    | Uses packet.declared_value when present, otherwise the sum of
    | product (unit_price x quantity). Used as the POD amount fallback.
    |--------------------------------------------------------------------------
    */
    private function packetCollectableValue(array $data): float
    {
        $declared = data_get($data, 'packet.declared_value');

        if ($declared !== null && (float) $declared > 0) {
            return (float) $declared;
        }

        $products = data_get($data, 'packet.products', []);

        if (! is_array($products)) {
            return 0.0;
        }

        $sum = 0.0;

        foreach ($products as $product) {
            $price = (float) ($product['unit_price'] ?? 0);
            $qty = (int) ($product['quantity'] ?? 1);
            $sum += $price * max($qty, 1);
        }

        return $sum;
    }

    private function shipmentColumns(): array
    {
        return array_flip(
            DB::getSchemaBuilder()
                ->getColumnListing('shipments')
        );
    }

    private function filterShipmentColumns(
        array $data
    ): array {
        return array_intersect_key(
            $data,
            $this->shipmentColumns()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE STATUS
    |--------------------------------------------------------------------------
    */

    public function updateStatus(
        Shipment $shipment,
        string $status,
        ?int $userId = null,
        ?string $note = null
    ): Shipment {
        return DB::transaction(
            function () use (
                $shipment,
                $status,
                $userId,
                $note
            ): Shipment {
                $shipment =
                    Shipment::query()
                        ->lockForUpdate()
                        ->findOrFail(
                            $shipment->id
                        );

                $oldStatus =
                    $shipment->status;

                $shipment->status =
                    $status;

                $shipment->merchant_status =
                    CourierStatus::merchantStatus(
                        $status
                    );

                if (
                    $status
                    === CourierStatus::DELIVERED
                ) {
                    $shipment->delivered_at =
                        now();
                }

                if (
                    $status
                    === CourierStatus::CANCELLED
                ) {
                    $shipment->cancelled_at =
                        now();
                }

                $shipment->save();

                $this->createTrackingEvent(
                    shipment: $shipment,
                    oldStatus: $oldStatus,
                    newStatus: $status,
                    description:
                        $note
                        ??
                        'Shipment status updated.'
                );

                return $shipment->fresh();
            }
        );
    }

    /*
    |--------------------------------------------------------------------------
    | CANCEL SHIPMENT (Gateway / Store API)
    |--------------------------------------------------------------------------
    */
    public function unassignFromGateway(Shipment $shipment, ?string $reason = null): array
    {
        return DB::transaction(function () use ($shipment, $reason) {
            $shipment = Shipment::withTrashed()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            if ($shipment->status === 'unassigned') {
                return ['tracking_number' => $shipment->tracking_number, 'status' => 'unassigned'];
            }
            if (! in_array($shipment->status, [CourierStatus::BOOKED, CourierStatus::AWAITING_PICKUP, CourierStatus::PICKUP_ASSIGNED], true)) {
                throw ValidationException::withMessages(['status' => ['Cannot unassign after pickup custody.']]);
            }
            $links = DB::table('pickup_request_shipments')->where('shipment_id', $shipment->id)->whereNull('removed_at')->lockForUpdate()->get();
            foreach ($links as $link) {
                $pickup = DB::table('pickup_requests')->where('id', $link->pickup_request_id)->lockForUpdate()->first();
                if (! $pickup || ! in_array($pickup->status, ['requested', 'assigned', 'accepted', 'started', 'arrived'], true)
                    || ! empty($pickup->picked_up_at) || ! empty($pickup->store_confirmed_at)) {
                    throw ValidationException::withMessages(['status' => ['Cannot unassign after pickup.collected or pickup.store_confirm.']]);
                }
                DB::table('pickup_request_shipments')->where('id', $link->id)->update([
                    'removed_at' => now(), 'status' => 'removed', 'remarks' => $reason, 'updated_at' => now(),
                ]);
                $count = DB::table('pickup_request_shipments')->where('pickup_request_id', $pickup->id)->whereNull('removed_at')->count();
                // An empty PR remains reusable; withdrawal is not cancellation.
                DB::table('pickup_requests')->where('id', $pickup->id)->update(['parcel_quantity' => $count, 'updated_at' => now()]);
            }
            $shipment->update(['unassigned_merchant_order_id' => $shipment->merchant_order_id, 'merchant_order_id' => null, 'status' => 'unassigned', 'merchant_status' => 'unassigned', 'remarks' => $reason]);
            $shipment->delete();
            return ['tracking_number' => $shipment->tracking_number, 'status' => 'unassigned'];
        });
    }

    public function cancelFromGateway(
        Shipment $shipment,
        ?string $reason = 'Shipment cancelled by store.'
    ): Shipment {
        return DB::transaction(function () use ($shipment, $reason) {
            $shipment = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            $cancellableStatuses = [
                CourierStatus::BOOKED,
                CourierStatus::AWAITING_PICKUP,
                CourierStatus::PICKUP_ASSIGNED,
            ];

            if (! in_array($shipment->status, $cancellableStatuses, true)) {
                throw ValidationException::withMessages([
                    'status' => ['Shipment cannot be cancelled after pickup or dispatch.'],
                ]);
            }

            // Detach from open pickup request if attached
            $this->detachFromPickupRequests($shipment->id, $reason);

            $oldStatus = $shipment->status;
            $shipment->status = CourierStatus::CANCELLED;
            $shipment->merchant_status = CourierStatus::merchantStatus(CourierStatus::CANCELLED);
            $shipment->cancelled_at = now();
            if ($reason) {
                $shipment->remarks = $reason;
            }
            $shipment->save();

            $description = "Shipment cancelled by store. Reason: {$reason}";
            $this->createTrackingEvent(
                shipment: $shipment,
                oldStatus: $oldStatus,
                newStatus: CourierStatus::CANCELLED,
                description: $description
            );

            $fresh = $shipment->fresh();

            // Notify store
            try {
                app(\Modules\Webhook\Services\WebhookService::class)->queueShipmentEvent($fresh, 'shipment.cancelled');
            } catch (\Throwable $e) {
                report($e);
            }

            try {
                app(ShipmentCallbackService::class)->cancelled($fresh, ['reason' => $reason]);
            } catch (\Throwable $e) {
                report($e);
            }

            try {
                if (class_exists(\App\Events\ShipmentStatusUpdated::class)) {
                    event(new \App\Events\ShipmentStatusUpdated($fresh));
                }
            } catch (\Throwable $e) {}

            return $fresh;
        });
    }

    /*
    |--------------------------------------------------------------------------
    | CANCEL SHIPMENT (Admin)
    |--------------------------------------------------------------------------
    */
    public function cancelByAdmin(
        Shipment $shipment,
        ?int $userId = null,
        ?string $reason = 'Shipment cancelled by admin.'
    ): Shipment {
        return DB::transaction(function () use ($shipment, $userId, $reason) {
            $shipment = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if (in_array($shipment->status, [CourierStatus::DELIVERED, CourierStatus::CANCELLED], true)) {
                throw ValidationException::withMessages([
                    'status' => ["Cannot cancel a {$shipment->status} shipment."],
                ]);
            }

            // Cancel any active delivery assignment
            if (DB::getSchemaBuilder()->hasTable('delivery_assignments')) {
                DB::table('delivery_assignments')
                    ->where('shipment_id', $shipment->id)
                    ->whereIn('status', ['pending', 'assigned', 'accepted', 'out_for_delivery'])
                    ->update([
                        'status' => 'cancelled',
                        'updated_at' => now(),
                    ]);
            }

            if (DB::getSchemaBuilder()->hasTable('delivery_run_items')) {
                DB::table('delivery_run_items')
                    ->where('shipment_id', $shipment->id)
                    ->where('status', '!=', 'removed')
                    ->update([
                        'status' => 'removed',
                        'updated_at' => now(),
                    ]);
            }

            // Detach from open pickup request if attached
            $this->detachFromPickupRequests($shipment->id, $reason, $userId);

            $oldStatus = $shipment->status;
            $shipment->status = CourierStatus::CANCELLED;
            $shipment->merchant_status = CourierStatus::merchantStatus(CourierStatus::CANCELLED);
            $shipment->cancelled_at = now();
            if ($reason) {
                $shipment->remarks = $reason;
            }
            $shipment->save();

            $description = "Shipment cancelled by admin. Reason: {$reason}";
            $this->createTrackingEvent(
                shipment: $shipment,
                oldStatus: $oldStatus,
                newStatus: CourierStatus::CANCELLED,
                description: $description
            );

            $fresh = $shipment->fresh();

            // Notify store
            try {
                app(\Modules\Webhook\Services\WebhookService::class)->queueShipmentEvent($fresh, 'shipment.cancelled');
            } catch (\Throwable $e) {
                report($e);
            }

            try {
                app(ShipmentCallbackService::class)->cancelled($fresh, ['reason' => $reason]);
            } catch (\Throwable $e) {
                report($e);
            }

            try {
                if (class_exists(\App\Events\ShipmentStatusUpdated::class)) {
                    event(new \App\Events\ShipmentStatusUpdated($fresh));
                }
            } catch (\Throwable $e) {}

            return $fresh;
        });
    }

    private function detachFromPickupRequests(int $shipmentId, ?string $reason = null, ?int $userId = null): void
    {
        if (! DB::getSchemaBuilder()->hasTable('pickup_request_shipments')) {
            return;
        }

        $pivots = DB::table('pickup_request_shipments')
            ->where('shipment_id', $shipmentId)
            ->whereNull('removed_at')
            ->get();

        foreach ($pivots as $pivot) {
            DB::table('pickup_request_shipments')
                ->where('id', $pivot->id)
                ->update([
                    'removed_at' => now(),
                    'removed_by' => $userId,
                    'status' => 'cancelled',
                    'remarks' => $reason ?? 'Shipment cancelled',
                    'updated_at' => now(),
                ]);

            if (! empty($pivot->pickup_request_id) && DB::getSchemaBuilder()->hasTable('pickup_requests')) {
                $count = DB::table('pickup_request_shipments')
                    ->where('pickup_request_id', $pivot->pickup_request_id)
                    ->whereNull('removed_at')
                    ->whereNotIn('status', ['cancelled', 'rejected', 'removed'])
                    ->count();

                DB::table('pickup_requests')
                    ->where('id', $pivot->pickup_request_id)
                    ->update([
                        'parcel_quantity' => $count,
                        'updated_at' => now(),
                    ]);

                if ($count === 0) {
                    $pickup = \Modules\Pickup\Models\PickupRequest::query()
                        ->lockForUpdate()
                        ->find($pivot->pickup_request_id);

                    if ($pickup && in_array($pickup->status, \Modules\Pickup\Support\PickupStatus::acceptingShipments(), true)) {
                        $cancelReason = 'Auto-cancelled: all shipments in this pickup were cancelled.';
                        $pickup->status = \Modules\Pickup\Support\PickupStatus::CANCELLED;
                        $pickup->cancelled_at = now();
                        $pickup->remarks = $cancelReason;
                        $pickup->save();

                        if (DB::getSchemaBuilder()->hasTable('pickup_events')) {
                            DB::table('pickup_events')->insert([
                                'pickup_request_id' => $pickup->id,
                                'event_type' => 'cancelled',
                                'description' => $cancelReason,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }

                        try {
                            app(\Modules\Pickup\Services\PickupRunService::class)->syncFromPickupRequest($pickup->fresh());
                        } catch (\Throwable) {
                        }

                        try {
                            app(\Modules\Pickup\Services\PickupCallbackService::class)->pickupCancelled($pickup->fresh(), $cancelReason);
                        } catch (\Throwable $e) {
                            report($e);
                        }
                    }
                }
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | PREVIEW DELIVERY LOCATION RECALCULATION
    |--------------------------------------------------------------------------
    */

    public function previewDeliveryLocationRecalculation(
        Shipment $shipment,
        array $data
    ): array {
        $deliveryLat = (float) ($data['delivery_lat'] ?? $data['delivery_latitude'] ?? $shipment->delivery_lat);
        $deliveryLng = (float) ($data['delivery_lng'] ?? $data['delivery_longitude'] ?? $shipment->delivery_lng);

        if ($deliveryLat == 0.0 && $deliveryLng == 0.0) {
            throw ValidationException::withMessages([
                'delivery_lat' => ['Valid delivery coordinates are required for distance recalculation.'],
            ]);
        }

        $deliveryCity = $data['delivery_city'] ?? $data['receiver_city'] ?? $shipment->delivery_city ?? $shipment->receiver_city;
        $deliveryArea = $data['delivery_area'] ?? $data['receiver_area'] ?? $shipment->delivery_area ?? $shipment->receiver_area;
        $deliveryAddress = $data['delivery_address'] ?? $data['receiver_address'] ?? $shipment->delivery_address ?? $shipment->receiver_address;

        // 1. Resolve destination branch based on new coordinates and area
        $destination = $this->branchAssignment->resolveDestination([
            'latitude' => $deliveryLat,
            'longitude' => $deliveryLng,
            'city' => $deliveryCity,
            'area' => $deliveryArea,
        ]);

        // 2. Resolve pickup coordinates
        $pickupLat = (float) ($shipment->pickup_lat ?? $shipment->pickup_latitude ?? 0);
        $pickupLng = (float) ($shipment->pickup_lng ?? $shipment->pickup_longitude ?? 0);

        if ($pickupLat == 0.0 || $pickupLng == 0.0) {
            if ($shipment->pickup_location_id) {
                $loc = DB::table('merchant_pickup_locations')
                    ->where('id', $shipment->pickup_location_id)
                    ->first();
                if ($loc) {
                    $pickupLat = (float) ($loc->latitude ?? $loc->lat ?? 0);
                    $pickupLng = (float) ($loc->longitude ?? $loc->lng ?? 0);
                }
            }
        }

        if ($pickupLat == 0.0 || $pickupLng == 0.0) {
            $originBranch = $shipment->originSubBranch ?? $shipment->originBranch;
            if ($originBranch) {
                $pickupLat = (float) ($originBranch->latitude ?? $originBranch->office_latitude ?? 0);
                $pickupLng = (float) ($originBranch->longitude ?? $originBranch->office_longitude ?? 0);
            }
        }

        $weight = (float) (
            $shipment->chargeable_weight > 0
                ? $shipment->chargeable_weight
                : ($shipment->actual_weight > 0 ? $shipment->actual_weight : ($shipment->weight ?? 1.5))
        );

        $chargePayload = [
            'merchant_id'             => $shipment->merchant_id,
            'pickup_lat'              => $pickupLat,
            'pickup_lng'              => $pickupLng,
            'delivery_lat'            => $deliveryLat,
            'delivery_lng'            => $deliveryLng,
            'weight'                  => max($weight, 0.1),
            'service_type'            => $shipment->service_type ?? 'standard',
            'parcel_type'             => $shipment->parcel_type ?? 'non_fragile',
            'fragile'                 => (bool) $shipment->fragile,
            'payment_type'            => $shipment->payment_type ?? 'prepaid',
            'pod_amount'              => (float) ($shipment->pod_amount ?? 0),
            'delivery_charge_paid_by' => $shipment->delivery_charge_paid_by ?? 'merchant',
            'packet_products'         => $shipment->packet_products ?? [],
        ];

        $priced = $this->checkoutDeliveryChargeResolver->resolveFromPayload(
            $chargePayload,
            ['lat' => $pickupLat, 'lng' => $pickupLng],
            preferExplicitQuote: false
        );

        $newDeliveryCharge = round((float) $priced['delivery_charge'], 2);
        $oldDeliveryCharge = round((float) ($shipment->delivery_charge ?? $shipment->delivery_fee ?? 0), 2);
        $chargeDifference = round($newDeliveryCharge - $oldDeliveryCharge, 2);

        $paidBy = strtolower((string) ($shipment->delivery_charge_paid_by ?? 'merchant'));
        $paymentType = strtolower((string) ($shipment->payment_type ?? $shipment->payment_method ?? ''));
        $isPod = in_array($paymentType, ['pod', 'cod', 'to_pay'], true);
        $podAmount = (float) ($shipment->pod_amount ?? 0);

        $oldCollectable = $isPod
            ? round((float) ($shipment->total_collectable_amount ?? $shipment->total_collectable ?? ($podAmount > 0 ? $podAmount : ($paidBy === 'customer' ? $oldDeliveryCharge : 0))), 2)
            : 0.0;
        $newCollectable = $isPod
            ? ($paidBy === 'customer' ? round(max(0, $oldCollectable + $chargeDifference), 2) : $oldCollectable)
            : 0.0;

        // Calculate distance
        $distanceKm = data_get($priced, 'breakdown.delivery_branch.distance_km');
        if ($distanceKm === null && $pickupLat && $pickupLng) {
            $distanceKm = $this->branchAssignment->distanceKm($pickupLat, $pickupLng, $deliveryLat, $deliveryLng);
        }

        return [
            'old_delivery_charge'          => $oldDeliveryCharge,
            'new_delivery_charge'          => $newDeliveryCharge,
            'charge_difference'            => $chargeDifference,
            'old_total_collectable_amount' => $oldCollectable,
            'new_total_collectable_amount' => $newCollectable,
            'delivery_charge_paid_by'      => $shipment->delivery_charge_paid_by,
            'destination_branch'           => [
                'branch_id'    => $destination['branch_id'] ?? null,
                'sub_branch_id'=> $destination['sub_branch_id'] ?? null,
                'name'         => $destination['name'] ?? null,
                'branch_name'  => $destination['branch_name'] ?? null,
                'distance_km'  => $destination['distance_km'] ?? null,
            ],
            'distance_km'                  => $distanceKm !== null ? round((float) $distanceKm, 2) : null,
            'breakdown'                    => $priced['breakdown'] ?? null,
            'pod_charge'                   => round((float) ($priced['pod_charge'] ?? $shipment->pod_charge ?? 0), 2),
            'pricing_source'               => $priced['source'] ?? null,
            'branch_changed'               => ($destination['branch_id'] ?? null) !== null && (int) ($destination['branch_id'] ?? 0) !== (int) $shipment->destination_branch_id,
            'is_assigned_to_rider'         => in_array($shipment->status, [CourierStatus::ASSIGNED_TO_RIDER, CourierStatus::OUT_FOR_DELIVERY], true),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE CUSTOMER DELIVERY LOCATION & RECALCULATE
    |--------------------------------------------------------------------------
    */

    public function updateDeliveryLocation(
        Shipment $shipment,
        array $data,
        ?int $userId = null
    ): Shipment {
        return DB::transaction(function () use ($shipment, $data, $userId) {
            $shipment = Shipment::query()
                ->lockForUpdate()
                ->findOrFail($shipment->id);

            $status = strtolower((string) $shipment->status);
            if (in_array($status, [CourierStatus::DELIVERED, CourierStatus::CANCELLED], true)) {
                throw ValidationException::withMessages([
                    'status' => ["Cannot update delivery location for a {$shipment->status} shipment."],
                ]);
            }

            $preview = $this->previewDeliveryLocationRecalculation($shipment, $data);

            $deliveryLat = (float) ($data['delivery_lat'] ?? $data['delivery_latitude'] ?? $shipment->delivery_lat);
            $deliveryLng = (float) ($data['delivery_lng'] ?? $data['delivery_longitude'] ?? $shipment->delivery_lng);

            $deliveryAddress = $data['delivery_address'] ?? $data['receiver_address'] ?? $shipment->delivery_address ?? $shipment->receiver_address;
            $deliveryCity = $data['delivery_city'] ?? $data['receiver_city'] ?? $shipment->delivery_city ?? $shipment->receiver_city;
            $deliveryArea = $data['delivery_area'] ?? $data['receiver_area'] ?? $shipment->delivery_area ?? $shipment->receiver_area;
            $receiverName = $data['receiver_name'] ?? $data['customer_name'] ?? $shipment->receiver_name ?? $shipment->customer_name;
            $receiverPhone = $data['receiver_phone'] ?? $data['customer_phone'] ?? $shipment->receiver_phone ?? $shipment->customer_phone;
            $receiverEmail = $data['receiver_email'] ?? $data['customer_email'] ?? $shipment->receiver_email ?? $shipment->customer_email;

            $destBranchId = $preview['destination_branch']['branch_id'] ?? $shipment->destination_branch_id;
            $destSubBranchId = $preview['destination_branch']['sub_branch_id'] ?? $shipment->destination_sub_branch_id;

            $updatePayload = [
                'delivery_lat'              => $deliveryLat,
                'delivery_lng'              => $deliveryLng,
                'delivery_latitude'         => $deliveryLat,
                'delivery_longitude'        => $deliveryLng,
                'delivery_address'          => $deliveryAddress,
                'receiver_address'          => $deliveryAddress,
                'delivery_city'             => $deliveryCity,
                'receiver_city'             => $deliveryCity,
                'delivery_area'             => $deliveryArea,
                'receiver_area'             => $deliveryArea,
                'receiver_name'             => $receiverName,
                'customer_name'             => $receiverName,
                'receiver_phone'            => $receiverPhone,
                'customer_phone'            => $receiverPhone,
                'receiver_email'            => $receiverEmail,
                'customer_email'            => $receiverEmail,
                'destination_branch_id'     => $destBranchId,
                'destination_sub_branch_id' => $destSubBranchId,
                'delivery_charge'           => $preview['new_delivery_charge'],
                'delivery_fee'              => $preview['new_delivery_charge'],
                'delivery_charge_breakdown' => $preview['breakdown'],
                'pod_charge'                => $preview['pod_charge'],
                'total_collectable_amount'  => $preview['new_total_collectable_amount'],
                'total_collectable'         => $preview['new_total_collectable_amount'],
                'pod_amount'                => $preview['new_total_collectable_amount'],
            ];

            $isAssignedToRider = in_array($shipment->status, [
                CourierStatus::ASSIGNED_TO_RIDER,
                CourierStatus::OUT_FOR_DELIVERY,
            ], true);

            $oldBranchId = (int) $shipment->destination_branch_id;
            $newBranchId = (int) $destBranchId;
            $branchChanged = ($newBranchId > 0 && $newBranchId !== $oldBranchId);
            $reassignRequested = filter_var($data['reassign_rider'] ?? false, FILTER_VALIDATE_BOOLEAN);

            $oldStatus = $shipment->status;
            $newStatus = $shipment->status;
            $riderAction = 'none';

            if ($isAssignedToRider) {
                if ($branchChanged || $reassignRequested) {
                    if ($branchChanged) {
                        $riderAction = 'unassigned_for_transfer';
                        $newStatus = CourierStatus::SORTED_FOR_TRANSFER;
                    } else {
                        $riderAction = 'unassigned_for_reassignment';
                        $newStatus = CourierStatus::SORTED_FOR_DELIVERY;
                    }

                    $updatePayload['status'] = $newStatus;

                    if (DB::getSchemaBuilder()->hasTable('delivery_assignments')) {
                        DB::table('delivery_assignments')
                            ->where('shipment_id', $shipment->id)
                            ->whereIn('status', ['assigned', 'accepted', 'out_for_delivery'])
                            ->update([
                                'status'     => 'cancelled',
                                'updated_at' => now(),
                            ]);
                    }

                    if (DB::getSchemaBuilder()->hasTable('delivery_run_items')) {
                        DB::table('delivery_run_items')
                            ->where('shipment_id', $shipment->id)
                            ->where('status', '!=', 'removed')
                            ->update([
                                'status'     => 'removed',
                                'updated_at' => now(),
                            ]);
                    }
                } else {
                    $riderAction = 'kept_for_new_address';
                    if (DB::getSchemaBuilder()->hasTable('delivery_assignments')) {
                        DB::table('delivery_assignments')
                            ->where('shipment_id', $shipment->id)
                            ->whereIn('status', ['assigned', 'accepted', 'out_for_delivery'])
                            ->update([
                                'pod_collected_amount' => $preview['new_total_collectable_amount'],
                                'updated_at'           => now(),
                            ]);
                    }
                }
            }

            if ($preview['distance_km'] !== null) {
                $updatePayload['route_distance_km'] = $preview['distance_km'];
            }

            // Filter columns to those existing in the table
            $columns = $this->shipmentColumns();
            $filtered = array_intersect_key($updatePayload, $columns);
            $shipment->update($filtered);

            // Re-resolve transfer route / next hop for the updated destination branch
            $shipment->refresh();
            $routeProgress = app(TransferRouteProgressService::class)->resolveForShipment($shipment, null, true);
            $routeUpdates = [];
            if (!empty($routeProgress['has_route']) && empty($routeProgress['is_at_destination'])) {
                $routeUpdates = [
                    'transfer_route_id'  => $routeProgress['transfer_route_id'] ?? null,
                    'next_hop_branch_id' => $routeProgress['next_hop_branch_id'] ?? null,
                    'path_text'          => $routeProgress['path_text'] ?? null,
                    'route_code'         => $routeProgress['route_code'] ?? null,
                    'route_name'         => $routeProgress['route_name'] ?? null,
                    'route_type'         => 'inter_branch',
                ];
            } else {
                $routeUpdates = [
                    'transfer_route_id'  => null,
                    'next_hop_branch_id' => null,
                    'path_text'          => null,
                    'route_code'         => null,
                    'route_name'         => null,
                    'route_type'         => 'same_branch',
                ];
                if ($shipment->status === CourierStatus::SORTED_FOR_TRANSFER && !empty($routeProgress['is_at_destination'])) {
                    $routeUpdates['status'] = CourierStatus::SORTED_FOR_DELIVERY;
                    $newStatus = CourierStatus::SORTED_FOR_DELIVERY;
                }
            }
            $filteredRouteUpdates = array_intersect_key($routeUpdates, $columns);
            if ($filteredRouteUpdates !== []) {
                $shipment->update($filteredRouteUpdates);
            }

            // Clear stale planned route steps when destination branch changes
            if ($branchChanged && DB::getSchemaBuilder()->hasTable('shipment_route_steps')) {
                DB::table('shipment_route_steps')
                    ->where('shipment_id', $shipment->id)
                    ->when(
                        DB::getSchemaBuilder()->hasColumn('shipment_route_steps', 'dispatch_manifest_id'),
                        fn ($q) => $q->whereNull('dispatch_manifest_id')
                    )
                    ->delete();
            }

            // Synchronize secondary tables if they exist
            if (DB::getSchemaBuilder()->hasTable('shipment_charges')) {
                DB::table('shipment_charges')
                    ->where('shipment_id', $shipment->id)
                    ->update([
                        'delivery_charge' => $preview['new_delivery_charge'],
                        'breakdown'       => json_encode($preview['breakdown']),
                        'updated_at'      => now(),
                    ]);
            }

            if (DB::getSchemaBuilder()->hasTable('pod_transactions')) {
                DB::table('pod_transactions')
                    ->where('shipment_id', $shipment->id)
                    ->update([
                        'delivery_charge' => $preview['new_delivery_charge'],
                        'total_collected' => $preview['new_total_collectable_amount'],
                        'updated_at'      => now(),
                    ]);
            }

            // Create tracking event recording location change & charge recalculation
            $oldFee = number_format($preview['old_delivery_charge'], 2);
            $newFee = number_format($preview['new_delivery_charge'], 2);
            $addrText = $deliveryAddress ? "to '{$deliveryAddress}'" : 'coordinates';
            $description = "Delivery location updated {$addrText}. Delivery charge recalculated from NPR {$oldFee} to NPR {$newFee}.";

            if ($riderAction === 'unassigned_for_transfer') {
                $description .= " Destination branch shifted to #{$newBranchId}. Removed from rider and queued for branch transfer.";
            } elseif ($riderAction === 'unassigned_for_reassignment') {
                $description .= " Removed from current rider and returned to delivery assignment queue.";
            } elseif ($riderAction === 'kept_for_new_address') {
                $description .= " Assigned rider retained with updated delivery coordinates and collectable amount.";
            }

            $this->createTrackingEvent(
                shipment: $shipment,
                oldStatus: $oldStatus,
                newStatus: $newStatus,
                description: $description
            );

            $fresh = $shipment->fresh();
            $fresh->pricing_update = [
                'old_delivery_charge'          => $preview['old_delivery_charge'],
                'new_delivery_charge'          => $preview['new_delivery_charge'],
                'charge_difference'            => $preview['charge_difference'],
                'old_total_collectable_amount' => $preview['old_total_collectable_amount'],
                'new_total_collectable_amount' => $preview['new_total_collectable_amount'],
                'destination_branch'           => $preview['destination_branch'],
                'branch_changed'               => $branchChanged,
                'rider_action'                 => $riderAction,
                'distance_km'                  => $preview['distance_km'],
                'delivery_charge_breakdown'    => $preview['breakdown'],
            ];

            // Notify store via Webhook & broadcast real-time update
            try {
                app(\Modules\Webhook\Services\WebhookService::class)->queueShipmentEvent(
                    $fresh,
                    'shipment.location_updated',
                    $fresh->pricing_update
                );
            } catch (\Throwable $e) {
                report($e);
            }

            try {
                if (class_exists(\App\Events\ShipmentStatusUpdated::class)) {
                    event(new \App\Events\ShipmentStatusUpdated($fresh));
                }
            } catch (\Throwable) {
            }

            return $fresh;
        });
    }

    /**
     * Super-admin / admin reconciliation: re-resolves destination branch,
     * transfer route / next hop, delivery charge, and POD/collectable totals
     * from current coordinates and packet products, and syncs connected tables.
     */
    public function reconcileShipment(
        Shipment $shipment,
        ?int $userId = null
    ): Shipment {
        return DB::transaction(function () use ($shipment, $userId) {
            $shipment = Shipment::query()
                ->lockForUpdate()
                ->findOrFail($shipment->id);

            $preview = $this->previewDeliveryLocationRecalculation($shipment, []);

            $paidBy = strtolower((string) ($shipment->delivery_charge_paid_by ?? 'merchant'));
            $paymentType = strtolower((string) ($shipment->payment_type ?? $shipment->payment_method ?? ''));
            $isPod = in_array($paymentType, ['pod', 'cod', 'to_pay'], true);
            $newDeliveryCharge = (float) $preview['new_delivery_charge'];
            $oldDeliveryCharge = (float) $preview['old_delivery_charge'];

            $packetProducts = is_array($shipment->packet_products) ? $shipment->packet_products : [];
            $hasPacketProducts = count($packetProducts) > 0;
            if ($hasPacketProducts) {
                $goodsValue = 0.0;
                foreach ($packetProducts as $item) {
                    $qty = (float) ($item['quantity'] ?? $item['qty'] ?? 1);
                    $unit = (float) ($item['unit_price'] ?? $item['price'] ?? 0);
                    $lineTotal = isset($item['total']) ? (float) $item['total'] : ($qty * $unit);
                    $goodsValue += max(0, $lineTotal);
                }
                $goodsValue = round($goodsValue, 2);
            } else {
                $currentCollectable = (float) ($shipment->total_collectable_amount ?? $shipment->total_collectable ?? $shipment->pod_amount ?? 0);
                $goodsValue = $isPod
                    ? max(0, round($currentCollectable - ($paidBy === 'customer' ? $oldDeliveryCharge : 0), 2))
                    : 0.0;
            }

            $reconciledCollectable = $isPod
                ? round($goodsValue + ($paidBy === 'customer' ? $newDeliveryCharge : 0), 2)
                : 0.0;

            $destBranchId = $preview['destination_branch']['branch_id'] ?? $shipment->destination_branch_id;
            $destSubBranchId = $preview['destination_branch']['sub_branch_id'] ?? $shipment->destination_sub_branch_id;
            $branchChanged = ((int) $destBranchId > 0 && (int) $destBranchId !== (int) $shipment->destination_branch_id);

            $updatePayload = [
                'destination_branch_id'     => $destBranchId,
                'destination_sub_branch_id' => $destSubBranchId,
                'delivery_charge'           => $newDeliveryCharge,
                'delivery_fee'              => $newDeliveryCharge,
                'delivery_charge_breakdown' => $preview['breakdown'],
                'pod_charge'                => $preview['pod_charge'],
                'total_collectable_amount'  => $reconciledCollectable,
                'total_collectable'         => $reconciledCollectable,
                'pod_amount'                => $reconciledCollectable,
            ];
            if ($preview['distance_km'] !== null) {
                $updatePayload['route_distance_km'] = $preview['distance_km'];
            }

            $columns = $this->shipmentColumns();
            $filtered = array_intersect_key($updatePayload, $columns);
            $shipment->update($filtered);
            $shipment->refresh();

            $routeProgress = app(TransferRouteProgressService::class)->resolveForShipment($shipment, null, true);
            $oldStatus = $shipment->status;
            $newStatus = $shipment->status;
            $isSameBranch = empty($routeProgress['has_route']) || !empty($routeProgress['is_at_destination']);

            $routeUpdates = !$isSameBranch
                ? [
                    'transfer_route_id'  => $routeProgress['transfer_route_id'] ?? null,
                    'next_hop_branch_id' => $routeProgress['next_hop_branch_id'] ?? null,
                    'path_text'          => $routeProgress['path_text'] ?? null,
                    'route_code'         => $routeProgress['route_code'] ?? null,
                    'route_name'         => $routeProgress['route_name'] ?? null,
                    'route_type'         => 'inter_branch',
                ]
                : [
                    'transfer_route_id'  => null,
                    'next_hop_branch_id' => null,
                    'path_text'          => null,
                    'route_code'         => null,
                    'route_name'         => null,
                    'route_type'         => 'same_branch',
                ];

            if ($isSameBranch && $shipment->status === CourierStatus::SORTED_FOR_TRANSFER && !empty($routeProgress['is_at_destination'])) {
                $routeUpdates['status'] = CourierStatus::SORTED_FOR_DELIVERY;
                $newStatus = CourierStatus::SORTED_FOR_DELIVERY;
            }

            $filteredRouteUpdates = array_intersect_key($routeUpdates, $columns);
            if ($filteredRouteUpdates !== []) {
                $shipment->update($filteredRouteUpdates);
            }

            if (($branchChanged || $isSameBranch) && DB::getSchemaBuilder()->hasTable('shipment_route_steps')) {
                DB::table('shipment_route_steps')
                    ->where('shipment_id', $shipment->id)
                    ->when(
                        DB::getSchemaBuilder()->hasColumn('shipment_route_steps', 'dispatch_manifest_id'),
                        fn ($q) => $q->whereNull('dispatch_manifest_id')
                    )
                    ->delete();
            }

            if (DB::getSchemaBuilder()->hasTable('shipment_charges')) {
                DB::table('shipment_charges')
                    ->where('shipment_id', $shipment->id)
                    ->update([
                        'delivery_charge' => $newDeliveryCharge,
                        'breakdown'       => json_encode($preview['breakdown']),
                        'updated_at'      => now(),
                    ]);
            }

            if (DB::getSchemaBuilder()->hasTable('pod_transactions')) {
                DB::table('pod_transactions')
                    ->where('shipment_id', $shipment->id)
                    ->update([
                        'delivery_charge' => $newDeliveryCharge,
                        'total_collected' => $reconciledCollectable,
                        'updated_at'      => now(),
                    ]);
            }

            if (DB::getSchemaBuilder()->hasTable('delivery_assignments')) {
                DB::table('delivery_assignments')
                    ->where('shipment_id', $shipment->id)
                    ->whereIn('status', ['assigned', 'accepted', 'out_for_delivery'])
                    ->update([
                        'pod_collected_amount' => $reconciledCollectable,
                        'updated_at'           => now(),
                    ]);
            }

            $this->createTrackingEvent(
                shipment: $shipment,
                oldStatus: $oldStatus,
                newStatus: $newStatus,
                description: sprintf(
                    'Shipment reconciled by admin: delivery charge NPR %s, POD total NPR %s.',
                    number_format($newDeliveryCharge, 2),
                    number_format($reconciledCollectable, 2)
                )
            );

            $fresh = $shipment->fresh();
            try {
                app(\Modules\Webhook\Services\WebhookService::class)->queueShipmentEvent(
                    $fresh,
                    'shipment.location_updated',
                    [
                        'reconciled'                   => true,
                        'old_delivery_charge'          => $oldDeliveryCharge,
                        'new_delivery_charge'          => $newDeliveryCharge,
                        'new_total_collectable_amount' => $reconciledCollectable,
                        'destination_branch'           => $preview['destination_branch'],
                    ]
                );
            } catch (\Throwable $e) {
                report($e);
            }

            return $fresh;
        });
    }

    /**
     * Re-open a pre-pickup cancelled shipment back to awaiting_pickup.
     */
    public function reopenForPickup(
        Shipment $shipment,
        ?int $userId = null,
        ?string $reason = 'Re-opened for new pickup'
    ): Shipment {
        return DB::transaction(function () use ($shipment, $userId, $reason) {
            $shipment = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if ($shipment->status !== CourierStatus::CANCELLED) {
                throw ValidationException::withMessages([
                    'status' => ['Only cancelled shipments can be re-opened for pickup.'],
                ]);
            }

            if ($shipment->current_branch_id || $shipment->picked_up_at) {
                throw ValidationException::withMessages([
                    'status' => ['This shipment was already picked up. Use Return to Store instead.'],
                ]);
            }

            $oldStatus = $shipment->status;
            $shipment->status = CourierStatus::AWAITING_PICKUP;
            $shipment->merchant_status = CourierStatus::merchantStatus(CourierStatus::AWAITING_PICKUP);
            $shipment->cancelled_at = null;
            if (array_key_exists('cancel_reason', $this->shipmentColumns())) {
                $shipment->cancel_reason = null;
            }
            $shipment->save();

            $this->createTrackingEvent(
                shipment: $shipment,
                oldStatus: $oldStatus,
                newStatus: CourierStatus::AWAITING_PICKUP,
                description: $reason ?: 'Shipment re-opened for new pickup.',
                createdBy: $userId
            );

            $fresh = $shipment->fresh();

            try {
                if (class_exists(\App\Events\ShipmentStatusUpdated::class)) {
                    event(new \App\Events\ShipmentStatusUpdated($fresh));
                }
            } catch (\Throwable) {
            }

            return $fresh;
        });
    }
}

