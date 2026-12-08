<?php
namespace Modules\Shipment\Models;
use Illuminate\Database\Eloquent\Model;
class ShipmentReturn extends Model {
    protected $guarded = [];
    protected $casts = ['route_index'=>'integer', 'event_version'=>'integer', 'items'=>'array', 'evidence'=>'array', 'route_branch_ids'=>'array', 'collected_at'=>'datetime', 'customer_confirmed_at'=>'datetime', 'returned_at'=>'datetime'];
    public function shipment() { return $this->belongsTo(Shipment::class); }
    public function events() { return $this->hasMany(ShipmentReturnEvent::class); }
}
