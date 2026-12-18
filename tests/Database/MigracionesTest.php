<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Closure;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\CreatedTables;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Las migraciones del paquete sobre un sistema que no es una base vacía: uno
 * que ya tenía su auditoría, o que la guarda en una tabla con otro nombre.
 */
class MigracionesTest extends DatabaseTestCase
{
    /** Las dos migraciones de la receta «Si `audits` ya tiene filas» de INSTALL.md. */
    private const string RECETA = __DIR__.'/../../database/recetas/audits-con-filas';

    /** Las columnas de owen-it, que la receta copia tal cual. */
    private const array COLUMNAS = [
        'id', 'user_type', 'user_id', 'event', 'auditable_type', 'auditable_id', 'old_values', 'new_values',
        'url', 'ip_address', 'user_agent', 'tags', 'created_at', 'updated_at',
    ];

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
     * La receta de INSTALL.md para un sistema con historia en su `audits`,
     * con las dos migraciones que trae el paquete, como las copia el sistema:
     * la tabla vieja se guarda con otro nombre, el paquete crea la suya y la
     * historia se copia encadenada, con sus catorce columnas tal cual, también
     * las que van en NULL o vacías. Corre como un servidor de producción con
     * MariaDB en UTC y la app en otra zona: la app en America/Mexico_City y la
     * sesión en +00:00.
     */
    public function test_la_receta_copia_la_historia_encadenada_con_sus_catorce_columnas_tal_cual(): void
    {
        $this->conLaReceta();

        $vieja = $this->comoDueno(function (Connection $dueno): array {
            $this->auditsDeOwenItConHistoria($dueno);
            $vieja = $this->filas($dueno, 'audits');

            $this->assertSame(0, $this->artisan('migrate')->run());
            $this->assertSame($vieja, $this->filas($dueno, 'audits_historicos'), 'La tabla vieja cambió al guardarse con otro nombre.');

            return $vieja;
        });
        $this->darPermisosALaApp();

        $this->assertSame($vieja, $this->filas(DB::connection(), 'audits'));
        $this->assertSame(['checked' => 4, 'broken' => null], array_intersect_key(Audit::verifyChain(), ['checked' => 0, 'broken' => 0]));

        // Lo que se audite después sigue la numeración y la cadena.
        $this->assertSame(15, (int) $this->registro()->getKey());
        $this->assertSame(['checked' => 5, 'broken' => null], array_intersect_key(Audit::verifyChain(), ['checked' => 0, 'broken' => 0]));
    }

    /**
     * Revertir la receta entera deja la `audits` de antes con su nombre, sus
     * filas y sus índices, y se puede volver a migrar.
     */
    public function test_revertir_la_receta_deja_la_audits_de_antes_tal_cual(): void
    {
        $this->conLaReceta();

        $this->comoDueno(function (Connection $dueno): void {
            $this->auditsDeOwenItConHistoria($dueno);
            $vieja = $this->filas($dueno, 'audits');
            $indices = $this->indices($dueno, 'audits');

            $this->assertSame(0, $this->artisan('migrate')->run());
            $this->assertSame(0, $this->artisan('migrate:rollback')->run());

            $this->assertFalse($dueno->getSchemaBuilder()->hasTable('audits_historicos'));
            $this->assertFalse($dueno->getSchemaBuilder()->hasColumn('audits', 'hash'), 'Quedó la audits del paquete.');
            $this->assertSame($vieja, $this->filas($dueno, 'audits'));
            $this->assertSame($indices, $this->indices($dueno, 'audits'), 'Los índices de la tabla vieja no volvieron con su nombre.');

            $this->assertSame(0, $this->artisan('migrate')->run());
            $this->assertSame($vieja, $this->filas($dueno, 'audits'));
        });

        $this->assertSame(['checked' => 4, 'broken' => null], array_intersect_key(Audit::verifyChain(), ['checked' => 0, 'broken' => 0]));
    }

    /**
     * Revertir solo la copia deja la `audits` nueva vacía y protegida, y la
     * historia en `audits_historicos`: volver a migrar la copia de nuevo.
     */
    public function test_revertir_solo_la_copia_deja_la_audits_nueva_vacia_y_protegida(): void
    {
        $this->conLaReceta();

        $this->comoDueno(function (Connection $dueno): void {
            $this->auditsDeOwenItConHistoria($dueno);
            $this->assertSame(0, $this->artisan('migrate')->run());
            $this->assertSame(0, $this->artisan('migrate:rollback', ['--step' => 1])->run());

            $this->assertSame(0, $dueno->table('audits')->count());
            $this->assertSame(4, $dueno->table('audits_historicos')->count());
            $this->assertSame(
                self::enMySql() ? ['audits_no_delete', 'audits_no_update'] : ['audits_no_delete', 'audits_no_truncate', 'audits_no_update'],
                $this->disparadores($dueno, 'audits'),
            );

            $this->assertSame(0, $this->artisan('migrate')->run());
        });
        $this->darPermisosALaApp();

        $this->assertSame(['checked' => 4, 'broken' => null], array_intersect_key(Audit::verifyChain(), ['checked' => 0, 'broken' => 0]));
        $this->assertSame(15, (int) $this->registro()->getKey());
    }

