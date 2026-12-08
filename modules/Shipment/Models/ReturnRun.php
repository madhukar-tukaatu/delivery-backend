<?php
namespace Modules\Shipment\Models;
use Illuminate\Database\Eloquent\Model;
class ReturnRun extends Model {
    protected $guarded = [];
    public function items() { return $this->hasMany(ShipmentReturn::class); }
}
