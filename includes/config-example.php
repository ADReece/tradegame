<?php
/**
 * Copy this file to includes/config.php and fill it in. config.php is ignored by git.
 */
return [
    // 'production' hides error details; anything else shows them.
    'env' => 'development',

    // Public URL of the game with no trailing slash, used for payment redirects.
    'app_url' => 'http://localhost:8080',

    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'user' => 'tradegame',
        'pass' => '',
        'name' => 'tradeGame',
    ],

    // Stripe Checkout for gold purchases. Leave the keys empty to disable
    // real payments (the shop then explains that payments are not configured).
    'stripe' => [
        'secret_key' => '',
        'webhook_secret' => '',
        'currency' => 'gbp',
    ],
];
