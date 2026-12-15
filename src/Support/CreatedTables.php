<?php

declare(strict_types=1);

namespace Zygma\Trace\Support;

use Illuminate\Database\Schema\Builder;

/**
 * Qué tablas creó el paquete y cuáles ya estaban.
 *
 * Sus migraciones de creación no tocan una tabla que ya existe, así que al
 * revertirlas tampoco pueden borrarla: sería llevarse la auditoría de un
 * sistema que la tenía de antes. La que sí crean lleva esta marca en su
 * comentario, y solo esa se borra.
 */
final class CreatedTables
{
    public const string MARK = 'Creada por la migración del paquete de trazabilidad.';

    public static function has(Builder $esquema, string $tabla): bool
    {
        // Solo en la base o el esquema de esta conexión: sin acotarlo, la lista
        // trae las tablas de todas las bases que ve la cuenta, y una homónima
        // con la marca en otra base pasaría por esta.
        return collect($esquema->getTables($esquema->getCurrentSchemaName()))->contains(
            fn (array $encontrada): bool => $encontrada['name'] === $tabla && $encontrada['comment'] === self::MARK,
        );
    }
}
