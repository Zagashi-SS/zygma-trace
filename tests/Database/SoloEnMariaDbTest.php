<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\Models\Audit;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

/**
 * Lo que solo existe en MariaDB, o que ahí se comporta distinto que en MySQL
 * 8.4. Lo que pide más de un proceso o reiniciar el servidor está medido en
 * scripts/pruebas/riesgos-mariadb.
 */
#[Group('solo-mariadb')]
class SoloEnMariaDbTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        if (! self::enMariaDb()) {
            $this->markTestSkipped('Solo aplica a MariaDB.');
        }

        parent::setUp();
    }

    public function test_no_hay_set_persist_y_el_ajuste_del_binlog_lo_pone_quien_administra_con_set_global(): void
    {
        // Sin SET PERSIST, lo que sobrevive a un reinicio es la configuración del servidor.
        $this->assertStringContainsString('1064', (string) $this->rechazo($this->raiz(), 'SET PERSIST log_bin_trust_function_creators = 1'));

        $this->comoDueno(fn (Connection $dueno) => $this->assertStringContainsString(
            '1227',
            (string) $this->rechazo($dueno, 'SET GLOBAL log_bin_trust_function_creators = 1'),
        ));
        $this->assertNull($this->rechazo($this->raiz(), 'SET GLOBAL log_bin_trust_function_creators = 1'));
    }

    public function test_con_innodb_snapshot_isolation_el_alta_de_una_transaccion_de_negocio_falla_si_otra_sesion_encadeno_despues(): void
    {
        $app = DB::connection('prueba');
        $this->registro();

        $intento = function (string $ajuste) use ($app): ?Throwable {
            $app->unprepared("SET SESSION innodb_snapshot_isolation = {$ajuste}");

            return $this->error(fn () => $app->transaction(function () use ($app): void {
                // La transacción de negocio ya leyó algo: con REPEATABLE READ su foto queda fija aquí.
                $app->table('audits')->count();
                $this->enOtraSesion(fn () => $this->registro());
                $this->registro();
            }));
        };

        // La lectura con candado del último eslabón encuentra una fila más nueva que la foto.
        $this->assertStringContainsString('1020', (string) $intento('ON')?->getMessage());
        $this->assertNull($intento('OFF'));

        // La que falló se revirtió con su transacción de negocio; las demás encadenan.
        $this->assertSame(4, Audit::query()->count());
        $this->assertNull(Audit::verifyChain()['broken']);
    }
}
