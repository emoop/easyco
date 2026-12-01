<?php

namespace EasyCo\Shipping\Carrier;

/** The three ways a gateway call can end (courier-integration-design.md §15.4): the service, not the adapter, decides the shipment's state from it. */
enum OutcomeStatus: string
{
    /** The courier did what was asked. */
    case OK = 'ok';
    /** Nothing happened at the courier (a local refusal or a clear 4xx): safe to press again. */
    case FAILED = 'failed';
    /** The courier may have acted and we do not know: never repeat blindly. */
    case UNKNOWN = 'unknown';
}
