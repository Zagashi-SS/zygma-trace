<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests;

use Zygma\Trace\TraceServiceProvider;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * La base de las pruebas propias del paquete, que son solo unitarias.
 *
 * Testbench arranca un Laravel de juguete y este archivo le registra el
 * provider. Lo que solo existe con una aplicación y una base de verdad
 * alrededor se prueba instalando el paquete en un anfitrión limpio, con
 * `bin/probar-instalacion.sh`.
 */
abstract class TestCase extends Orchestra
{
    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [TraceServiceProvider::class];
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        // Las peticiones de prueba pasan por el grupo `web`, que cifra sus cookies.
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }
}
