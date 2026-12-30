<?php

declare(strict_types=1);

namespace Zygma\Trace\Diagnostics;

use Zygma\Trace\Models\Activity;
use Zygma\Trace\Models\Audit;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;

/**
 * Compara una tabla encadenada de verdad con la que crean las migraciones del
 * paquete.
 *
 * Una tabla que ya existía se conserva como estaba, así que puede no tener lo
 * que el paquete espera. Los nombres de las columnas son los mismos en los dos
 * motores; el tipo lo dice cada motor, y solo para las columnas donde cambiarlo
 * cambia lo que entra al hash. Las columnas de más no estorban.
 */
final class TableShape
{
    private const array AUDITS = [
        'id', 'user_type', 'user_id', 'event', 'auditable_type', 'auditable_id', 'old_values', 'new_values',
        'url', 'ip_address', 'user_agent', 'tags', 'created_at', 'updated_at', 'previous_hash', 'hash',
    ];

    private const array ACTIVITY = [
        'id', 'user_id', 'user_name', 'event', 'subject_type', 'subject_id', 'context', 'ip',
        'user_agent', 'session_hash', 'occurred_at', 'trace_id', 'previous_hash', 'hash',
    ];

    /** Lo que tiene cualquier cadena, también las que suma el anfitrión. */
    private const array CHAIN = ['id', 'previous_hash', 'hash'];

    /** La falla de una tabla que no está, o null si está. */
    public static function absent(Connection $conexion, string $tabla): ?Finding
    {
        return $conexion->getSchemaBuilder()->hasTable($tabla) ? null : Finding::failure(
            "Falta la tabla «{$tabla}», o la cuenta de la app no la puede leer. La crea `php artisan migrate` con la cuenta que migra; "
            .'la app recibe después SELECT e INSERT sobre ella.',
        );
    }

    /**
     * La falla de una `activity_log` que creó otro paquete, o null si no lo es.
     * El de Spatie llama igual a la suya. Se reconoce por `occurred_at`, que la
     * del paquete siempre tuvo: a esa tabla no le faltan columnas, sobra aquí.
     */
    public static function foreign(Connection $conexion, string $tabla): ?Finding
    {
        $esquema = $conexion->getSchemaBuilder();

        return $tabla !== 'activity_log' || ! $esquema->hasTable($tabla) || $esquema->hasColumn($tabla, 'occurred_at') ? null : Finding::failure(
            "La tabla «{$tabla}» ya existe y es de otro paquete: no tiene la columna occurred_at. Este paquete no la toca. "
            .'Cámbiale el nombre a la del otro paquete, o manda la actividad a otra base con ACTIVITY_DB_CONNECTION, y vuelve a migrar.',
        );
    }

    /**
     * @param  class-string<Model>  $modelo
     * @param  array{audits: array<string, string>, activity: array<string, string>}  $tipos  el tipo que el motor da a cada columna que entra al hash, en la auditoría y en la actividad
     * @return list<Finding>
     */
    public static function mismatches(Connection $conexion, string $tabla, string $modelo, array $tipos): array
    {
        [$esperadas, $tipos] = match (true) {
            is_a($modelo, Audit::class, true) => [self::AUDITS, $tipos['audits']],
            is_a($modelo, Activity::class, true) => [self::ACTIVITY, $tipos['activity']],
            default => [self::CHAIN, []],
        };

        $reales = array_column($conexion->getSchemaBuilder()->getColumns($tabla), 'type_name', 'name');
        $hallazgos = [];

        foreach ($esperadas as $columna) {
            $real = $reales[$columna] ?? null;
            $esperado = $tipos[$columna] ?? $real;

            if ($real === null) {
                $hallazgos[] = Finding::failure(
                    "A «{$tabla}» le falta la columna {$columna}: la tabla ya existía y la migración del paquete no la tocó. "
                    .'Agrégala con una migración propia, como la crea la del paquete.',
                );
            } elseif ($real !== $esperado) {
                $hallazgos[] = Finding::failure(
                    "La columna {$columna} de «{$tabla}» es de tipo {$real} y el paquete la espera {$esperado}: "
                    .'con otro tipo, lo que se lee no es lo que se selló y la cadena deja de verificar. Cámbiala con una migración propia.',
                );
            }
        }

        return $hallazgos === [] ? [Finding::ok("«{$tabla}» tiene las columnas que el paquete espera.")] : $hallazgos;
    }
}
