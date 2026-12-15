<?php

return [
    'radius_km' => (float) env('DISPATCH_RADIUS_KM', 8),
    'offer_timeout_seconds' => (int) env('DISPATCH_OFFER_TIMEOUT_SECONDS', 25),
    'max_attempts' => (int) env('DISPATCH_MAX_ATTEMPTS', 5),
];
