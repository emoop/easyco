<?php

/*
 * The module's own words, namespace `skeleton` (the module's code): __('skeleton::messages.panel.weight'). bg and en always move together:
 * the module's test fails when a key is in one and not in the other.
 */
return [

    'panel' => [
        'weight' => 'Weight',
        'weight_tip' => 'The weight of the whole parcel. The courier prices it; the order\'s own weight is shown in the field when there is one.',
        'weight_unit' => 'g',
        'pack' => 'Packaging',
        'pack_box' => 'Box',
        'pack_envelope' => 'Envelope',
        'no_weight' => 'The order has no weight. Enter it here.',
    ],
];