    /** Con auditorías posteriores a la historia, la copia no se revierte: se perderían. */
    public function test_la_copia_no_se_revierte_con_auditorias_posteriores_a_la_historia(): void
    {
        $this->conLaReceta();
        $this->comoDueno(function (Connection $dueno): void {
            $this->auditsDeOwenItConHistoria($dueno);
            $this->assertSame(0, $this->artisan('migrate')->run());
        });
        $this->darPermisosALaApp();
        $this->registro();

        $error = $this->comoDueno(fn (): ?Throwable => $this->error(fn () => $this->artisan('migrate:rollback')->run()));

        $this->assertStringContainsString('posteriores a la historia', (string) $error?->getMessage());
        $this->assertSame(['checked' => 5, 'broken' => null], array_intersect_key(Audit::verifyChain(), ['checked' => 0, 'broken' => 0]));
        $this->comoDueno(function (Connection $dueno): void {
            $this->assertSame(4, $dueno->table('audits_historicos')->count());
            $this->assertStringContainsString('La auditoría no se modifica', (string) $this->rechazo($dueno, "UPDATE audits SET event = 'alterado'"));
        });
    }

    /**
     * Sin la llave, como con la config en caché de antes del paso 5, la copia
     * no empieza y dice qué hacer. La historia queda en `audits_historicos` y
     * repetir `migrate` con la llave corre solo lo que faltó.
     */
    public function test_sin_la_llave_la_copia_no_empieza_y_dice_que_quitar_la_cache(): void
    {
        $this->conLaReceta();
        config(['activity.chain.key' => '']);

        $error = $this->comoDueno(function (Connection $dueno): ?Throwable {
            $this->auditsDeOwenItConHistoria($dueno);

            return $this->error(fn () => $this->artisan('migrate')->run());
        });

        $this->assertStringContainsString('Falta AUDIT_CHAIN_KEY', (string) $error?->getMessage());
        $this->assertStringContainsString('php artisan config:clear', (string) $error?->getMessage());

        $this->comoDueno(function (Connection $dueno): void {
            $this->assertSame(0, $dueno->table('audits')->count());
            $this->assertSame(4, $dueno->table('audits_historicos')->count());

            config(['activity.chain.key' => 'llave-de-prueba']);
            $this->assertSame(0, $this->artisan('migrate')->run());
            $this->assertSame(4, $dueno->table('audits')->count());
        });
    }

    /** Una fila que la copia no puede guardar tal cual detiene la migración, y la copia se revierte entera. */
    public function test_la_receta_se_niega_a_dejar_una_copia_distinta_de_la_historia(): void
    {
        $this->conLaReceta();

        $error = $this->comoDueno(function (Connection $dueno): ?Throwable {
            $this->auditsDeOwenItConHistoria($dueno);
            // `ChainsItsHash` le pone fecha a lo que llega sin ella: la copia ya no es la historia.
            $dueno->table('audits')->where('id', 12)->update(['updated_at' => null]);

            return $this->error(fn () => $this->artisan('migrate')->run());
        });

        $this->assertStringContainsString('La copia no es igual a la historia', (string) $error?->getMessage());
        $this->comoDueno(function (Connection $dueno): void {
            $this->assertSame(0, $dueno->table('audits')->count(), 'La copia dejó filas.');
            $this->assertSame(4, $dueno->table('audits_historicos')->count());
        });
    }

    /** Un alta auditada que entra entre la migración del paquete y la copia, como sin mantenimiento, detiene la copia. */
    public function test_la_receta_no_copia_si_la_audits_nueva_ya_tiene_filas(): void
    {
        $this->conLaReceta();
        $entro = false;
        Event::listen(MigrationEnded::class, function () use (&$entro): void {
            if (! $entro && Schema::hasColumn('audits', 'hash')) {
                $entro = true;
                $this->registro();
            }
        });

        $error = $this->comoDueno(function (Connection $dueno): ?Throwable {
            $this->auditsDeOwenItConHistoria($dueno);

            return $this->error(fn () => $this->artisan('migrate')->run());
        });

        $this->assertTrue($entro);
        $this->assertStringContainsString('La audits nueva ya tiene filas', (string) $error?->getMessage());
        $this->comoDueno(fn (Connection $dueno) => $this->assertSame([1], $dueno->table('audits')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()));
    }

