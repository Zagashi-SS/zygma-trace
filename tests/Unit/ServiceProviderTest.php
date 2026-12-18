<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Composer\InstalledVersions;
use Zygma\Trace\TraceServiceProvider;
use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Engines\MySqlEngine;
use Zygma\Trace\Engines\PostgresEngine;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Tests\TestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\Attributes\WithEnv;
use PHPUnit\Framework\Attributes\DataProvider;

class ServiceProviderTest extends TestCase
{
    /**
     * Lo publicado vive en propiedades estáticas de Laravel, que sobreviven de
     * una prueba a la siguiente: se vacían antes de que arranque el provider.
     */
    protected function setUp(): void
    {
        ServiceProvider::$publishes = [];
        ServiceProvider::$publishGroups = [];

        parent::setUp();
    }

    public function test_el_registro_nace_apagado(): void
    {
        $this->assertFalse(config('activity.enabled'));
    }

    #[WithEnv('AUDIT_HEADS_TO', 'ancla@ejemplo.test')]
    public function test_el_destino_de_las_cabezas_sale_de_audit_heads_to(): void
    {
        $this->assertSame('ancla@ejemplo.test', config('activity.chain.heads_to'));
    }

    public function test_publica_su_configuracion_con_el_tag_activity_config(): void
    {
        $this->assertSame(
            [dirname(__DIR__, 2).'/config/activity.php' => config_path('activity.php')],
            $this->publicado('activity-config'),
        );
    }

    #[DefineEnvironment('enMySql')]
    public function test_publica_las_migraciones_de_su_motor_con_el_tag_activity_migrations(): void
    {
        $this->assertSame(
            [dirname(__DIR__, 2).'/database/migrations/mysql' => database_path('migrations')],
            $this->publicado('activity-migrations'),
        );
    }

    #[DefineEnvironment('enMariaDb')]
    public function test_con_el_driver_mariadb_publica_las_migraciones_de_mysql(): void
    {
        $this->assertSame(
            [dirname(__DIR__, 2).'/database/migrations/mysql' => database_path('migrations')],
            $this->publicado('activity-migrations'),
        );
    }

    #[DefineEnvironment('conLaConexionVacia')]
    public function test_una_conexion_de_la_actividad_vacia_es_la_principal(): void
    {
        $this->assertInstanceOf(MySqlEngine::class, app(Engine::class));
        $this->assertNotSame([], $this->publicado('activity-migrations'));
    }

    public function test_en_otro_motor_no_publica_migraciones(): void
    {
        $this->assertSame([], $this->publicado('activity-migrations'));
    }

    #[DataProvider('motores')]
    public function test_la_pieza_de_motor_sale_del_driver_de_la_conexion_de_la_actividad(string $driver, string $pieza): void
    {
        config(['database.connections.de-la-actividad' => ['driver' => $driver], 'activity.connection' => 'de-la-actividad']);

        $this->assertInstanceOf($pieza, app(Engine::class));
    }

    public function test_en_otro_motor_la_pieza_falla_diciendo_cual(): void
    {
        $this->expectExceptionMessage('corre en Postgres, en MySQL y en MariaDB, no en «sqlite»');

        app(Engine::class);
    }

    /** `php artisan about` dice la versión del paquete y que no corre en el motor de la conexión. */
    public function test_about_dice_la_version_y_que_el_motor_no_esta_soportado(): void
    {
        Artisan::call('about', ['--only' => 'ZygmaTrace', '--json' => true]);

        $this->assertSame(
            ['versión' => InstalledVersions::getPrettyVersion('zygma/trace'), 'motor' => 'sqlite · no soportado'],
            json_decode(Artisan::output(), true)['zygma_trace'] ?? null,
        );
    }

    #[WithEnv('AUDIT_CHAIN_KEY', 'una-llave')]
    public function test_la_llave_de_la_cadena_sale_de_la_variable_audit_chain_key(): void
    {
        $this->assertSame('una-llave', config('activity.chain.key'));
    }

    public function test_sin_llave_no_se_puede_encadenar(): void
    {
        $this->expectExceptionMessage('AUDIT_CHAIN_KEY');

        (new Audit)->computeHash(null);
    }

    /** @return array<string, array{string, class-string<Engine>}> */
    public static function motores(): array
    {
        return [
            'pgsql' => ['pgsql', PostgresEngine::class],
            'mysql' => ['mysql', MySqlEngine::class],
            'mariadb' => ['mariadb', MySqlEngine::class],
        ];
    }

    /** @param  Application  $app */
    protected function enMySql($app): void
    {
        $app['config']->set('database.connections.testing.driver', 'mysql');
    }

    /** @param  Application  $app */
    protected function enMariaDb($app): void
    {
        $app['config']->set('database.connections.testing.driver', 'mariadb');
    }

    /**
     * Como queda con `ACTIVITY_DB_CONNECTION=` sin valor en el `.env`.
     *
     * @param  Application  $app
     */
    protected function conLaConexionVacia($app): void
    {
        $this->enMySql($app);
        $app['config']->set('activity.connection', '');
    }

    /** @return array<string, string> lo que el provider publica con un tag, con las rutas de origen resueltas */
    private function publicado(string $tag): array
    {
        $publicado = ServiceProvider::pathsToPublish(TraceServiceProvider::class, $tag);

        return array_combine(array_map(realpath(...), array_keys($publicado)), array_values($publicado));
    }
}
