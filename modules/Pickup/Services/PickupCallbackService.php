<?php

declare(strict_types=1);

namespace Modules\Pickup\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Merchant\Models\Merchant;
use Modules\Pickup\Jobs\SendPickupCallback;
use Modules\Pickup\Models\PickupRequest;
use Modules\Shipment\Models\Shipment;

/**
 * Builds pickup-lifecycle callback payloads and dispatches them to the
 * store partner via SendPickupCallback.
 *
 * Every dispatch is queued afterCommit() so the callback only fires once
 * the surrounding DB transaction (in PickupRequestService) has committed.
 *
 * Callbacks are best-effort: a missing callback URL is handled inside the
 * job, and a failed HTTP call is retried by the job, never breaking the
 * pickup workflow itself.
 */
final class PickupCallbackService
{
    /*
    |--------------------------------------------------------------------------
    | pickup.rider_assigned
    |--------------------------------------------------------------------------
    */
    public function riderAssigned(PickupRequest $pickup): void
    {
        $this->dispatchPickupEvent(
            pickup: $pickup,
            event: 'pickup.rider_assigned',
        );
    }

    /*
    |--------------------------------------------------------------------------
    | pickup.rider_accepted
    |--------------------------------------------------------------------------
    */
    public function riderAccepted(PickupRequest $pickup): void
    {
        $this->dispatchPickupEvent(
            pickup: $pickup,
            event: 'pickup.rider_accepted',
        );
    }

    /*
    |--------------------------------------------------------------------------
    | pickup.rider_started
    |--------------------------------------------------------------------------
    */
    public function riderStarted(PickupRequest $pickup): void
    {
        $this->dispatchPickupEvent(
            pickup: $pickup,
            event: 'pickup.rider_started',
        );
    }

    /*
    |--------------------------------------------------------------------------
    | pickup.rider_arrived
    |--------------------------------------------------------------------------
    */
    public function riderArrived(PickupRequest $pickup): void
    {
        $this->dispatchPickupEvent(
            pickup: $pickup,
            event: 'pickup.rider_arrived',
        );
    }

    /*
    |--------------------------------------------------------------------------
    | shipment.collected
    |--------------------------------------------------------------------------
    */
    public function shipmentCollected(
        PickupRequest $pickup,
        Shipment $shipment,
    ): void {
        $merchantId = (int) $pickup->merchant_id;

        if ($merchantId <= 0) {
            return;
        }

        $payload = [
            'event_id' => $this->eventId('shipment_collected'),
            'event' => 'shipment.collected',
            'occurred_at' => $this->now(),
            'merchant_id' => $merchantId,
            'pickup' => [
                'request_number' => $pickup->request_number,
                'status' => $pickup->status,
            ],
            'shipment' => [
                'id' => (int) $shipment->id,
                'tracking_number' => $shipment->tracking_number,
                'merchant_order_id' => $shipment->merchant_order_id,
                'status' => $shipment->status,
            ],
        ];

        $this->dispatch($merchantId, $payload);
    }

    /*
    |--------------------------------------------------------------------------
    | pickup.completed
    |--------------------------------------------------------------------------
    */
    public function pickupCompleted(PickupRequest $pickup): void
    {
        $merchantId = (int) $pickup->merchant_id;

        if ($merchantId <= 0) {
            return;
        }

        $shipments = $pickup
            ->activeShipments()
            ->get()
            ->map(static function (Shipment $shipment): array {
                return [
                    'id' => (int) $shipment->id,
                    'tracking_number' => $shipment->tracking_number,
                    'merchant_order_id' => $shipment->merchant_order_id,
                    'status' => $shipment->status,
                ];
            })
            ->values()
            ->all();

        $payload = [
            'event_id' => $this->eventId('pickup_completed'),
            'event' => 'pickup.completed',
            'occurred_at' => $this->now(),
            'merchant_id' => $merchantId,
            'pickup' => [
                'id' => (int) $pickup->id,
                'request_number' => $pickup->request_number,
                'store_reference' => $pickup->store_reference,
                'status' => $pickup->status,
                'store_confirmed' => (bool) ($pickup->store_confirmed ?? false),
                'store_confirmation_status' => $pickup->store_confirmation_status,
                'store_confirmed_at' => $pickup->store_confirmed_at?->toIso8601String(),
                'pickup_location_id' => $pickup->pickup_location_id !== null
                    ? (int) $pickup->pickup_location_id
                    : null,
                'completed_at' => optional($pickup->completed_at)
                    ->toIso8601String(),
            ],
            'shipments' => $shipments,
        ];

        $this->dispatch($merchantId, $payload);
    }

