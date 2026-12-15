<?php

declare(strict_types=1);

return [

    /*
     * Si se registra la actividad del usuario.
     *
     * Apagado por defecto: registrar accesos y navegación con IP y ubicación
     * exige que el aviso de privacidad del sistema lo cubra. Se enciende
     * cuando ese aviso declara lo que registra cada función encendida.
     */
    'enabled' => (bool) env('ACTIVITY_LOG_ENABLED', false),

    /*
     * La conexión donde viven las tablas de la actividad. Sin valor, la
     * principal. De su driver sale la pieza de motor que usa el paquete:
     * Postgres o MySQL.
     */
    'connection' => env('ACTIVITY_DB_CONNECTION'),

    'actor' => [
        /*
         * De qué atributo del usuario sale el nombre que se copia junto a su
         * id en cada hecho. Sin valor, no se copia ninguno.
         */
        'name_attribute' => 'name',

        /*
         * En cuál de los `auth.providers` del sistema están sus usuarios. Ahí
         * se busca a quien hizo un evento trazable, entre la petición por el
         * guard que entre. Si ese proveedor no existe, el evento falla.
         */
        'provider' => 'users',
    ],

    'context' => [
        /*
         * De qué cabeceras sale la ubicación de una petición, y con qué
         * nombre se guarda cada una. Solo se leen si la petición llegó por
         * un proxy de confianza. Por defecto, las de Cloudflare.
         */
        'location_headers' => [
            'country' => 'CF-IPCountry',
            'region' => 'cf-region',
            'city' => 'cf-ipcity',
        ],
    ],

    'chain' => [
        /*
         * La llave con la que se firma cada eslabón de las cadenas. Vive en
         * el entorno, no en la base, y no cambia nunca: si cambia, lo ya
         * guardado deja de verificar.
         */
        'key' => env('AUDIT_CHAIN_KEY'),

        /*
         * A qué correo manda `chains:send-heads` la cabeza de cada cadena,
         * para que haya una copia fuera del servidor. Sin valor, el comando
         * avisa y no manda nada.
         */
        'heads_to' => env('AUDIT_HEADS_TO'),
    ],

];
