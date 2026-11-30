<?php

namespace EasyCo\Shipments\Persistence\Eloquent;

use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent write model for `shipments` (2026_11_30_000001_create_shipments_table.php). The key is a ULID the repository generates.
 * `live_key` is a STORED GENERATED column: never written, never fillable.
 */
class ShipmentModel extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $table = 'shipments';

    protected $guarded = ['live_key'];

    protected $casts = [
        'options' => 'array',
        'request_snapshot' => 'array',
        'response_snapshot' => 'array',
        'error_at' => 'immutable_datetime',
        'cancelled_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
