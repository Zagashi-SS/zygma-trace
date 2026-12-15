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
 * Lo que solo existe en MySQL: la fila de candado de cada cadena, la tabla
 * donde se anotan los intentos rechazados y lo que cambia según cómo esté
 * configurado el servidor.
 */
#[Group('solo-mysql')]
class SoloEnMySqlTest extends DatabaseTestCase
{
    private const string MENSAJE = 'La auditoría no se modifica ni se borra: rompería la cadena que la acredita.';

    protected function setUp(): void
    {
        if (! self::enMySql()) {
            $this->markTestSkipped('Solo aplica a MySQL.');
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

                $this->assertFalse($dueno->getSchemaBuilder()->hasTable('audits'), 'Quedó la tabla, sin protección.');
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

    public function test_un_mensaje_de_mas_de_128_caracteres_no_llega_a_la_base(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->comoDueno(fn (Connection $dueno) => app(Engine::class)->protect($dueno, 'audits', str_repeat('ñ', 129)));
    }
}
