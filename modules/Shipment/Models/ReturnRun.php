<?php

declare(strict_types=1);

namespace Modules\Shipment\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Branch\Models\Branch;

final class ReturnRun extends Model
{
    public const STATUS_OPEN = 'open';
    public const STATUS_ASSIGNED = 'assigned';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CLOSED = 'closed';
    public const STATUS_CANCELLED = 'cancelled';

    public const ACTIVE_STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_ASSIGNED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_COMPLETED,
    ];

    protected $table = 'return_runs';

    protected $fillable = [
        'run_number',
        'branch_id',
        'rider_user_id',
        'vehicle_type',
        'vehicle_number',
        'status',
        'expected_count',
        'returned_count',
        'failed_count',
        'notes',
        'assigned_at',
        'started_at',
        'completed_at',
        'closed_at',
        'created_by',
    ];

    protected $casts = [
        'expected_count' => 'integer',
        'returned_count' => 'integer',
        'failed_count' => 'integer',
        'assigned_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rider_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReturnRunItem::class, 'return_run_id')->orderBy('sequence');
    }

    public function shipmentReturns(): HasMany
    {
        return $this->hasMany(ShipmentReturn::class, 'return_run_id');
    }
}
