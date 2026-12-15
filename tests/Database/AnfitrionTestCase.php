<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\AuditTagsResolver;
use Zygma\Trace\Tests\Support\Usuario;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use OwenIt\Auditing\AuditingServiceProvider;

/**
 * La base de las pruebas que necesitan lo que pone un anfitrión alrededor del
 * paquete: sus usuarios, un modelo auditado, el acceso y la config de owen-it.
 *
 * Nada de aquí registra middleware ni escuchas: eso lo hace el paquete solo.
 */
abstract class AnfitrionTestCase extends DatabaseTestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), AuditingServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.providers.users.model', Usuario::class);
        $app['config']->set('activity.enabled', true);
    }

    protected function defineRoutes($router): void
    {
        $router->middleware('web')->post('/entrar', fn (Request $peticion): string => Auth::attempt($peticion->only('email', 'password')) ? 'dentro' : 'fuera');
        $router->middleware('web')->post('/salir', function (): string {
            Auth::logout();

            return 'fuera';
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Lo que el anfitrión declara en su `config/audit.php`: las dos clases
        // del paquete, y que los cambios hechos desde la consola se auditan.
        config([
            'audit.implementation' => Audit::class,
            'audit.resolvers.tags' => AuditTagsResolver::class,
            'audit.console' => true,
        ]);

        $this->comoDueno(function (Connection $dueno): void {
            $dueno->getSchemaBuilder()->create('usuarios', function (Blueprint $tabla): void {
                $tabla->id();
                $tabla->string('name');
                $tabla->string('email')->unique();
                $tabla->string('password');
                $tabla->rememberToken();
                $tabla->softDeletes();
            });
            $dueno->getSchemaBuilder()->create('clientes', function (Blueprint $tabla): void {
                $tabla->uuid('id')->primary();
                $tabla->string('nombre');
                $tabla->string('token')->nullable();
                $tabla->timestamps();
                $tabla->softDeletes();
            });
        });
        $this->darALaApp('SELECT, INSERT, UPDATE, DELETE', 'usuarios');
        $this->darALaApp('SELECT, INSERT, UPDATE, DELETE', 'clientes');
    }

    protected function usuario(string $nombre = 'Oscar Prueba', string $correo = 'oscar@ejemplo.test'): Usuario
    {
        return Usuario::create(['name' => $nombre, 'email' => $correo, 'password' => 'password']);
    }
}
