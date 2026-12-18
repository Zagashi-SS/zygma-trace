<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Engines\MySqlEngine;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * Lo que solo existe en MySQL y en MariaDB: la fila de candado de cada cadena,
 * la tabla donde se anotan los intentos rechazados y lo que cambia según cómo
 * esté configurado el servidor.
 */
#[Group('solo-mysql')]
class SoloEnMySqlTest extends DatabaseTestCase
{
    private const string MENSAJE = 'La auditoría no se modifica ni se borra: rompería la cadena que la acredita.';

    protected function setUp(): void
    {
        if (! self::enMySql()) {
            $this->markTestSkipped('Solo aplica a MySQL y a MariaDB.');
        }

        parent::setUp();
    }

    public function test_el_alta_espera_a_quien_tiene_la_fila_de_candado_de_su_cadena(): void
    {
        $otra = DB::connection('otra');
        $otra->beginTransaction();
        $otra->select('select chain from '.MySqlEngine::LOCKS." where chain = 'audits' for update");
        DB::unprepared('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $this->registro();
            $this->fail('El alta no esperó la fila de candado.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('Lock wait timeout', $error->getMessage());
        }

        // La otra cadena tiene su propia fila: no espera a esta.
        $this->assertNull($this->hecho()->previous_hash);
    }

    public function test_sin_la_fila_de_candado_el_alta_falla_diciendo_que_falta(): void
    {
        $this->comoDueno(fn (Connection $dueno) => $dueno->delete('delete from '.MySqlEngine::LOCKS." where chain = 'audits'"));

        $error = $this->error(fn () => $this->registro());

        // Sin esto el alta sigue, y una de cada cuatro muere por interbloqueo.
        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertNotInstanceOf(QueryException::class, $error);
        $this->assertStringContainsString('audits', $error->getMessage());
    }

    public function test_la_app_no_puede_cambiar_ni_borrar_la_fila_de_candado(): void
    {
        $app = DB::connection('prueba');

        $this->assertStringContainsString('no se modifica', (string) $this->rechazo($app, 'UPDATE '.MySqlEngine::LOCKS." SET chain = 'otra'"));
        $this->assertNotNull($this->rechazo($app, 'DELETE FROM '.MySqlEngine::LOCKS));
        $this->assertSame(['activity_log', 'audits'], $app->table(MySqlEngine::LOCKS)->orderBy('chain')->pluck('chain')->all());
    }

    /** Revertir las migraciones del paquete se lleva lo que crearon para sus cadenas, y se pueden repetir. */
    public function test_revertir_las_migraciones_quita_el_candado_y_los_rechazos_que_crearon(): void
    {
        $this->comoDueno(function (Connection $dueno): void {
            $this->assertSame(0, $this->artisan('migrate:rollback')->run());

            $this->assertFalse($dueno->getSchemaBuilder()->hasTable(MySqlEngine::LOCKS));
            $this->assertFalse($dueno->getSchemaBuilder()->hasTable(MySqlEngine::REJECTIONS));
            $this->assertSame([], $this->disparadoresDeLaBase($dueno));

            $this->assertSame(0, $this->artisan('migrate')->run());
        });
        $this->darPermisosALaApp();

        $this->assertNull($this->registro()->previous_hash);
    }

    /** Una cadena del sistema sigue tomando su candado y anotando sus rechazos: no se le quitan. */
    public function test_revertir_las_migraciones_no_quita_el_candado_ni_los_rechazos_de_una_cadena_del_sistema(): void
    {
        $this->comoDueno(function (Connection $dueno): void {
            $this->tablaDelSistema($dueno, 'pagos');
            app(Engine::class)->registerChain($dueno, 'pagos');
            app(Engine::class)->protect($dueno, 'pagos', 'Un pago no se modifica.');

            $this->assertSame(0, $this->artisan('migrate:rollback')->run());

            $this->assertSame(['pagos'], $dueno->table(MySqlEngine::LOCKS)->pluck('chain')->all());
            $this->assertSame(['activity_chain_locks_no_update', 'pagos_no_delete', 'pagos_no_update'], $this->disparadoresDeLaBase($dueno));
            $this->assertNotNull($this->rechazo($dueno, 'DELETE FROM pagos'));
            $this->assertSame(1, $dueno->table(MySqlEngine::REJECTIONS)->where('table_name', 'pagos')->count());
        });
    }

    /** Sin cadenas, el candado se va; los rechazos se quedan mientras un disparador anote en ellos. */
    public function test_revertir_las_migraciones_no_quita_los_rechazos_donde_anota_una_tabla_protegida(): void
    {
        $this->comoDueno(function (Connection $dueno): void {
            $this->tablaDelSistema($dueno, 'notas');
            app(Engine::class)->protect($dueno, 'notas', 'Una nota no se modifica.');

            $this->assertSame(0, $this->artisan('migrate:rollback')->run());

            $this->assertFalse($dueno->getSchemaBuilder()->hasTable(MySqlEngine::LOCKS));
            $this->assertTrue($dueno->getSchemaBuilder()->hasTable(MySqlEngine::REJECTIONS));
            $this->assertNotNull($this->rechazo($dueno, 'DELETE FROM notas'));
            $this->assertSame(1, $dueno->table(MySqlEngine::REJECTIONS)->where('table_name', 'notas')->count());
        });
    }

    /** Una tabla del sistema con una fila, que no creó el paquete. */
    private function tablaDelSistema(Connection $dueno, string $tabla): void
    {
        $dueno->unprepared("CREATE TABLE {$tabla} (id bigint NOT NULL PRIMARY KEY)");
        $dueno->table($tabla)->insert(['id' => 1]);
    }

    /** @return list<string> los disparadores de la base, en orden */
    private function disparadoresDeLaBase(Connection $dueno): array
    {
        $disparadores = array_column($dueno->select('select trigger_name as nombre from information_schema.triggers where trigger_schema = database()'), 'nombre');
        sort($disparadores);

        return $disparadores;
    }

    public function test_el_intento_que_rechaza_el_disparador_queda_anotado_aunque_la_transaccion_se_revierta(): void
    {
        $registro = $this->registro();

        $anotado = $this->comoDueno(function (Connection $dueno): object {
            $dueno->beginTransaction();
            $this->assertStringContainsString(self::MENSAJE, (string) $this->rechazo($dueno, 'DELETE FROM audits'));
            $dueno->rollBack();

            return $dueno->table(MySqlEngine::REJECTIONS)->sole();
        });

        $this->assertSame(['DELETE', 'audits', (string) $registro->getKey()], [$anotado->operation, $anotado->table_name, $anotado->row_id]);
        $this->assertStringStartsWith('traza_migra@', $anotado->account);
        // La app no puede leer ni borrar lo anotado.
        $this->assertNotNull($this->rechazo(DB::connection('prueba'), 'SELECT * FROM '.MySqlEngine::REJECTIONS));
    }

    public function test_replace_e_insert_on_duplicate_key_update_tambien_se_rechazan_y_quedan_anotados(): void
    {
        $id = $this->registro()->getKey();

        $anotados = $this->comoDueno(function (Connection $dueno) use ($id): array {
            $dueno->beginTransaction();
            // REPLACE borra la fila con la que choca antes de insertar: lo detiene el disparador de DELETE.
            $this->assertStringContainsString(self::MENSAJE, (string) $this->rechazo($dueno, "REPLACE INTO audits (id, event, auditable_type, auditable_id) VALUES ({$id}, 'alterado', 'x', '1')"));
            // Y el alta que choca con ON DUPLICATE KEY UPDATE se vuelve un UPDATE.
            $this->assertStringContainsString(self::MENSAJE, (string) $this->rechazo($dueno, "INSERT INTO audits (id, event, auditable_type, auditable_id) VALUES ({$id}, 'alterado', 'x', '1') ON DUPLICATE KEY UPDATE event = 'alterado'"));
            $dueno->rollBack();

            return array_map(fn (object $fila): array => [$fila->operation, $fila->row_id], $dueno->table(MySqlEngine::REJECTIONS)->orderBy('id')->get()->all());
        });

        $this->assertSame([['DELETE', (string) $id], ['UPDATE', (string) $id]], $anotados);
        $this->assertSame('updated', DB::connection('prueba')->table('audits')->where('id', $id)->value('event'));
    }

    /** MariaDB no tiene `enforce_gtid_consistency`. */
    #[Group('sin-mariadb')]
    public function test_con_gtid_los_disparadores_rechazan_sin_anotar(): void
    {
        $this->registro();
        $this->raiz()->unprepared('SET GLOBAL enforce_gtid_consistency = ON');

        try {
            $this->comoDueno(function (Connection $dueno): void {
                $motor = app(Engine::class);
                $motor->unprotect($dueno, 'audits');
                $motor->protect($dueno, 'audits', self::MENSAJE);

                // Con la anotación, aquí el servidor contesta el error 1785 en vez del mensaje.
                $this->assertStringContainsString(self::MENSAJE, (string) $this->rechazo($dueno, "UPDATE audits SET event = 'alterado'"));
                $this->assertSame(0, $dueno->table(MySqlEngine::REJECTIONS)->count());
            });
        } finally {
            $this->raiz()->unprepared('SET GLOBAL enforce_gtid_consistency = OFF');
        }
    }

    public function test_si_no_puede_crear_disparadores_la_migracion_se_detiene_antes_de_crear_la_tabla(): void
    {
        $this->vaciarLaBase();
        $this->raiz()->unprepared('SET GLOBAL log_bin_trust_function_creators = 0');

        try {
            $this->comoDueno(function (Connection $dueno): void {
                $error = $this->error(fn () => $this->artisan('migrate')->run());

                $this->assertInstanceOf(RuntimeException::class, $error);
                $this->assertNotInstanceOf(QueryException::class, $error, 'Tiene que decirlo el paquete, no el error 1419 del servidor.');
                $this->assertStringContainsString('log_bin_trust_function_creators', $error->getMessage());

                // Ni `audits`, ni la sonda con la que lo comprobó, ni las tablas de la migración siguiente.
                $this->assertSame(['migrations'], array_column($dueno->select('select table_name as tabla from information_schema.tables where table_schema = database()'), 'tabla'), 'Quedó una tabla a medias.');
            });
        } finally {
            $this->raiz()->unprepared('SET GLOBAL log_bin_trust_function_creators = 1');
        }
    }

    public function test_repetir_la_migracion_sobre_una_tabla_a_medias_repone_el_disparador_que_falta(): void
    {
        $this->registro();

        $this->comoDueno(function (Connection $dueno): void {
            // Como queda una migración que murió entre crear la tabla y crear su disparador.
            $dueno->unprepared('DROP TRIGGER audits_no_update');
            $dueno->table('migrations')->where('migration', 'like', '%create_audits_table')->delete();
            $this->assertNull($this->rechazo($dueno, "UPDATE audits SET tags = 'sin disparador, pasa'"));

            $this->assertSame(0, $this->artisan('migrate')->run());

            $this->assertStringContainsString(self::MENSAJE, (string) $this->rechazo($dueno, "UPDATE audits SET event = 'alterado'"));
            $this->assertSame(1, $dueno->table('audits')->count());
        });
    }

    public function test_los_uuid_de_activity_log_son_char_36_con_cualquier_driver(): void
    {
        // Con el driver `mariadb`, `uuid()` habría creado el tipo nativo de MariaDB.
        $columnas = DB::connection('prueba')->select(
            "select column_name as columna, column_type as tipo from information_schema.columns
                where table_schema = database() and table_name = 'activity_log' and column_name in ('id', 'trace_id')",
        );

        $this->assertEqualsCanonicalizing(['id' => 'char(36)', 'trace_id' => 'char(36)'], array_column($columnas, 'tipo', 'columna'));
    }

    public function test_un_mensaje_de_mas_de_128_caracteres_no_llega_a_la_base(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->comoDueno(fn (Connection $dueno) => app(Engine::class)->protect($dueno, 'audits', str_repeat('ñ', 129)));
    }
}