    /*
    |--------------------------------------------------------------------------
    | pickup.collected
    |
    | Fired once, when every shipment in the pickup has been collected from the
    | merchant and the pickup transitions to COLLECTED.
    |--------------------------------------------------------------------------
    */
    public function pickupCollected(PickupRequest $pickup): void
    {
        $merchantId = (int) $pickup->merchant_id;
        if ($merchantId <= 0) {
            return;
        }

        $collected = $pickup->shipments()
            ->wherePivotNull('removed_at')
            ->where('shipments.status', '!=', 'cancelled')
            ->get(['shipments.id', 'shipments.tracking_number']);

        $detachedIds = \Illuminate\Support\Facades\DB::table('pickup_request_shipments')
            ->where('pickup_request_id', $pickup->id)
            ->whereNotNull('removed_at')
            ->pluck('shipment_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $payload = [
            'event_id' => $this->eventId('pickup.collected'),
            'event' => 'pickup.collected',
            'occurred_at' => $this->now(),
            'merchant_id' => $merchantId,
            'pickup' => [
                'id' => (int) $pickup->id,
                'request_number' => $pickup->request_number,
                'store_reference' => $pickup->store_reference,
                'status' => $pickup->status,
                'store_confirmed' => (bool) ($pickup->store_confirmed ?? false),
                'store_confirmation_status' => $pickup->store_confirmation_status,
                'store_confirmed_at' => $pickup->store_confirmed_at?->toIso8601String(),
                'pickup_location_id' => $pickup->pickup_location_id !== null
                    ? (int) $pickup->pickup_location_id
                    : null,
                'rider' => $this->riderPayload($pickup),
                'collected_shipment_ids' => $collected->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'collected_tracking_numbers' => $collected->pluck('tracking_number')->values()->all(),
                'detached_shipment_ids' => $detachedIds,
            ],
        ];

        $this->dispatch($merchantId, $payload);
    }

    /*
    |--------------------------------------------------------------------------
    | pickup.cancelled
    |--------------------------------------------------------------------------
    */
    public function pickupCancelled(PickupRequest $pickup, ?string $reason = null): void
    {
        $this->dispatchPickupEvent(
            pickup: $pickup,
            event: 'pickup.cancelled',
            extra: $reason !== null ? ['reason' => $reason] : [],
        );
    }

    /*
    |--------------------------------------------------------------------------
    | pickup.failed
    |--------------------------------------------------------------------------
    */
    public function pickupFailed(PickupRequest $pickup, ?string $reason = null): void
    {
        $this->dispatchPickupEvent(
            pickup: $pickup,
            event: 'pickup.failed',
            extra: $reason !== null ? ['reason' => $reason] : [],
        );
    }

    /*
    |--------------------------------------------------------------------------
    | pickup.shipment_detached
    |--------------------------------------------------------------------------
    */
    public function shipmentDetached(
        PickupRequest $pickup,
        Shipment $shipment,
        string $reason,
    ): void {
        $merchantId = (int) $pickup->merchant_id;
        if ($merchantId <= 0) {
            return;
        }

        $payload = [
            'event_id' => $this->eventId('pickup.shipment_detached'),
            'event' => 'pickup.shipment_detached',
            'occurred_at' => $this->now(),
            'merchant_id' => $merchantId,
            'pickup' => [
                'id' => (int) $pickup->id,
                'request_number' => $pickup->request_number,
                'store_reference' => $pickup->store_reference,
                'status' => $pickup->status,
            ],
            'shipment' => [
                'id' => (int) $shipment->id,
                'tracking_number' => $shipment->tracking_number,
                'status' => $shipment->status,
            ],
            'reason' => $reason,
        ];

        $this->dispatch($merchantId, $payload);
    }

    /*
    |--------------------------------------------------------------------------
    | pickup.on_way_to_branch
    |
    | Fired when the rider leaves the merchant with the collected shipments and
    | starts transit to the origin branch.
    |--------------------------------------------------------------------------
    */
    public function pickupOnWayToBranch(PickupRequest $pickup): void
    {
        $this->dispatchPickupEvent(
            pickup: $pickup,
            event: 'pickup.on_way_to_branch',
        );
    }

