<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Zygma\Trace\Support\Trace;
use Zygma\Trace\Tests\TestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Una traza por petición, job o comando une la actividad, la auditoría y los
 * logs de lo que provocó. El anfitrión no registra nada para tenerla.
 */
class TrazaTest extends TestCase
{
    private const HEREDADA = 'a1b2c3d4-0000-4000-8000-000000000581';

    /** Lo que vio el job o el comando de prueba, que corre fuera del alcance del test. */
    public static ?string $vista = null;

    protected function setUp(): void
    {
        parent::setUp();

        self::$vista = null;
    }

    public function test_cada_peticion_web_abre_su_traza_y_dos_peticiones_no_la_comparten(): void
    {
        Route::middleware('web')->get('/_prueba/traza', fn (): string => (string) Trace::current());

        $primera = (string) $this->get('/_prueba/traza')->assertOk()->getContent();
        $segunda = (string) $this->get('/_prueba/traza')->assertOk()->getContent();

        $this->assertTrue(Str::isUuid($primera) && Str::isUuid($segunda));
        $this->assertNotSame($primera, $segunda);
    }

    public function test_un_job_hereda_la_traza_de_quien_lo_despacho(): void
    {
        Context::add(Trace::KEY, self::HEREDADA);

        dispatch(fn () => TrazaTest::$vista = Trace::current());

        $this->assertSame(self::HEREDADA, self::$vista);
    }

    public function test_un_job_sin_traza_recibe_una_propia(): void
    {
        Context::flush();

        dispatch(fn () => TrazaTest::$vista = Trace::current());

        $this->assertTrue(Str::isUuid((string) self::$vista));
    }

    public function test_un_comando_de_consola_abre_su_traza_y_conserva_la_que_ya_habia(): void
    {
        // En las pruebas Laravel calla los eventos de consola: se encienden como en un `artisan` de verdad.
        $consola = $this->app->make(Kernel::class);
        $this->assertInstanceOf(ConsoleKernel::class, $consola);
        $consola->rerouteSymfonyCommandEvents();
        $consola->setArtisan(null);

        // Sin devolver nada: Laravel toma lo que devuelve el closure como código de salida.
        Artisan::command('prueba:traza', function (): void {
            TrazaTest::$vista = Trace::current();
        });

        $this->artisan('prueba:traza')->assertSuccessful();
        $this->assertTrue(Str::isUuid((string) self::$vista));

        Context::add(Trace::KEY, self::HEREDADA);
        $this->artisan('prueba:traza')->assertSuccessful();
        $this->assertSame(self::HEREDADA, self::$vista);
    }
}
