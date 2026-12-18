<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Closure;
use Zygma\Trace\Models\Audit;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Group;

/**
 * La batería en un anfitrión con dos cuentas cuya suite entra con la que
 * migra, para que `RefreshDatabase` corra en sus otras clases: la conexión por
 * defecto es la dueña, y la batería abre ella la de la app.
 *
 * Hereda las pruebas de la otra clase: las diez de la batería y sus guardas
 * valen igual entrando así.
 */
class BateriaConLaSuiteDuenaTest extends BateriaDeAceptacionTest
{
    protected ?string $deLaApp = 'prueba';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.default', 'duena');
    }

    public function test_lo_que_escribe_entra_por_la_conexion_de_la_app(): void
    {
        $porDonde = $this->porDondeEntra('/^insert into/', fn () => $this->test_crear_actualizar_eliminar_y_restaurar_dejan_una_fila_por_cambio());

        $this->assertSame(['prueba'], $porDonde);
    }

    /** Sin `ownerConnection()`, la cuenta que migra es la de la suite, no la que la batería abrió. */
    public function test_sin_declarar_la_duena_vacia_las_cadenas_por_la_conexion_de_la_suite(): void
    {
        $this->duena = null;
        $this->openAcceptanceBattery();
        $this->registro();

        $porDonde = $this->porDondeEntra('/^delete from .audits/', fn () => $this->closeAcceptanceBattery());

        $this->assertSame(['duena'], $porDonde);
    }

    /** `RefreshDatabase` abre su transacción en la conexión de la suite, que aquí no es ni la de la app ni la dueña. */
    public function test_no_corre_con_una_transaccion_en_la_conexion_de_la_suite(): void
    {
        config(['database.connections.migra' => config('database.connections.duena')]);
        $this->duena = 'migra';
        $this->registro();
        DB::connection('duena')->beginTransaction();

        try {
            $error = $this->error(fn () => $this->openAcceptanceBattery());
        } finally {
            DB::connection('duena')->rollBack();
            $this->duena = 'duena';
            DB::purge('migra');
        }

        $this->assertInstanceOf(AssertionFailedError::class, $error);
        $this->assertStringContainsString('no corre dentro de una transacción', $error->getMessage());
        $this->assertSame(1, Audit::query()->count(), 'Vació la cadena antes de negarse.');
    }

    /** Por la conexión que declara `appConnection()` escribe la batería: también ella dice a qué base entró. */
    public function test_tambien_le_pregunta_a_la_conexion_que_declara_la_app(): void
    {
        $this->registro();
        $otra = self::enMySql() ? 'information_schema' : 'postgres';
        config(['database.connections.a_otra_base' => ['database' => $otra] + config('database.connections.prueba')]);
        DB::connection('a_otra_base')->setDatabaseName('traza');
        $this->deLaApp = 'a_otra_base';

        try {
            $error = $this->error(fn () => $this->openAcceptanceBattery());
        } finally {
            $this->deLaApp = 'prueba';
            DB::setDefaultConnection('prueba');
            DB::purge('a_otra_base');
        }

        $this->assertInstanceOf(AssertionFailedError::class, $error);
        $this->assertStringContainsString("la conexión «a_otra_base» entró a «{$otra}»", $error->getMessage());
        $this->assertSame(1, Audit::query()->count(), 'Vació la cadena antes de negarse.');
    }

    /** La regla vigente no cambia: entrando con la cuenta que migra, la segunda cuenta es la que declara `appConnection()`. */
    #[Group('solo-mysql')]
    public function test_en_mysql_pide_dos_cuentas(): void
    {
        $this->deLaApp = null;
        $error = $this->error(fn () => $this->openAcceptanceBattery());
        // Al cerrar vuelve a comprobar sus cuentas: la conexión de la app, otra vez la principal.
        $this->deLaApp = 'prueba';
        DB::setDefaultConnection('prueba');

        $this->assertInstanceOf(AssertionFailedError::class, $error);
        $this->assertStringContainsString('pide dos cuentas', $error->getMessage());
        $this->assertStringContainsString('appConnection()', $error->getMessage());
    }

    /**
     * Las conexiones por las que entraron las sentencias que cumplen el patrón.
     *
     * @return list<string>
     */
    private function porDondeEntra(string $patron, Closure $hace): array
    {
        $conexiones = [];
        DB::listen(function (QueryExecuted $consulta) use ($patron, &$conexiones): void {
            if (preg_match($patron.'i', $consulta->sql) === 1) {
                $conexiones[$consulta->connectionName] = true;
            }
        });

        $hace();

        return array_keys($conexiones);
    }
}
