<?php

return [

    /*
    | Conector de broadcasting. `reverb` habla WSS con el servidor Reverb
    | (php artisan reverb:start) que se ejecuta junto al orquestador.
    */
    'default' => env('BROADCAST_CONNECTION', 'reverb'),

    'connections' => [

        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID'),
            'options' => [
                'host' => env('REVERB_HOST', '127.0.0.1'),
                'port' => env('REVERB_PORT', 8080),
                'scheme' => env('REVERB_SCHEME', 'http'),
                'useTLS' => env('REVERB_SCHEME', 'http') === 'https',
            ],
            // La publicacion es directa desde el proceso emisor (sin salto de
            // worker): el HTTP a Reverb debe acotarse para no bloquear el
            // bucle del bridge ni el turno del modelo (realtime-chat-streaming
            // D1): timeout corto en la llamada.
            'client_options' => [
                'timeout' => 2,
                'connect_timeout' => 2,
            ],
        ],

        'null' => [
            'driver' => 'null',
        ],

    ],

];
