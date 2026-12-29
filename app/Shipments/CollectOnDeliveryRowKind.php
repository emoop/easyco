<?php

namespace App\Shipments;

/** What a row of CollectOnDeliveryRows stands for. A closed list. */
enum CollectOnDeliveryRowKind: string
{
    case GOODS = 'goods';
    case DELIVERY = 'delivery';
}
