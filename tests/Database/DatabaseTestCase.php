<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Carbon\CarbonImmutable;
use Closure;
use Zygma\Trace\ActivityCatalog;
use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Enums\AccessActivity;
use Zygma\Trace\Models\Activity;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Tests\Support\HechoDePrueba;
use Zygma\Trace\Tests\TestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * La base de las pruebas que necesitan un motor de verdad. Corren con
 * `bin/probar-con-base.sh <pgsql|mysql>`, que levanta el motor y pasa dónde
 * está.
 *
 * Cada prueba empieza con la base vacía y recién migrada. Migra el dueño y la
 * prueba corre con la cuenta de la app, como en un sistema instalado. En MySQL
 * son dos cuentas distintas y la app solo lee e inserta; en Postgres es la
 * misma, porque ahí los disparadores rechazan también al dueño.
 *
 * Cuatro conexiones: `prueba`, la principal; `otra`, una segunda sesión de la
 * app; `duena`, la cuenta que migra, como la declara un anfitrión; y `raiz`,
 * quien administra el servidor.
 */
abstract class DatabaseTestCase extends TestCase
{
    private const BASE = 'traza';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $motor = self::motor();
        $conexion = fn (string $usuario, ?string $base): array => [
            'driver' => $motor,
            'host' => (string) env('PRUEBA_DB_HOST'),
            'port' => (string) env('PRUEBA_DB_PUERTO'),
            'database' => $base,
            'username' => $usuario,
            'password' => (string) env('PRUEBA_DB_CLAVE'),
            'charset' => $motor === 'mysql' ? 'utf8mb4' : 'utf8',
            'prefix' => '',
        ];

        $app['config']->set('database.default', 'prueba');
        $app['config']->set('database.connections.prueba', $conexion(self::app(), self::BASE));
        $app['config']->set('database.connections.otra', $conexion(self::app(), self::BASE));
        $app['config']->set('database.connections.duena', $conexion(self::dueno(), self::BASE));
        $app['config']->set('database.connections.raiz', $conexion(
            $motor === 'mysql' ? 'root' : 'postgres',
            $motor === 'mysql' ? null : 'postgres',
        ));
        $app['config']->set('activity.chain.key', 'llave-de-prueba');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        ActivityCatalog::kinds(HechoDePrueba::class);

