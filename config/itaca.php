<?php

return [
    'batch_dni' => env('ITACA_BATCH_DNI'),
    'batch_password' => env('ITACA_BATCH_PASSWORD'),
    'secret_store' => env('ITACA_SECRET_STORE'),
    'secret_ttl' => 300,
    'web_connection' => env('ITACA_QUEUE_CONNECTION', 'itaca'),
    'web_queue' => 'itaca',
    'web_timeout' => 1800,
    'cycle_wait_seconds' => 300,
    'lock_store' => env('ITACA_LOCK_STORE', env('CACHE_DRIVER', 'file')),
    'url' => 'https://itaca3.edu.gva.es/itaca3-sao-gestion/',
    'vnc_url' => env('ITACA_VNC_URL', 'http://localhost:7900/vnc.html'),
    'automatic_login_wait_seconds' => (int) env('ITACA_AUTOMATIC_LOGIN_WAIT_SECONDS', 45),
    'login_wait_ms' => (int) env('ITACA_LOGIN_WAIT_MS', 300000),
];
