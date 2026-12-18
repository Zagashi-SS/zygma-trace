<?php

declare(strict_types=1);

use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Models\Audit;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;

/**
 * Copia la historia de `audits_historicos` a la `audits` del paquete,
 * encadenada y con cada columna de owen-it tal cual, en una sola transacción
 * que se comprueba antes de confirmar. Va con fecha posterior a
 * `2026_12_14_000002`. Sin `audits_historicos` no hace nada, ni en un motor
 * donde el paquete no corre, como el SQLite de una suite de pruebas.
 *
 * Es de la receta «Si `audits` ya tiene filas» de INSTALL.md: el sistema la
 * copia a sus migraciones. Corre con la app en mantenimiento: mientras dura,
 * la copia tiene el candado de la cadena.
 */
return new class extends Migration
{
    /** Las columnas de owen-it, que se copian y se comparan. */
    private const array COLUMNAS = [
        'id', 'user_type', 'user_id', 'event', 'auditable_type', 'auditable_id', 'old_values', 'new_values',
        'url', 'ip_address', 'user_agent', 'tags', 'created_at', 'updated_at',
    ];

    public function up(): void
    {
        $conexion = $this->conexion();

        if ($conexion === null) {
            return;
        }

        // Con la config en caché de antes del paso 5, la llave no llega aunque ya esté en el `.env`.
        if ((string) config('activity.chain.key') === '') {
            throw new RuntimeException(
                'Falta AUDIT_CHAIN_KEY: la copia no empezó y la historia sigue en audits_historicos. '
                .'Si ya está en tu .env, la config está en caché: corre php artisan config:clear y vuelve a migrar.',
            );
        }

        $conexion->transaction(function () use ($conexion): void {
            if ($conexion->table('audits')->exists()) {
                throw new RuntimeException('La audits nueva ya tiene filas: la historia tiene que ir antes que ellas.');
            }

            foreach ($conexion->table('audits_historicos')->orderBy('id')->get(self::COLUMNAS) as $fila) {
                (new Audit)->setRawAttributes((array) $fila)->save();
            }

            $postgres = $conexion->getDriverName() === 'pgsql';

            // Un `id` escrito a mano no mueve la secuencia de Postgres.
            if ($postgres) {
                $conexion->statement("SELECT setval(pg_get_serial_sequence('audits', 'id'), (SELECT max(id) FROM audits))");
            }

            // Con NULL, y como bytes o como texto: ni la colación ni el tipo de la columna esconden una diferencia.
            $distinta = $postgres
                ? fn (string $columna): string => "h.{$columna}::text IS DISTINCT FROM a.{$columna}::text"
                : fn (string $columna): string => "NOT (CAST(h.{$columna} AS BINARY) <=> CAST(a.{$columna} AS BINARY))";
            $distintas = $conexion->scalar(
                'SELECT count(*) FROM audits_historicos h LEFT JOIN audits a ON a.id = h.id WHERE a.id IS NULL OR '
                .implode(' OR ', array_map($distinta, self::COLUMNAS)),
            );

            if ((int) $distintas !== 0 || $conexion->table('audits')->count() !== $conexion->table('audits_historicos')->count()) {
                throw new RuntimeException('La copia no es igual a la historia: se revierte entera.');
            }

            if (Audit::verifyChain()['broken'] !== null) {
                throw new RuntimeException('La copia no quedó encadenada: se revierte entera.');
            }
        });
    }

    /**
     * Borra de la `audits` nueva lo que copió, y la deja vacía y protegida.
     * Se niega si tiene registros posteriores a la historia: no están en
     * `audits_historicos` y se perderían. Para borrar quita la protección y
     * la repone al terminar, así que corre con la cuenta que migra.
     */
    public function down(): void
    {
        $conexion = $this->conexion();

        if ($conexion === null || ! $conexion->getSchemaBuilder()->hasTable('audits')) {
            return;
        }

        $historicos = $conexion->table('audits_historicos')->select('id');

        if ($conexion->table('audits')->whereNotIn('id', $historicos)->exists()) {
            throw new RuntimeException('La audits nueva tiene registros posteriores a la historia: no se revierte, porque se perderían.');
        }

        $motor = app(Engine::class);
        $motor->unprotect($conexion, 'audits');

        try {
            $conexion->table('audits')->whereIn('id', $historicos)->delete();
        } finally {
            $motor->protect($conexion, 'audits', Audit::PROTECTION_MESSAGE);
        }
    }

    /**
     * La del modelo, que es por la que escribe cada `save()`: la de la
     * migración puede ser otra. Null sin `audits_historicos` o si el paquete
     * no corre en su motor.
     */
    private function conexion(): ?Connection
    {
        $conexion = (new Audit)->getConnection();

        if (! in_array($conexion->getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)
            || ! $conexion->getSchemaBuilder()->hasTable('audits_historicos')) {
            return null;
        }

        return $conexion;
    }
};
