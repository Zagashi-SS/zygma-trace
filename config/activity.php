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
     * Postgres, o MySQL, que sirve también a MariaDB con el driver `mysql` o
     * con el `mariadb`.
     */
    'connection' => env('ACTIVITY_DB_CONNECTION'),

    /*
     * En qué cola de la conexión por defecto se escriben los hechos. Sin
     * valor, en la cola por defecto de esa conexión. La cadena de hechos
     * aguanta un solo worker: el límite es de esta cola, y con una propia
     * los demás trabajos del sistema pueden tener los workers que quieran.
     */
    'queue' => env('ACTIVITY_QUEUE'),

    /*
     * Con qué canal se anota lo que entra por cada ruta. Se revisan en orden
     * con `Request::is()`, sin la barra inicial, y gana la primera que
     * coincide; sin ninguna, el canal es `web`. La raíz se escribe `/`.
     * `api/*` no cubre `/api` a secas: va aparte. Una acción de Livewire entra por la ruta de
     * actualización de Livewire, no por la de su página: `livewire/update`
     * en Livewire 3 y `livewire-<sufijo>/update` en Livewire 4. Lo llevan la
     * auditoría, en su tag `canal:`, y cada hecho, en la clave `canal` de su
     * contexto. `mcp/*` es `mcp` aunque el mapa no la traiga: para darle otro
     * canal, nómbrala. Fuera de una petición el mapa no cuenta: un worker de
     * la cola o de Horizon es `worker`, y un comando, `cli:<comando>`, o
     * `cli` si lo que viene en su lugar no parece un comando.
     */
    'channels' => [
        'mcp/*' => 'mcp',
    ],

    /*
     * Qué se anota en `tags` de quien corre un comando: `usuario-so`, el
     * usuario del sistema; `terminal`, si había una; y `agente`, si lo corrió
     * Claude Code. Lo que no esté en la lista no se anota. En la web no aplica.
     */
    'operator' => ['usuario-so', 'terminal', 'agente'],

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
