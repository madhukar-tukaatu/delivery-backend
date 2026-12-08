<?php

declare (strict_types = 1);

namespace Modules\Shipment\Models;

use App\Support\CourierStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Branch\Models\Branch;
use Modules\Delivery\Models\DeliveryAssignment;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Models\MerchantPickupLocation;
use Modules\Pickup\Models\PickupRequest;
use Modules\Routing\Models\ShipmentRouteStep;
use Modules\Tracking\Models\TrackingEvent;

class Shipment extends Model
{
<<<<<<< HEAD
    use \Illuminate\Database\Eloquent\SoftDeletes;
=======
    use SoftDeletes;
>>>>>>> origin/main

    protected $guarded = [];

    /**
     * Computed attributes serialized into JSON so every view (Shipments,
     * Pickups, Transfers) shows a single, consistent transfer status without
     * re-deriving the logic on the frontend.
     */
    protected $appends = [
        'is_transfer',
        'transfer_stage',
        'transfer_stage_label',
        'hop_meta',
        'collect_amount',
        'retries_left',
        'can_retry_delivery',
    ];

    private static array $branchNameCache = [];

    public static function getCachedBranchName(?int $branchId): ?string
    {
        if (! $branchId) {
            return null;
        }

        return self::$branchNameCache[$branchId] ??= \Modules\Branch\Models\Branch::query()->whereKey($branchId)->value('name');
    }

