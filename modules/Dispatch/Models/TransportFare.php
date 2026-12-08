<?php

declare(strict_types=1);

namespace Modules\Dispatch\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Branch\Models\Branch;

final class TransportFare extends Model
{
    protected $table = 'transport_fares';

    protected $fillable = [
        'name',
        'from_branch_id',
        'to_branch_id',
        'route_id',
        'vehicle_type',
        'pricing_mode',
        'base_fare',
        'per_kg_rate',
        'per_parcel_rate',
        'fuel_surcharge',
        'estimated_hours',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'base_fare' => 'float',
        'per_kg_rate' => 'float',
        'per_parcel_rate' => 'float',
        'fuel_surcharge' => 'float',
        'estimated_hours' => 'float',
        'is_active' => 'boolean',
    ];

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    public function estimateCost(float $weightKg = 0, int $parcelCount = 0): float
    {
        $total = (float) $this->base_fare + (float) $this->fuel_surcharge;
        if (in_array($this->pricing_mode, ['per_kg', 'hybrid'], true)) {
            $total += $weightKg * (float) $this->per_kg_rate;
        }
        if (in_array($this->pricing_mode, ['per_parcel', 'hybrid'], true)) {
            $total += $parcelCount * (float) $this->per_parcel_rate;
        }

        return round($total, 2);
    }
}