    /**
     * Como en un servidor de producción con la base en UTC y la app en otra
     * zona: la app en America/Mexico_City y la sesión en +00:00 (en Postgres,
     * UTC), con la base vacía y las dos migraciones de la receta entre las del
     * sistema.
     */
    private function conLaReceta(): void
    {
        $this->vaciarLaBase();

        config(['app.timezone' => 'America/Mexico_City', 'database.connections.prueba.timezone' => self::enMySql() ? '+00:00' : 'UTC']);
        date_default_timezone_set('America/Mexico_City');
        DB::purge('prueba');

        $this->app->make('migrator')->path(self::RECETA);
    }

    /**
     * Las catorce columnas de owen-it de cada fila, en orden de `id`: como
     * texto, y NULL como NULL.
     *
     * @return list<list<?string>>
     */
    private function filas(Connection $conexion, string $tabla): array
    {
        return array_map(
            fn (object $fila): array => array_map(fn (mixed $valor): ?string => $valor === null ? null : (string) $valor, array_values((array) $fila)),
            $conexion->table($tabla)->orderBy('id')->get(self::COLUMNAS)->all(),
        );
    }

    /** @return list<string> los índices de una tabla, en orden */
    private function indices(Connection $conexion, string $tabla): array
    {
        $indices = $conexion->getSchemaBuilder()->getIndexListing($tabla);
        sort($indices);

        return $indices;
    }

    /** @return list<string> los disparadores de una tabla, en orden */
    private function disparadores(Connection $conexion, string $tabla): array
    {
        $disparadores = array_column($conexion->select(self::enMySql()
            ? 'select trigger_name as nombre from information_schema.triggers where trigger_schema = database() and event_object_table = ?'
            : 'select t.tgname as nombre from pg_trigger t join pg_class c on c.oid = t.tgrelid where c.relname = ? and not t.tgisinternal', [$tabla]), 'nombre');
        sort($disparadores);

        return $disparadores;
    }

    /**
     * La `audits` que crea owen-it, sin `hash`, con cuatro registros de antes,
     * huecos en sus `id` y columnas en NULL y vacías.
     */
    private function auditsDeOwenItConHistoria(Connection $dueno): void
    {
        $dueno->getSchemaBuilder()->create('audits', function (Blueprint $tabla): void {
            $tabla->bigIncrements('id');
            $tabla->string('user_type')->nullable();
            $tabla->unsignedBigInteger('user_id')->nullable();
            $tabla->string('event');
            $tabla->morphs('auditable');
            $tabla->text('old_values')->nullable();
            $tabla->text('new_values')->nullable();
            $tabla->text('url')->nullable();
            $tabla->ipAddress('ip_address')->nullable();
            $tabla->string('user_agent', 1023)->nullable();
            $tabla->string('tags')->nullable();
            $tabla->timestamps();
            $tabla->index(['user_id', 'user_type']);
        });

        $una = [
            'user_type' => 'App\\Models\\User',
            'user_id' => 7,
            'event' => 'updated',
            'auditable_type' => 'App\\Models\\Contact',
            'old_values' => '{"name":"Pepe"}',
            'new_values' => '{"name":"José","nota":"con \\"comillas\\""}',
            'url' => 'https://ejemplo.test/contactos',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Mozilla/5.0 (X11; Linux x86_64)',
            'tags' => null,
        ];

        foreach ([
            5 => ['created_at' => '2026-03-01 10:00:00'],
            9 => ['created_at' => '2026-03-01 10:00:00', 'tags' => 'canal:web'],
            12 => ['created_at' => '2026-07-15 23:30:05', 'user_agent' => '', 'old_values' => '[]'],
            // Lo que deja un comando: sin usuario, sin petición y sin valores de antes.
            14 => ['created_at' => '2026-11-01 01:30:00', 'user_type' => null, 'user_id' => null, 'event' => 'created', 'old_values' => null, 'url' => null, 'ip_address' => null, 'user_agent' => null],
        ] as $id => $propio) {
            $fila = ['id' => $id, 'auditable_id' => 40 + $id, ...$una, ...$propio];
            $dueno->table('audits')->insert([...$fila, 'updated_at' => $fila['created_at']]);
        }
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
