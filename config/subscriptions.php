<?php

return [
    // Emergency pause for NEW grants. Existing entitlement checks and payment replays remain available.
    'grants_enabled' => env('SUBSCRIPTION_GRANTS_ENABLED', true),
];
