<?php

return [
    'url' => 'https://itaca3.edu.gva.es/itaca3-sao-gestion/',
    'vnc_url' => env('ITACA_VNC_URL', 'http://localhost:7900/vnc.html'),
    'login_wait_ms' => (int) env('ITACA_LOGIN_WAIT_MS', 300000),
];
