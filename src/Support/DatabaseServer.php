<?php

declare(strict_types=1);

namespace Zygma\Trace\Support;

use Zygma\Trace\Engines\MySqlEngine;
use Zygma\Trace\Engines\PostgresEngine;
use Illuminate\Support\Facades\DB;
use Throwable;

/** El servidor de la conexión de la actividad y si el paquete corre en él. */
final readonly class DatabaseServer
{
    private function __construct(public string $name, public string $verdict) {}

    /** El driver de esa conexión, leído de la config: no abre la conexión. */
    public static function driver(): string
    {
        // `?:` y no `??`: una variable sin valor en el `.env` llega como cadena vacía.
        $conexion = config('activity.connection') ?: config('database.default');

        return (string) config("database.connections.{$conexion}.driver");
    }

    /** Null si no se pudo entrar. Con un driver que el paquete no soporta no lo intenta. */
    public static function current(): ?self
    {
        $driver = self::driver();

        if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
            return new self($driver ?: 'sin driver', 'no soportado');
        }

        try {
            $conexion = DB::connection(config('activity.connection') ?: null);
            $version = $driver === 'pgsql'
                ? (string) $conexion->selectOne('show server_version')->server_version
                : (string) $conexion->selectOne('select version() as version')->version;
        } catch (Throwable) {
            return null;
        }

        [$nombre, $acepta] = match (true) {
            $driver === 'pgsql' => ['Postgres', PostgresEngine::accepts($version)],
            str_contains(strtolower($version), 'mariadb') => ['MariaDB', MySqlEngine::accepts($version)],
            default => ['MySQL', MySqlEngine::accepts($version)],
        };

        return new self("{$nombre} {$version}", $acepta ? 'aceptado' : 'no aceptado');
    }
}
