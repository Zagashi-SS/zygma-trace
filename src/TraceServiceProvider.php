<?php

declare(strict_types=1);

namespace Zygma\Trace;

use Composer\InstalledVersions;
use Zygma\Trace\Console\Doctor;
use Zygma\Trace\Console\ReconcileHistory;
use Zygma\Trace\Console\SendChainHeads;
use Zygma\Trace\Console\ShowHistory;
use Zygma\Trace\Console\Survey;
use Zygma\Trace\Console\VerifyActivityChain;
use Zygma\Trace\Console\VerifyAuditChain;
use Zygma\Trace\Contracts\Trazable;
use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Engines\MySqlEngine;
use Zygma\Trace\Engines\PostgresEngine;
use Zygma\Trace\Enums\AccessActivity;
use Zygma\Trace\Http\Middleware\AssignTrace;
use Zygma\Trace\Listeners\RecordAuthActivity;
use Zygma\Trace\Listeners\RecordRoleChange;
use Zygma\Trace\Listeners\RecordTrazableFact;
use Zygma\Trace\Models\Activity;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\DatabaseServer;
use Zygma\Trace\Support\HostModels;
use Zygma\Trace\Support\RolePackage;
use Zygma\Trace\Support\Trace;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;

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

        $this->app->singleton(Engine::class, fn (): Engine => match ($driver = DatabaseServer::driver()) {
            'pgsql' => new PostgresEngine,
            // MariaDB es la misma pieza con el driver de Laravel que sea: con `mysql` el sabor solo se sabe al conectar.
            'mysql', 'mariadb' => new MySqlEngine,
            default => throw new RuntimeException("La trazabilidad corre en Postgres, en MySQL y en MariaDB, no en «{$driver}»."),
        });

        // Recuerda lo que alguien tenía entre las dos mitades de un mismo `sync`.
        $this->app->scoped(RecordRoleChange::class);

        $this->app->bind(HostModels::class, fn (): HostModels => HostModels::fromComposer($this->app->basePath()));
    }

    public function boot(): void
    {
        // Cada motor trae sus migraciones: se cargan y se publican las del
        // motor de la conexión de la actividad. MariaDB usa las de MySQL. En
        // cualquier otro, ninguna.
        $carpeta = match (DatabaseServer::driver()) {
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
            Survey::class,
            ShowHistory::class,
            ReconcileHistory::class,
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
            'Motor' => function (): string {
                $servidor = DatabaseServer::current();

                return $servidor === null ? 'sin conexión' : "{$servidor->name} · {$servidor->verdict}";
            },
        ]);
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

        // Sin spatie/laravel-permission nadie lanza estos cuatro, y `::class` no los carga.
        Event::listen(RoleAttachedEvent::class, [RecordRoleChange::class, 'handleRoleAttached']);
        Event::listen(RoleDetachedEvent::class, [RecordRoleChange::class, 'handleRoleDetached']);
        Event::listen(PermissionAttachedEvent::class, [RecordRoleChange::class, 'handlePermissionAttached']);
        Event::listen(PermissionDetachedEvent::class, [RecordRoleChange::class, 'handlePermissionDetached']);

        // Corre en cada consulta: solo donde hay roles que mirar.
        if (RolePackage::isUsed()) {
            Event::listen(QueryExecuted::class, [RecordRoleChange::class, 'handleQueryExecuted']);
        }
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
