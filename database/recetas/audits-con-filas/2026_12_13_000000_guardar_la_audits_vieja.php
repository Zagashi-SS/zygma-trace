<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Guarda la `audits` que el sistema ya tenía, con su historia, como
 * `audits_historicos`, antes de que el paquete cree la suya. Va con fecha
 * anterior a `2026_12_14_000001`. Solo renombra una `audits` sin la columna
 * `hash`: en una base donde ya corrió, o en una nueva, no hace nada. Tampoco
 * en un motor donde el paquete no corre, como el SQLite de una suite de
 * pruebas: ahí no crea su `audits`.
 *
 * Es de la receta «Si `audits` ya tiene filas» de INSTALL.md: el sistema la
 * copia a sus migraciones.
 */
return new class extends Migration
{
    /** Los índices que owen-it crea en `audits`. Si tu tabla tiene otros con nombre, súmalos. */
    private const array INDICES = ['auditable_type_auditable_id_index', 'user_id_user_type_index'];

    public function up(): void
    {
        $esquema = $this->esquema();

        if ($esquema === null || ! $esquema->hasTable('audits') || $esquema->hasColumn('audits', 'hash')) {
            return;
        }

        $esquema->rename('audits', 'audits_historicos');

        // En Postgres un índice no cambia de nombre con su tabla, y el paquete crea los suyos con los mismos.
        if ($esquema->getConnection()->getDriverName() === 'pgsql') {
            foreach (self::INDICES as $indice) {
                $esquema->getConnection()->statement("ALTER INDEX IF EXISTS audits_{$indice} RENAME TO audits_historicos_{$indice}");
            }
        }
    }

    /**
     * Devuelve `audits_historicos` a `audits` cuando la `audits` del paquete
     * ya se fue: la borra la migración que la creó, al revertirse antes que
     * esta.
     */
    public function down(): void
    {
        $esquema = $this->esquema();

        if ($esquema === null || ! $esquema->hasTable('audits_historicos') || $esquema->hasTable('audits')) {
            return;
        }

        $esquema->rename('audits_historicos', 'audits');

        if ($esquema->getConnection()->getDriverName() === 'pgsql') {
            foreach (self::INDICES as $indice) {
                $esquema->getConnection()->statement("ALTER INDEX IF EXISTS audits_historicos_{$indice} RENAME TO audits_{$indice}");
            }
        }
    }

    /** El esquema de la conexión de owen-it, o null si el paquete no corre en su motor. */
    private function esquema(): ?Builder
    {
        $esquema = Schema::connection(config('audit.drivers.database.connection'));

        return in_array($esquema->getConnection()->getDriverName(), ['pgsql', 'mysql', 'mariadb'], true) ? $esquema : null;
    }
};
