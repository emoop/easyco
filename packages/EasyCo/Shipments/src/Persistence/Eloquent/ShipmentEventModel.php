<?php

namespace EasyCo\Shipments\Persistence\Eloquent;

use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent write model for `shipment_events` (2026_11_30_000003_create_shipment_events_table.php). APPEND-ONLY: no updated_at, and the
 * repository never updates or deletes a row.
 */
class ShipmentEventModel extends Model
{
    public $timestamps = false;

    /** Microseconds: two rows of one shipment can land inside one second. */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $table = 'shipment_events';

    protected $guarded = [];

    protected $casts = [
        'occurred_at' => 'immutable_datetime',
        'received_at' => 'immutable_datetime',
    ];
}