    /*
    |--------------------------------------------------------------------------
    | pickup.store_confirmed
    |
    | Fired when the store confirms (or flags a discrepancy on) the shipments
    | picked up for this pickup request, keeping both systems in sync.
    |--------------------------------------------------------------------------
    */
    public function storeConfirmed(PickupRequest $pickup): void
    {
        $pickup->loadMissing('shipments');

        $confirmedTrackings = is_array($pickup->store_confirmed_shipments)
            ? $pickup->store_confirmed_shipments
            : [];

        $missingShipments = $pickup->shipments
            ->filter(static fn ($s) => ! in_array($s->tracking_number, $confirmedTrackings, true))
            ->map(static fn ($s) => [
                'id' => (int) $s->id,
                'tracking_number' => $s->tracking_number,
                'status' => $s->status,
                'collection_status' => $s->pivot?->collection_status,
            ])
            ->values()
            ->all();

        $this->dispatchPickupEvent(
            pickup: $pickup,
            event: 'pickup.store_confirmed',
            extra: [
                'store_confirmed' => (bool) ($pickup->store_confirmed ?? false),
                'store_confirmation_status' => $pickup->store_confirmation_status,
                'store_confirmed_at' => $pickup->store_confirmed_at?->toIso8601String(),
                'store_confirmed_by_name' => $pickup->store_confirmed_by_name,
                'store_confirmed_shipments' => $confirmedTrackings,
                'missing_shipments' => $missingShipments,
                'store_confirmation_note' => $pickup->store_confirmation_note,
                'shipments' => $pickup->shipments->map(static fn ($s) => [
                    'id' => (int) $s->id,
                    'tracking_number' => $s->tracking_number,
                    'status' => $s->status,
                    'collection_status' => $s->pivot?->collection_status,
                ])->values()->all(),
            ],
        );
    }

    /*
    |--------------------------------------------------------------------------
    | shipment.received_at_origin
    |--------------------------------------------------------------------------
    */
    public function shipmentReceivedAtOrigin(
        PickupRequest $pickup,
        Shipment $shipment,
    ): void {
        $merchantId = (int) $pickup->merchant_id;

        if ($merchantId <= 0) {
            return;
        }

        $payload = [
            'event_id' => $this->eventId('shipment_received_origin'),
            'event' => 'shipment.received_at_origin',
            'occurred_at' => $this->now(),
            'merchant_id' => $merchantId,
            'pickup' => [
                'request_number' => $pickup->request_number,
                'status' => $pickup->status,
            ],
            'shipment' => [
                'id' => (int) $shipment->id,
                'tracking_number' => $shipment->tracking_number,
                'merchant_order_id' => $shipment->merchant_order_id,
                'status' => $shipment->status,
                'weight' => (float) ($shipment->weight ?? 1.5),
                'actual_weight' => (float) ($shipment->actual_weight ?? $shipment->weight ?? 1.5),
                'volumetric_weight' => (float) ($shipment->volumetric_weight ?? 0),
                'chargeable_weight' => (float) ($shipment->chargeable_weight ?? $shipment->weight ?? 1.5),
                'length_cm' => $shipment->length_cm !== null ? (float) $shipment->length_cm : null,
                'width_cm' => $shipment->width_cm !== null ? (float) $shipment->width_cm : null,
                'height_cm' => $shipment->height_cm !== null ? (float) $shipment->height_cm : null,
                'delivery_charge' => (float) ($shipment->delivery_charge ?? 0),
                'delivery_charge_paid_by' => $shipment->delivery_charge_paid_by,
                'delivery_free_by' => $shipment->delivery_free_by,
                'pod_amount' => (float) ($shipment->pod_amount ?? 0),
                'total_collectable_amount' => (float) ($shipment->total_collectable_amount ?? 0),
                'delivery_charge_breakdown' => $shipment->delivery_charge_breakdown,
                'origin_branch_id' => $shipment->origin_branch_id !== null
                    ? (int) $shipment->origin_branch_id
                    : null,
                'origin_sub_branch_id' => $shipment->origin_sub_branch_id !== null
                    ? (int) $shipment->origin_sub_branch_id
                    : null,
            ],
        ];

        $this->dispatch($merchantId, $payload);
    }

    /*
    |--------------------------------------------------------------------------
    | Manual re-send
    |
    | Rebuilds and re-dispatches a callback for a given pickup + event using
    | the pickup's CURRENT state. Used by the admin "resend callback" action
    | to replay an event to the store partner (e.g. after a delivery failure
    | or a 422 that has since been fixed).
    |
    | Shipment-scoped events (shipment.collected / shipment.received_at_origin)
    | require a shipment; the caller must pass one for those events.
    |--------------------------------------------------------------------------
    */
    public const RESENDABLE_EVENTS = [
        'pickup.rider_assigned',
        'pickup.rider_started',
        'pickup.rider_arrived',
        'pickup.collected',
        'pickup.on_way_to_branch',
        'pickup.store_confirmed',
        'pickup.completed',
        'shipment.collected',
        'shipment.received_at_origin',
    ];

