<?php

$package = require base_path('vendor/inertiajs/inertia-laravel/config/inertia.php');

return [
    'pages' => ['paths' => [resource_path('js/Pages')]] + $package['pages'],

    // The recorder would write pages to disk together with tokens and setup links
    'devtools' => ['enabled' => false] + $package['devtools'],
];
