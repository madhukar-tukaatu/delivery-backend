<?php

declare(strict_types=1);

namespace Modules\Shipment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Merchant\Models\Merchant;

final class ReturnRunItem extends Model
{
    protected $table = 'return_run_items';

    protected $fillable = [
        'return_run_id',
        'shipment_id',
        'merchant_id',
        'sequence',
        'status',
        'receiver_name',
        'reason',
        'returned_at',
        'failed_at',
    ];

    protected $casts = [
        'sequence' => 'integer',
        'returned_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(ReturnRun::class, 'return_run_id');
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class, 'merchant_id');
    }
}
