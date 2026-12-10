<?php
namespace Modules\Shipment\Models;
use Illuminate\Database\Eloquent\Model;
class ShipmentReturnEvent extends Model {
    protected $guarded = [];
    protected $casts = ['payload'=>'array'];
}
