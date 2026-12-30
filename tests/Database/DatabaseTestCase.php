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
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * La base de las pruebas que necesitan un motor de verdad. Corren con
 * `bin/probar-con-base.sh <pgsql|mysql|mariadb>`, que levanta el motor y pasa
 * dónde está.
 *
 * Cada prueba empieza con la base vacía y recién migrada. Migra el dueño y la
 * prueba corre con la cuenta de la app, como en un sistema instalado. En MySQL
 * son dos cuentas distintas y la app solo lee e inserta; en Postgres es la
 * misma, porque ahí los disparadores rechazan también al dueño.
 *
 * MariaDB corre con la misma pieza que MySQL, así que aquí cuenta como MySQL:
 * `enMySql()` es cierto para los dos, y el grupo `solo-mysql` corre en los dos.
 * Lo que solo existe en MySQL 8.4 va además en el grupo `sin-mariadb`, y lo que
 * solo existe en MariaDB, en `solo-mariadb`. Con MariaDB las pruebas entran con
 * el driver `mysql` de Laravel, salvo que `PRUEBA_DB_DRIVER` pida `mariadb`.
 *
 * Cuatro conexiones: `prueba`, la principal; `otra`, una segunda sesión de la
 * app; `duena`, la cuenta que migra, como la declara un anfitrión; y `raiz`,
 * quien administra el servidor.
 */
abstract class DatabaseTestCase extends TestCase
{
    private const BASE = 'traza';

    /** Si este proceso ya dijo con qué driver y contra qué servidor corren sus pruebas. */
    private static bool $anunciada = false;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $driver = self::driver();
        $conexion = fn (string $usuario, ?string $base): array => [
            'driver' => $driver,
            'host' => (string) env('PRUEBA_DB_HOST'),
            'port' => (string) env('PRUEBA_DB_PUERTO'),
            'database' => $base,
            'username' => $usuario,
            'password' => (string) env('PRUEBA_DB_CLAVE'),
            'charset' => self::enMySql() ? 'utf8mb4' : 'utf8',
            'prefix' => '',
        ];

        $app['config']->set('database.default', 'prueba');
        $app['config']->set('database.connections.prueba', $conexion(self::app(), self::BASE));
        $app['config']->set('database.connections.otra', $conexion(self::app(), self::BASE));
        $app['config']->set('database.connections.duena', $conexion(self::dueno(), self::BASE));
        $app['config']->set('database.connections.raiz', $conexion(
            self::enMySql() ? 'root' : 'postgres',
            self::enMySql() ? null : 'postgres',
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
        $this->anunciar();
    }

    /**
     * Dice una vez, en la salida de errores, el driver con el que entró la
     * conexión y la versión del servidor: `scripts/verificar.sh` exige que sea
     * el driver que pidió la corrida y anota la versión.
     */
    private function anunciar(): void
    {
        if (self::$anunciada) {
            return;
        }

        self::$anunciada = true;
        $servidor = DB::scalar(self::enMySql() ? 'select version()' : 'show server_version');
        fwrite(STDERR, sprintf("Base de las pruebas: driver %s · servidor %s\n", DB::connection()->getDriverName(), $servidor));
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

        return in_array($motor, ['pgsql', 'mysql', 'mariadb'], true)
            ? $motor
            : throw new RuntimeException('Estas pruebas corren con bin/probar-con-base.sh <pgsql|mysql|mariadb>.');
    }

    /**
     * El driver de Laravel de las conexiones: el del motor, y con MariaDB,
     * `mysql` o el que pida `PRUEBA_DB_DRIVER`.
     */
    protected static function driver(): string
    {
        $driver = (string) env('PRUEBA_DB_DRIVER') ?: (self::motor() === 'pgsql' ? 'pgsql' : 'mysql');
        $admitidos = self::enMariaDb() ? ['mysql', 'mariadb'] : [self::motor()];

        return in_array($driver, $admitidos, true)
            ? $driver
            : throw new RuntimeException('Con '.self::motor().' las pruebas entran con el driver '.implode(' o ', $admitidos).", no con «{$driver}».");
    }

    /** MySQL o MariaDB: los dos corren con la misma pieza de motor. */
    protected static function enMySql(): bool
    {
        return self::motor() !== 'pgsql';
    }

    protected static function enMariaDb(): bool
    {
        return self::motor() === 'mariadb';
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

    /**
     * La `audits` que crea owen-it, sin `hash`, con cuatro registros de antes,
     * huecos en sus `id` y columnas en NULL y vacías.
     */
    protected function auditsDeOwenItConHistoria(Connection $dueno): void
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

    /** La `activity_log` que crea spatie/laravel-activitylog, con un registro. */
    protected function activityLogDeSpatie(Connection $dueno): void
    {
        $dueno->getSchemaBuilder()->create('activity_log', function (Blueprint $tabla): void {
            $tabla->bigIncrements('id');
            $tabla->string('log_name')->nullable()->index();
            $tabla->text('description');
            $tabla->nullableMorphs('subject', 'subject');
            $tabla->nullableMorphs('causer', 'causer');
            $tabla->json('properties')->nullable();
            $tabla->timestamps();
        });
        $dueno->table('activity_log')->insert(['log_name' => 'default', 'description' => 'updated', 'created_at' => '2026-03-01 10:00:00']);
    }

    /** Permisos de la app sobre una tabla del anfitrión. En Postgres no hacen falta: la app es el dueño. */
    protected function darALaApp(string $permisos, string $tabla): void
    {
        if (self::enMySql()) {
            $this->raiz()->unprepared("GRANT {$permisos} ON ".self::BASE.".{$tabla} TO '".self::app()."'@'%'");
        }
    }
}