    public function resend(
        PickupRequest $pickup,
        string $event,
        ?Shipment $shipment = null,
    ): void {
        switch ($event) {
            case 'pickup.rider_assigned':
                $this->riderAssigned($pickup);
                break;

            case 'pickup.rider_started':
                $this->riderStarted($pickup);
                break;

            case 'pickup.rider_arrived':
                $this->riderArrived($pickup);
                break;

            case 'pickup.collected':
                $this->pickupCollected($pickup);
                break;

            case 'pickup.on_way_to_branch':
                $this->pickupOnWayToBranch($pickup);
                break;

            case 'pickup.store_confirmed':
                $this->storeConfirmed($pickup);
                break;

            case 'pickup.completed':
                $this->pickupCompleted($pickup);
                break;

            case 'pickup.cancelled':
                $this->pickupCancelled($pickup);
                break;

            case 'pickup.failed':
                $this->pickupFailed($pickup, $pickup->failed_reason);
                break;

            case 'shipment.collected':
                if ($shipment === null) {
                    throw new \InvalidArgumentException(
                        'A shipment is required to resend shipment.collected.'
                    );
                }
                $this->shipmentCollected($pickup, $shipment);
                break;

            case 'shipment.received_at_origin':
                if ($shipment === null) {
                    throw new \InvalidArgumentException(
                        'A shipment is required to resend shipment.received_at_origin.'
                    );
                }
                $this->shipmentReceivedAtOrigin($pickup, $shipment);
                break;

            default:
                throw new \InvalidArgumentException(
                    'Unsupported pickup callback event: ' . $event
                );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Shared builder for the pickup-level rider events
    | (rider_assigned / rider_started / rider_arrived)
    |--------------------------------------------------------------------------
    */
    private function dispatchPickupEvent(
        PickupRequest $pickup,
        string $event,
        array $extra = [],
    ): void {
        $merchantId = (int) $pickup->merchant_id;

        if ($merchantId <= 0) {
            return;
        }

        $payload = [
            'event_id' => $this->eventId($event),
            'event' => $event,
            'occurred_at' => $this->now(),
            'merchant_id' => $merchantId,
            'pickup' => array_merge([
                'id' => (int) $pickup->id,
                'request_number' => $pickup->request_number,
                'store_reference' => $pickup->store_reference,
                'status' => $pickup->status,
                'store_confirmed' => (bool) ($pickup->store_confirmed ?? false),
                'store_confirmation_status' => $pickup->store_confirmation_status,
                'store_confirmed_at' => $pickup->store_confirmed_at?->toIso8601String(),
                'pickup_location_id' => $pickup->pickup_location_id !== null
                    ? (int) $pickup->pickup_location_id
                    : null,
                'rider' => $this->riderPayload($pickup),
            ], $extra),
        ];

        $this->dispatch($merchantId, $payload);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function riderPayload(PickupRequest $pickup): ?array
    {
        $rider = $pickup->assignedStaff
            ?? ($pickup->assigned_to
                ? \App\Models\User::query()->find($pickup->assigned_to)
                : null);

        if (! $rider) {
            return null;
        }

        return [
            'id' => (int) $rider->id,
            'name' => $rider->name,
            'phone' => $rider->phone,
        ];
    }

    /**
     * Queue the delivery job for a pickup callback event.
     *
     * @param  array<string, mixed>  $payload
     */
    private function dispatch(int $merchantId, array $payload): void
    {
        $callbackUrl = trim(
            (string) Merchant::query()
                ->whereKey($merchantId)
                ->value('integration_callback_url')
        );

        Log::warning('Pickup callback queued.', [
            'merchant_id' => $merchantId,
            'event' => $payload['event'] ?? null,
            'event_id' => $payload['event_id'] ?? null,
            'has_callback_url' => $callbackUrl !== '',
            /*
             * Full event payload (before the job prepends
             * application_number / merchant_reference). Logged so every
             * pickup callback event can be inspected in storage/logs.
             * Uses warning level so it is not filtered out by a production
             * LOG_LEVEL of warning/error.
             */
            'payload' => $payload,
        ]);

        SendPickupCallback::dispatch($merchantId, $payload)
            ->afterCommit()
            ->onQueue('webhooks');
    }

    private function eventId(string $prefix): string
    {
        $clean = str_replace('.', '_', $prefix);

        return 'evt_' . $clean . '_' . Str::lower(Str::random(24));
    }

    private function now(): string
    {
        return now()->toIso8601String();
    }
}
