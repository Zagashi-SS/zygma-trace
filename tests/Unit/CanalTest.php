<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Zygma\Trace\ActivityRecorder;
use Zygma\Trace\Enums\AccessActivity;
use Zygma\Trace\Jobs\RecordActivity;
use Zygma\Trace\Support\Channel;
use Zygma\Trace\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

/** Por dónde entró lo que está corriendo y, en la consola, quién lo corrió. */
class CanalTest extends TestCase
{
    /** @var list<string> */
    private array $argvOriginal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->argvOriginal = $_SERVER['argv'];
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'] = $this->argvOriginal;
        putenv('CLAUDECODE');

        parent::tearDown();
    }

    public function test_el_canal_de_un_comando_sale_de_su_nombre(): void
    {
        $casos = [
            'tinker' => 'cli:tinker',
            'audits:verify' => 'cli:audits:verify',
            'queue:work' => 'worker',
            'queue:listen' => 'worker',
            'horizon:work' => 'worker',
            'mcp:start' => 'mcp',
            'migrate:fresh' => 'cli:migrate:fresh',
            'app.importar-contactos_2' => 'cli:app.importar-contactos_2',
        ];

        foreach ($casos as $comando => $canal) {
            $_SERVER['argv'] = ['artisan', $comando];

            $this->assertSame($canal, Channel::current(), $comando);
        }

        $_SERVER['argv'] = ['artisan'];
        $this->assertSame('cli', Channel::current());
    }

    /** Lo que no parece el nombre de un comando no se sella: puede ser una opción con un secreto. */
    public function test_un_argumento_que_no_es_un_comando_deja_el_canal_en_cli(): void
    {
        foreach (['--token=abc', '--env=production', '-v', 'tinker extra', "tinker\n", 'contactos:importar=x', '/tmp/archivo'] as $argumento) {
            $_SERVER['argv'] = ['artisan', $argumento];

            $this->assertSame('cli', Channel::current(), $argumento);
        }
    }

    public function test_una_peticion_por_la_web_y_por_el_mcp_lleva_su_canal_y_no_tiene_operador(): void
    {
        $canal = fn (): string => Channel::current().'|'.json_encode(Channel::operator());
        Route::get('/_prueba/canal', $canal);
        Route::get('/mcp/_prueba/canal', $canal);

        $this->get('/_prueba/canal')->assertContent('web|[]');
        $this->get('/mcp/_prueba/canal')->assertContent('mcp|[]');
    }

    public function test_el_anfitrion_le_da_su_canal_a_sus_rutas_y_el_mcp_sigue_siendo_mcp(): void
    {
        config(['activity.channels' => ['api/*' => 'app']]);
        $this->rutas('/api/v1/x', '/mcp/_prueba/canal', '/_prueba/canal');

        $this->get('/api/v1/x')->assertContent('app');
        $this->get('/mcp/_prueba/canal')->assertContent('mcp');
        $this->get('/_prueba/canal')->assertContent('web');
    }

    public function test_gana_la_primera_ruta_del_mapa_que_coincide(): void
    {
        $this->rutas('/api/v1/webhooks/pago', '/api/v1/x');

        config(['activity.channels' => ['api/v1/webhooks/*' => 'webhook', 'api/*' => 'app']]);
        $this->get('/api/v1/webhooks/pago')->assertContent('webhook');
        $this->get('/api/v1/x')->assertContent('app');

        config(['activity.channels' => ['api/*' => 'app', 'api/v1/webhooks/*' => 'webhook']]);
        $this->get('/api/v1/webhooks/pago')->assertContent('app');
    }

    /** `Request::is()` compara sin la barra inicial: el mapa la acepta igual. */
    public function test_una_ruta_del_mapa_con_barra_inicial_coincide_igual(): void
    {
        config(['activity.channels' => ['/api/*' => 'app', '/mcp/*' => 'agente']]);
        $this->rutas('/api/v1/x', '/mcp/_prueba/canal');

        $this->get('/api/v1/x')->assertContent('app');
        $this->get('/mcp/_prueba/canal')->assertContent('agente');
    }

    /** La raíz es la única ruta que se compara con su barra: `Request::is()` la llama `/`. */
    public function test_la_raiz_del_mapa_coincide_con_la_ruta_raiz_y_con_ninguna_otra(): void
    {
        config(['activity.channels' => ['/' => 'inicio']]);
        $this->rutas('/', '/panel');

        $this->get('/')->assertContent('inicio');
        $this->get('/panel')->assertContent('web');
    }

    /** `api/*` no cubre `/api`: la ruta exacta va aparte. */
    public function test_api_con_asterisco_no_cubre_la_ruta_api_exacta(): void
    {
        $this->rutas('/api');

        config(['activity.channels' => ['api/*' => 'app']]);
        $this->get('/api')->assertContent('web');

        config(['activity.channels' => ['api' => 'app', 'api/*' => 'app']]);
        $this->get('/api')->assertContent('app');
    }

    /**
     * Un hecho anotado desde un job con la petición que lo provocó lleva el
     * canal de esa petición, como lleva su IP y su agente; sin ella, el del
     * proceso que lo anota.
     */
    public function test_un_hecho_anotado_con_su_peticion_lleva_el_canal_de_esa_peticion(): void
    {
        Queue::fake();
        config(['activity.enabled' => true, 'activity.channels' => ['api/*' => 'app']]);
        $_SERVER['argv'] = ['artisan', 'queue:work'];

        app(ActivityRecorder::class)->record(AccessActivity::Logout, null, peticion: Request::create('/api/v1/salir', 'POST'));
        app(ActivityRecorder::class)->record(AccessActivity::Logout, null, peticion: Request::create('/mcp/herramienta', 'POST'));
        app(ActivityRecorder::class)->record(AccessActivity::Logout, null, peticion: Request::create('/panel', 'GET'));
        app(ActivityRecorder::class)->record(AccessActivity::Logout, null);

        $canales = [];
        Queue::assertPushed(RecordActivity::class, function (RecordActivity $trabajo) use (&$canales): bool {
            $canales[] = $trabajo->attributes['context']['canal'] ?? null;

            return true;
        });
        $this->assertSame(['app', 'mcp', 'web', 'worker'], $canales);
    }

    public function test_el_anfitrion_puede_darle_otro_canal_al_mcp(): void
    {
        config(['activity.channels' => ['mcp/*' => 'agente']]);
        $this->rutas('/mcp/_prueba/canal');

        $this->get('/mcp/_prueba/canal')->assertContent('agente');
    }

    public function test_fuera_de_una_peticion_el_mapa_no_cuenta(): void
    {
        config(['activity.channels' => ['*' => 'app']]);

        $_SERVER['argv'] = ['artisan', 'tinker'];
        $this->assertSame('cli:tinker', Channel::current());
        $_SERVER['argv'] = ['artisan', 'queue:work'];
        $this->assertSame('worker', Channel::current());
        $_SERVER['argv'] = ['artisan'];
        $this->assertSame('cli', Channel::current());
    }

    public function test_en_la_consola_dice_quien_corrio_el_comando(): void
    {
        putenv('CLAUDECODE');
        $persona = Channel::operator();

        // El usuario del sistema y si hay terminal dependen de dónde corra la prueba: basta que vengan.
        $this->assertSame(['usuario-so', 'terminal'], array_keys($persona));
        $this->assertNotSame('', $persona['usuario-so']);
        $this->assertContains($persona['terminal'], ['si', 'no']);

        putenv('CLAUDECODE=1');
        $this->assertSame($persona + ['agente' => 'claude-code'], Channel::operator());
    }

    public function test_el_anfitrion_elige_que_se_anota_de_quien_corrio_el_comando(): void
    {
        putenv('CLAUDECODE=1');

        config(['activity.operator' => ['terminal']]);
        $this->assertSame(['terminal'], array_keys(Channel::operator()));

        config(['activity.operator' => []]);
        $this->assertSame([], Channel::operator());

        // Una config publicada antes de la clave la toma completa.
        config(['activity.operator' => null]);
        $this->assertSame(['usuario-so', 'terminal', 'agente'], array_keys(Channel::operator()));
    }

    /** Rutas que contestan con el canal de la petición. */
    private function rutas(string ...$rutas): void
    {
        foreach ($rutas as $ruta) {
            Route::get($ruta, fn (): string => Channel::current());
        }
    }
}
