<?php

declare(strict_types=1);

namespace Zygma\Trace;

use Composer\InstalledVersions;
use Zygma\Trace\Console\Doctor;
use Zygma\Trace\Console\SendChainHeads;
use Zygma\Trace\Console\VerifyActivityChain;
use Zygma\Trace\Console\VerifyAuditChain;
use Zygma\Trace\Contracts\Trazable;
use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Engines\MySqlEngine;
use Zygma\Trace\Engines\PostgresEngine;
use Zygma\Trace\Enums\AccessActivity;
use Zygma\Trace\Http\Middleware\AssignTrace;
use Zygma\Trace\Listeners\RecordAuthActivity;
use Zygma\Trace\Listeners\RecordTrazableFact;
use Zygma\Trace\Models\Activity;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\Trace;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Throwable;

/**
 * El único punto de arranque del paquete.
 */
class TraceServiceProvider extends ServiceProvider
{
    /**
     * Los valores por defecto viven en el paquete: lo que el
     * `config/activity.php` del anfitrión no defina, sale de aquí.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/activity.php', 'activity');

        ChainRegistry::register(Audit::class, Activity::class);
        ActivityCatalog::kinds(AccessActivity::class);

        $this->app->singleton(Engine::class, fn (): Engine => match ($driver = $this->driver()) {
            'pgsql' => new PostgresEngine,
            // MariaDB es la misma pieza con el driver de Laravel que sea: con `mysql` el sabor solo se sabe al conectar.
            'mysql', 'mariadb' => new MySqlEngine,
            default => throw new RuntimeException("La trazabilidad corre en Postgres, en MySQL y en MariaDB, no en «{$driver}»."),
        });
    }

    /** El driver de la conexión de la actividad, leído de la config: no abre la conexión. */
    private function driver(): string
    {
        // `?:` y no `??`: una variable sin valor en el `.env` llega como cadena vacía.
        $conexion = config('activity.connection') ?: config('database.default');

        return (string) config("database.connections.{$conexion}.driver");
    }

    public function boot(): void
    {
        // Cada motor trae sus migraciones: se cargan y se publican las del
        // motor de la conexión de la actividad. MariaDB usa las de MySQL. En
        // cualquier otro, ninguna.
        $carpeta = match ($this->driver()) {
            'pgsql' => 'pgsql',
            'mysql', 'mariadb' => 'mysql',
            default => null,
        };

        if ($carpeta !== null) {
            $migraciones = __DIR__.'/../database/migrations/'.$carpeta;

            $this->loadMigrationsFrom($migraciones);
            $this->publishes([$migraciones => database_path('migrations')], 'activity-migrations');
        }

        $this->publishes([
            __DIR__.'/../config/activity.php' => config_path('activity.php'),
        ], 'activity-config');

        // Sin condicionarlos a la consola: un anfitrión puede correrlos
        // también desde una petición, con `Artisan::call()`.
        $this->commands([
            VerifyAuditChain::class,
            VerifyActivityChain::class,
            SendChainHeads::class,
            Doctor::class,
        ]);

        $this->abrirLaTraza();
        $this->escuchar();
        $this->acercaDe();
    }

    /**
     * La sección del paquete en `php artisan about`: su versión y el servidor
     * de la conexión de la actividad, con si el paquete lo acepta. El servidor
     * se consulta solo si la sección se muestra. Si la protección está puesta
     * no se dice aquí: en MySQL y en MariaDB la cuenta de la app no siempre ve
     * los disparadores, y eso lo revisa `activity:doctor --owner`.
     */
    private function acercaDe(): void
    {
        AboutCommand::add('ZygmaTrace', fn (): array => [
            'Versión' => InstalledVersions::isInstalled('zygma/trace')
                ? (string) InstalledVersions::getPrettyVersion('zygma/trace')
                : 'desconocida',
            'Motor' => fn (): string => $this->servidor(),
        ]);
    }

    /** El servidor de la conexión de la actividad y si el paquete lo acepta, como lo dice el doctor. */
    private function servidor(): string
    {
        $driver = $this->driver();

        if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
            return ($driver ?: 'sin driver').' · no soportado';
        }

        try {
            $conexion = DB::connection(config('activity.connection') ?: null);
            $version = $driver === 'pgsql'
                ? (string) $conexion->selectOne('show server_version')->server_version
                : (string) $conexion->selectOne('select version() as version')->version;
        } catch (Throwable) {
            return 'sin conexión';
        }

        [$nombre, $acepta] = match (true) {
            $driver === 'pgsql' => ['Postgres', PostgresEngine::accepts($version)],
            str_contains(strtolower($version), 'mariadb') => ['MariaDB', MySqlEngine::accepts($version)],
            default => ['MySQL', MySqlEngine::accepts($version)],
        };

        return "{$nombre} {$version} · ".($acepta ? 'aceptado' : 'no aceptado');
    }

    /**
     * Laravel descubre las escuchas de una app por su carpeta; las de un
     * paquete se registran aquí, una por evento.
     */
    private function escuchar(): void
    {
        Event::listen(Trazable::class, RecordTrazableFact::class);
        Event::listen(Login::class, [RecordAuthActivity::class, 'handleLogin']);
        Event::listen(Logout::class, [RecordAuthActivity::class, 'handleLogout']);
        Event::listen(Failed::class, [RecordAuthActivity::class, 'handleFailed']);
        Event::listen(PasswordReset::class, [RecordAuthActivity::class, 'handlePasswordReset']);
    }

    /**
     * La web abre su traza al frente del grupo `web`, para que todo lo de
     * después la lleve. Un job hereda la de quien lo despachó y un comando
     * abre la suya.
     */
    private function abrirLaTraza(): void
    {
        $kernel = $this->app->make(HttpKernel::class);

        if ($kernel instanceof Kernel) {
            $kernel->prependMiddlewareToGroup('web', AssignTrace::class);
        }

        Context::hydrated(fn (): null => Trace::ensure());
        Event::listen(CommandStarting::class, fn (): null => Trace::ensure());
    }
}
