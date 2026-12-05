<?php

declare(strict_types=1);

namespace Modules\Dispatch\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Branch\Models\Branch;

final class TransportVehicle extends Model
{
    use SoftDeletes;

    protected $table = 'transport_vehicles';

    protected $fillable = [
        'code',
        'plate_number',
        'name',
        'vehicle_type',
        'max_parcels',
        'max_weight_kg',
        'assigned_driver_id',
        'home_branch_id',
        'status',
        'fuel_type',
        'notes',
    ];

    protected $casts = [
        'max_parcels' => 'integer',
        'max_weight_kg' => 'float',
    ];

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_driver_id');
    }

    public function homeBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'home_branch_id');
    }
}
