<?php

namespace EasyCo\Shipments\Persistence\Eloquent;

use Illuminate\Database\Eloquent\Model;

/** Eloquent write model for `shipment_parcels` (2026_11_30_000002_create_shipment_parcels_table.php). */
class ShipmentParcelModel extends Model
{
    public $timestamps = false;

    protected $table = 'shipment_parcels';

    protected $guarded = [];

    protected $casts = [
        'last_event_at' => 'immutable_datetime',
    ];
}