    protected static function booted(): void
    {
        static::saved(function (Shipment $shipment) {
            if (strtolower((string) $shipment->status) === 'delivered' && ($shipment->wasChanged('status') || ! $shipment->branch_share_status)) {
                try {
                    app(\Modules\Billing\Services\BranchShareService::class)->ensureForShipment($shipment);
                } catch (\Throwable $e) {
                    report($e);
                }
                try {
                    app(\Modules\Billing\Services\BranchCommissionService::class)->autoEnsureForShipment($shipment, false);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });
    }

    /**
     * Amount the rider collects at the door. Same rule as the shipment
     * drawer and settlement (cashPodAmount): POD collects pod_amount (the
     * order total, delivery already included when the customer pays it);
     * total_collectable_amount is only a fallback when pod_amount is empty.
     * Prepaid shipments collect nothing.
     */
    public function getCollectAmountAttribute(): float
    {
        $type = strtolower((string) ($this->attributes['payment_type'] ?? ''));
        if (! in_array($type, ['pod', 'cod', 'to_pay'], true)) {
            return 0.0;
        }

        foreach (['pod_amount', 'total_collectable_amount', 'total_collectable'] as $field) {
            $value = (float) ($this->attributes[$field] ?? 0);
            if ($value > 0) {
                return round($value, 2);
            }
        }

        return 0.0;
    }

    /**
     * Number of remaining delivery attempts allowed before return to store is required.
     * Default maximum attempts is 3.
     */
    public function getRetriesLeftAttribute(): int
    {
        $max = (int) ($this->attributes['max_delivery_attempts'] ?? 3);
        if ($max <= 0) {
            $max = 3;
        }
        $failed = (int) ($this->attributes['failed_attempts'] ?? 0);

        return max(0, $max - $failed);
    }

    /**
     * Whether this shipment can be scheduled for another delivery attempt.
     */
    public function getCanRetryDeliveryAttribute(): bool
    {
        return $this->retries_left > 0;
    }

    /**
     * True when the parcel must move between two different branch "nodes"
     * (origin node != destination node). A node is the sub-branch id when
     * present, otherwise the main branch id. This mirrors
     * ShipmentSortingService::classify().
     */
    public function getIsTransferAttribute(): bool
    {
        $originNode      = $this->origin_sub_branch_id ?? $this->origin_branch_id;
        $destinationNode = $this->destination_sub_branch_id ?? $this->destination_branch_id;

        if ($originNode === null || $destinationNode === null) {
            return false;
        }

        return (int) $originNode !== (int) $destinationNode;
    }

    /**
     * A coarse, transfer-focused stage derived from the raw shipment status.
     * Only meaningful for cross-branch shipments; returns null otherwise so
     * local last-mile deliveries are never shown as transfers.
     *
     * Values: ready_to_dispatch | in_transit | received | out_for_delivery
     *         | delivered | returning | cancelled | null
     */
    public function getTransferStageAttribute(): ?string
    {
        if (! $this->is_transfer) {
            return null;
        }

        // A cross-branch parcel sorted for delivery is ambiguous: at the
        // ORIGIN it still needs to be dispatched; at the DESTINATION it has
        // already arrived and is now a local last-mile job.
        if ($this->status === CourierStatus::SORTED_FOR_DELIVERY) {
            $atDestination = $this->current_branch_id !== null
            && (int) $this->current_branch_id === (int) $this->destination_branch_id;

            return $atDestination ? 'received' : 'ready_to_dispatch';
        }

        return match ($this->status) {
            CourierStatus::SORTED_FOR_TRANSFER,
            CourierStatus::RECEIVED_AT_ORIGIN_BRANCH,
            CourierStatus::PICKED_UP                          => 'ready_to_dispatch',

            CourierStatus::IN_TRANSIT,
            CourierStatus::DISPATCHED_TO_DESTINATION_BRANCH,
            CourierStatus::RECEIVED_AT_TRANSIT_HUB            => 'in_transit',

            CourierStatus::RECEIVED_AT_DESTINATION_BRANCH,
            CourierStatus::RECEIVED_AT_DESTINATION_SUB_BRANCH => 'received',

            CourierStatus::ASSIGNED_TO_RIDER,
            CourierStatus::OUT_FOR_DELIVERY                   => 'out_for_delivery',

            CourierStatus::DELIVERED                          => 'delivered',

            CourierStatus::RETURN_INITIATED                   => 'returning',

            CourierStatus::CANCELLED                          => 'cancelled',

            default                                           => null,
        };
    }

    /**
     * Human-readable label for the transfer stage. Null for non-transfers.
     */
    public function getTransferStageLabelAttribute(): ?string
    {
        return match ($this->transfer_stage) {
            'ready_to_dispatch' => 'Ready to Dispatch',
            'in_transit'        => 'In Transit',
            'received'          => 'Received at Destination',
            'out_for_delivery'  => 'Out for Delivery',
            'delivered'         => 'Delivered',
            'returning'         => 'Returning',
            'cancelled'         => 'Cancelled',
            default             => null,
        };
    }

    /**
     * Hop-by-hop display metadata for transfer boards.
     * Prefer persisted next_hop / path columns; fall back to open manifest.
     */
    public function getHopMetaAttribute(): ?array
    {
        if (! $this->is_transfer) {
            return null;
        }

        $nextHopId = $this->attributes['next_hop_branch_id'] ?? null;
        $pathText  = $this->attributes['path_text'] ?? null;
        $routeId   = $this->attributes['transfer_route_id'] ?? null;
        $legIndex  = $this->attributes['transfer_leg_index'] ?? null;

        // Prefer live progress injected by TransferController (group_by_next_hop)
        // so stale next_hop_branch_id (often final dest after pre-route sort) cannot win.
        $live = $this->attributes['_hop_progress'] ?? null;
        if (is_array($live) && ! empty($live['next_hop_branch_id'])) {
            $nextHopId = $live['next_hop_branch_id'];
            $routeId   = $live['transfer_route_id'] ?? $routeId;
            $legIndex  = $live['transfer_leg_index'] ?? $legIndex;
            $pathText  = $live['path_text'] ?? $pathText;
            if (! empty($live['route_code'])) {
                $this->attributes['route_code'] = $live['route_code'];
            }
            if (! empty($live['route_name'])) {
                $this->attributes['route_name'] = $live['route_name'];
            }
        } else {
            $status = (string) ($this->attributes['status'] ?? '');
            $isTransferActive = in_array($status, [
                CourierStatus::SORTED_FOR_TRANSFER,
                CourierStatus::IN_TRANSIT,
                CourierStatus::RECEIVED_AT_TRANSIT_HUB,
                CourierStatus::DISPATCHED_TO_DESTINATION_BRANCH,
                CourierStatus::RECEIVED_AT_ORIGIN_BRANCH,
            ], true);

            // Re-resolve only for active cross-branch parcels when next hop looks stale.
            // Avoids N+1 queries on delivered, completed, or last-mile delivery rows.
            $destId = (int) ($this->attributes['destination_branch_id'] ?? $this->attributes['destination_sub_branch_id'] ?? 0);
            $looksStale = $nextHopId !== null && $destId > 0 && (int) $nextHopId === $destId;
            $hasRouteHint = ! empty($this->attributes['transfer_route_id']) || ! empty($this->attributes['route_code']);

            if ($isTransferActive && ($looksStale || ($hasRouteHint && $nextHopId === null))) {
                try {
                    $progressSvc = app(\Modules\Shipment\Services\TransferRouteProgressService::class);
                    $progress    = $progressSvc->resolveForShipment($this);
                    if (! empty($progress['has_route']) && ! empty($progress['next_hop_branch_id'])) {
                        $pathBranches = array_map('intval', $progress['path_branch_ids'] ?? []);
                        $skips        = $progressSvc->nextHopSkipsPath(
                            $nextHopId !== null ? (int) $nextHopId : null,
                            $pathBranches,
                            isset($this->attributes['current_branch_id'])
                                ? (int) $this->attributes['current_branch_id']
                                : null,
                            $destId ?: null,
                        );
                        if ($skips || $nextHopId === null
                            || (int) $nextHopId !== (int) $progress['next_hop_branch_id']) {
                            $nextHopId = $progress['next_hop_branch_id'];
                            $routeId   = $progress['transfer_route_id'] ?? $routeId;
                            $legIndex  = $progress['transfer_leg_index'] ?? $legIndex;
                            $pathText  = $progress['path_text'] ?? $pathText;
                            if (! empty($progress['route_code'])) {
                                $this->attributes['route_code'] = $progress['route_code'];
                            }
                            if (! empty($progress['route_name'])) {
                                $this->attributes['route_name'] = $progress['route_name'];
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    // Keep persisted hop_meta on resolver failure.
                }
            }
        }

        if ($nextHopId === null && $this->status === CourierStatus::IN_TRANSIT) {
            try {
                $item = \Modules\Dispatch\Models\DispatchManifestItem::query()
                    ->where('shipment_id', $this->id)
                    ->whereIn('status', ['sent', 'dispatched', 'in_transit'])
                    ->with('manifest')
                    ->latest('id')
                    ->first();
                if ($item?->manifest) {
                    $nextHopId = $item->manifest->to_branch_id;
                    $routeId   = $routeId ?? $item->manifest->route_id;
                }
            } catch (\Throwable $e) {
                // Schema may lack manifests on some environments.
            }
        }

        $nextHopName = null;
        if ($nextHopId) {
            $nextHopName = $this->relationLoaded('nextHopBranch')
                ? $this->nextHopBranch?->name
                : self::getCachedBranchName((int) $nextHopId);
        }

        $originName = $this->relationLoaded('originBranch')
            ? $this->originBranch?->name
            : self::getCachedBranchName((int) ($this->attributes['origin_branch_id'] ?? 0));

        $destName = $this->relationLoaded('destinationBranch')
            ? $this->destinationBranch?->name
            : self::getCachedBranchName((int) ($this->attributes['destination_branch_id'] ?? 0));

        $currName = $this->relationLoaded('currentBranch')
            ? $this->currentBranch?->name
            : self::getCachedBranchName((int) ($this->attributes['current_branch_id'] ?? 0));

        $inTransitLabel = null;
        if ($this->status === CourierStatus::IN_TRANSIT && $nextHopName) {
            $inTransitLabel = "In transit to {$nextHopName}";
        } elseif ($this->status === CourierStatus::IN_TRANSIT && $destName) {
            $inTransitLabel = "In transit toward {$destName}";
        }

        return [
            'origin_name'        => $originName,
            'destination_name'   => $destName,
            'current_name'       => $currName,
            'next_hop_branch_id' => $nextHopId !== null ? (int) $nextHopId : null,
            'next_hop_name'      => $nextHopName,
            'transfer_route_id'  => $routeId !== null ? (int) $routeId : null,
            'transfer_leg_index' => $legIndex !== null ? (int) $legIndex : null,
            'path_text'          => $pathText,
            'route_code'         => $this->attributes['route_code'] ?? null,
            'route_name'         => $this->attributes['route_name'] ?? null,
            'service_type'       => $this->service_type ?? null,
            'in_transit_label'   => $inTransitLabel,
        ];
    }

    /**
     * Route hop progress for shipment detail (assigned transfer route).
     */
    public function getRouteProgressAttribute(): ?array
    {
        if (! $this->is_transfer) {
            return null;
        }

        try {
            return app(\Modules\Shipment\Services\TransferRouteProgressService::class)
                ->progressPayload($this);
        } catch (\Throwable $e) {
            return null;
        }
    }
    protected $casts = [

        /*
        |--------------------------------------------------------------------------
        | Boolean
        |--------------------------------------------------------------------------
        */

        'fragile'                   =>
        'boolean',

        'self_drop'                 =>
        'boolean',

        /*
        |--------------------------------------------------------------------------
        | Dates
        |--------------------------------------------------------------------------
        */

        'delivered_at'              =>
        'datetime',

        'cancelled_at'              =>
        'datetime',

        'failed_attempts'           =>
        'integer',

        'max_delivery_attempts'     =>
        'integer',

        /*
        |--------------------------------------------------------------------------
        | JSON
        |--------------------------------------------------------------------------
        */

        'delivery_charge_breakdown' =>
        'array',

        'packet_products'           =>
        'array',

        /*
        |--------------------------------------------------------------------------
        | Coordinates
        |--------------------------------------------------------------------------
        */

        'pickup_lat'                =>
        'decimal:7',

        'pickup_lng'                =>
        'decimal:7',

        'delivery_lat'              =>
        'decimal:7',

        'delivery_lng'              =>
        'decimal:7',

        /*
        |--------------------------------------------------------------------------
        | Decimal values
        |--------------------------------------------------------------------------
        */

        'route_distance_km'         =>
        'decimal:2',

        'route_fee'                 =>
        'decimal:2',
    ];

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(
            Merchant::class,
            'merchant_id'
        );
    }

    public function pickupLocation(): BelongsTo
    {
        return $this->belongsTo(
            MerchantPickupLocation::class,
            'pickup_location_id'
        );
    }

    public function items(): HasMany
    {
        return $this->hasMany(
            ShipmentItem::class
        );
    }

    public function trackingEvents(): HasMany
    {
        return $this->hasMany(
            TrackingEvent::class
        )->latest();
    }

    public function branchShares(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(
            \Modules\Billing\Models\ShipmentBranchShare::class,
            'shipment_id'
        );
    }

    public function originBranch(): BelongsTo
    {
        return $this->belongsTo(
            Branch::class,
            'origin_branch_id'
        );
    }

    public function originSubBranch(): BelongsTo
    {
        return $this->belongsTo(
            Branch::class,
            'origin_sub_branch_id'
        );
    }

    public function destinationBranch(): BelongsTo
    {
        return $this->belongsTo(
            Branch::class,
            'destination_branch_id'
        );
    }

    public function destinationSubBranch(): BelongsTo
    {
        return $this->belongsTo(
            Branch::class,
            'destination_sub_branch_id'
        );
    }

    public function currentBranch(): BelongsTo
    {
        return $this->belongsTo(
            Branch::class,
            'current_branch_id'
        );
    }

    public function currentSubBranch(): BelongsTo
    {
        return $this->belongsTo(
            Branch::class,
            'current_sub_branch_id'
        );
    }

    public function routeSteps(): HasMany
    {
        return $this->hasMany(
            ShipmentRouteStep::class
        )->orderBy('sequence');
    }

    // public function pickupRequests(): BelongsToMany
    // {
    //     return $this->belongsToMany(
    //         PickupRequest::class,
    //         'pickup_request_shipments'
    //     )
    //         ->withPivot([
    //             'added_at',
    //             'added_by',
    //             'removed_at',
    //             'removed_by',
    //             'collection_status',
    //             'collected_at',
    //             'collected_by',
    //             'remarks',
    //         ])
    //         ->withTimestamps();
    // }

    public function pickupRequests(): BelongsToMany
    {
        return $this->belongsToMany(
            PickupRequest::class,
            'pickup_request_shipments'
        )->withPivot([
            'added_at',
            'added_by',
            'removed_at',
            'removed_by',
            'status',
            'remarks',
        ])->withTimestamps();
    }

    public function deliveryAssignment(): HasOne
    {
        return $this->hasOne(
            DeliveryAssignment::class,
            'shipment_id'
        );
    }

    public function deliveryAssignments(): HasMany
    {
        return $this->hasMany(
            DeliveryAssignment::class,
            'shipment_id'
        );
    }

    // In Shipment.php, with the other branch relations:

    public function nextHopBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'next_hop_branch_id');
    }
}
