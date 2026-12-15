<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Closure;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\CreatedTables;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Las migraciones del paquete sobre un sistema que no es una base vacía: uno
 * que ya tenía su auditoría, o que la guarda en una tabla con otro nombre.
 */
class MigracionesTest extends DatabaseTestCase
{
    public function test_revertir_la_migracion_deja_como_estaba_una_tabla_que_ya_existia(): void
    {
        $this->vaciarLaBase();

        $this->conUnaHomonimaDelPaqueteAlLado(fn () => $this->comoDueno(function (Connection $dueno): void {
            // Un sistema que ya tenía su auditoría, con historia.
            $dueno->unprepared('CREATE TABLE audits (id bigint NOT NULL PRIMARY KEY, event varchar(255) NOT NULL)');
            $dueno->table('audits')->insert(['id' => 1, 'event' => 'de antes']);

            $this->assertSame(0, $this->artisan('migrate')->run());
            $this->assertSame(0, $this->artisan('migrate:rollback')->run());

            $this->assertTrue($dueno->getSchemaBuilder()->hasTable('audits'), 'Revertir borró una tabla que la migración no creó.');
            $this->assertNull(
                $this->rechazo($dueno, "UPDATE audits SET event = 'editable, como antes'"),
                'Revertir dejó protegida una tabla que no era del paquete.',
            );
            $this->assertSame('editable, como antes', $dueno->table('audits')->value('event'));
            $this->assertFalse($dueno->getSchemaBuilder()->hasTable('activity_log'), 'La que sí creó la migración se va con ella.');
        }));
    }

    public function test_la_auditoria_se_crea_y_se_protege_en_la_tabla_que_declara_owen_it(): void
    {
        $this->vaciarLaBase();
        config(['audit.drivers.database.table' => 'audit_trail']);
        $this->assertSame(0, $this->comoDueno(fn () => $this->artisan('migrate')->run()));
        $this->darPermisosALaApp('audit_trail');

        $registro = $this->registro();

        $this->assertSame('audit_trail', $registro->getTable());
        $this->assertSame(['checked' => 1, 'broken' => null, 'head' => $registro->hash], Audit::verifyChain());
        $this->comoDueno(fn (Connection $dueno) => $this->assertStringContainsString(
            'La auditoría no se modifica',
            (string) $this->rechazo($dueno, "UPDATE audit_trail SET event = 'alterado'"),
        ));
    }

    /**
     * En el mismo servidor, y a la vista de quien migra, otra base (en
     * Postgres, otro esquema) donde el paquete sí creó su `audits`: esa lleva
     * la marca, y no dice nada de la tabla de esta base.
     */
    private function conUnaHomonimaDelPaqueteAlLado(Closure $hace): void
    {
        $marca = CreatedTables::MARK;
        [$admin, $crear, $borrar] = self::enMySql()
            ? [$this->raiz(), [
                'CREATE DATABASE traza_vecina',
                "CREATE TABLE traza_vecina.audits (id bigint NOT NULL PRIMARY KEY) COMMENT = '{$marca}'",
                "GRANT SELECT ON traza_vecina.* TO 'traza_migra'@'%'",
            ], 'DROP DATABASE IF EXISTS traza_vecina']
            : [DB::connection('prueba'), [
                'CREATE SCHEMA vecino',
                'CREATE TABLE vecino.audits (id bigint NOT NULL PRIMARY KEY)',
                "COMMENT ON TABLE vecino.audits IS '{$marca}'",
            ], 'DROP SCHEMA IF EXISTS vecino CASCADE'];

        $admin->unprepared($borrar);
        array_map($admin->unprepared(...), $crear);

        try {
            $hace();
        } finally {
            (self::enMySql() ? $this->raiz() : DB::connection('prueba'))->unprepared($borrar);
        }
    }
}