        $this->vaciarLaBase();
        // `run()` y no el destructor del comando: tiene que correr con la cuenta del dueño.
        $this->assertSame(0, $this->comoDueno(fn () => $this->artisan('migrate')->run()));
        $this->darPermisosALaApp();
    }

    protected function tearDown(): void
    {
        // Una transacción que una prueba dejó abierta no debe retener candados para la siguiente.
        if ($this->app !== null) {
            foreach (['prueba', 'otra', 'duena', 'raiz'] as $nombre) {
                DB::purge($nombre);
            }
        }

        parent::tearDown();
    }

    protected static function motor(): string
    {
        $motor = (string) env('PRUEBA_DB_MOTOR');

        return in_array($motor, ['pgsql', 'mysql'], true)
            ? $motor
            : throw new RuntimeException('Estas pruebas corren con bin/probar-con-base.sh <pgsql|mysql>.');
    }

    protected static function enMySql(): bool
    {
        return self::motor() === 'mysql';
    }

    /** Corre algo con la cuenta que migra, y vuelve a la de la app. */
    protected function comoDueno(Closure $hace): mixed
    {
        $this->identidad(self::dueno());

        try {
            return $hace(DB::connection('prueba'));
        } finally {
            $this->identidad(self::app());
        }
    }

    /**
     * Corre algo en una segunda sesión de la app, con otra zona horaria: lo
     * guardado no depende de quién lo lee.
     */
    protected function enOtraSesion(Closure $hace): mixed
    {
        DB::connection('otra')->unprepared(self::enMySql() ? "SET time_zone = '+09:00'" : "SET TIME ZONE 'Asia/Tokyo'");
        config(['audit.drivers.database.connection' => 'otra', 'activity.connection' => 'otra']);

        try {
            return $hace();
        } finally {
            config(['audit.drivers.database.connection' => null, 'activity.connection' => null]);
        }
    }

    /**
     * Un registro de auditoría, guardado como lo guarda owen-it.
     *
     * @param  array<string, mixed>  $datos
     */
    protected function registro(array $datos = []): Audit
    {
        return Audit::create($datos + [
            'user_type' => 'App\\Models\\User',
            'user_id' => '7',
            'event' => 'updated',
            'auditable_type' => 'App\\Models\\Contact',
            'auditable_id' => '0193b6a0-0000-7000-8000-0000000000c1',
            'old_values' => ['name' => 'Pepe'],
            'new_values' => ['name' => 'José'],
            'url' => 'https://ejemplo.test/contactos',
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Mozilla/5.0 (X11; Linux x86_64)',
        ]);
    }

    /**
     * Un hecho de la actividad.
     *
     * @param  array<string, mixed>  $datos
     */
    protected function hecho(array $datos = []): Activity
    {
        return Activity::create($datos + [
            'user_id' => 7,
            'user_name' => 'Oscar Prueba',
            'event' => AccessActivity::Logout,
            'ip' => '127.0.0.1',
            'user_agent' => 'Mozilla/5.0 (X11; Linux x86_64)',
            'occurred_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * @param  class-string<Audit|Activity>  $modelo
     * @return array{Model, Model, Model}
     */
    protected function tresFilas(string $modelo): array
    {
        $una = fn (): Model => $modelo === Audit::class ? $this->registro() : $this->hecho();

        return [$una(), $una(), $una()];
    }

    /** Lo que haría quien tiene la cuenta dueña: quitar la protección, tocar la tabla y volver a ponerla. */
    protected function sinProteccion(Model $fila, callable $hace): void
    {
        $this->comoDueno(function (Connection $dueno) use ($fila, $hace): void {
            $motor = app(Engine::class);
            $motor->unprotect($dueno, $fila->getTable());
            $hace($dueno);
            $motor->protect($dueno, $fila->getTable(), 'Protegida de nuevo.');
        });
    }

    /** Lo que lanza un bloque, o null si termina bien. */
    protected function error(Closure $hace): ?Throwable
    {
        try {
            $hace();
        } catch (Throwable $error) {
            return $error;
        }

        return null;
    }

    /** El error con el que la base rechaza una sentencia, o null si la dejó pasar. */
    protected function rechazo(Connection $conexion, string $sql): ?string
    {
        try {
            $conexion->unprepared($sql);
        } catch (QueryException $error) {
            return $error->getMessage();
        }

        return null;
    }

    protected function raiz(): Connection
    {
        return DB::connection('raiz');
    }

    private function identidad(string $usuario): void
    {
        config(['database.connections.prueba.username' => $usuario]);
        DB::purge('prueba');
    }

    private static function dueno(): string
    {
        return self::enMySql() ? 'traza_migra' : 'postgres';
    }

    private static function app(): string
    {
        return self::enMySql() ? 'traza_app' : 'postgres';
    }

    protected function vaciarLaBase(): void
    {
        $raiz = $this->raiz();
        $base = self::BASE;

        if (! self::enMySql()) {
            if ($raiz->selectOne('select 1 from pg_database where datname = ?', [$base]) === null) {
                $raiz->unprepared("CREATE DATABASE {$base}");
            }
            DB::connection('prueba')->unprepared('DROP SCHEMA public CASCADE; CREATE SCHEMA public;');

            return;
        }

        $clave = (string) env('PRUEBA_DB_CLAVE');
        $raiz->unprepared("DROP DATABASE IF EXISTS {$base}");
        $raiz->unprepared("CREATE DATABASE {$base}");
        foreach ([self::dueno(), self::app()] as $usuario) {
            $raiz->unprepared("CREATE USER IF NOT EXISTS '{$usuario}'@'%' IDENTIFIED BY '{$clave}'");
        }
        $raiz->unprepared("GRANT ALL PRIVILEGES ON {$base}.* TO '".self::dueno()."'@'%'");
    }

    /**
     * La regla vigente en MySQL: la app solo lee e inserta en las tablas
     * encadenadas, y toma la fila de candado de su cadena.
     */
    protected function darPermisosALaApp(string $auditoria = 'audits'): void
    {
        if (! self::enMySql()) {
            return;
        }

        $app = "'".self::app()."'@'%'";
        $base = self::BASE;
        $this->raiz()->unprepared("GRANT SELECT, INSERT ON {$base}.{$auditoria} TO {$app}");
        $this->raiz()->unprepared("GRANT SELECT, INSERT ON {$base}.activity_log TO {$app}");
        $this->raiz()->unprepared("GRANT SELECT, UPDATE ON {$base}.activity_chain_locks TO {$app}");
    }

    /** Permisos de la app sobre una tabla del anfitrión. En Postgres no hacen falta: la app es el dueño. */
    protected function darALaApp(string $permisos, string $tabla): void
    {
        if (self::enMySql()) {
            $this->raiz()->unprepared("GRANT {$permisos} ON ".self::BASE.".{$tabla} TO '".self::app()."'@'%'");
        }
    }
}
