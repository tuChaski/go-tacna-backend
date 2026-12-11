<?php

return [
    'search_radii_m' => [250, 500, 900],
    'max_total_walk_m' => 1200,
    'min_bus_distance_m' => 250,
    'max_results' => 5,
    'recent_position_seconds' => 60,
    'walking_url' => env('WALKING_ROUTER_URL', 'https://valhalla1.openstreetmap.de'),
];
