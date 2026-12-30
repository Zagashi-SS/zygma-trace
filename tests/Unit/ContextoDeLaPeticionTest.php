<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Zygma\Trace\Support\ActivityContext;
use Zygma\Trace\Tests\TestCase;
use Illuminate\Http\Request;

/** Lo que la petición dice de dónde y con qué se hizo una acción. */
class ContextoDeLaPeticionTest extends TestCase
{
    private const PROXY = '173.245.48.10';

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);

        parent::tearDown();
    }

    public function test_detras_de_un_proxy_de_confianza_guarda_la_ip_del_usuario_y_su_ubicacion(): void
    {
        Request::setTrustedProxies([self::PROXY], Request::HEADER_X_FORWARDED_FOR);

        $contexto = ActivityContext::fromRequest($this->peticion(self::PROXY));

        $this->assertSame('201.141.20.30', $contexto['ip']);
        $this->assertSame(['country' => 'MX', 'region' => 'Jalisco', 'city' => 'Guadalajara'], $contexto['context']);
    }

    /** Fuera de la red del proxy esas cabeceras las inventa cualquiera: no se creen. */
    public function test_fuera_de_un_proxy_de_confianza_no_se_creen_sus_cabeceras(): void
    {
        Request::setTrustedProxies([self::PROXY], Request::HEADER_X_FORWARDED_FOR);

        $contexto = ActivityContext::fromRequest($this->peticion('203.0.113.9'));

        $this->assertSame('203.0.113.9', $contexto['ip']);
        $this->assertSame([], $contexto['context']);
    }

    public function test_las_cabeceras_de_ubicacion_las_declara_el_anfitrion(): void
    {
        Request::setTrustedProxies([self::PROXY], Request::HEADER_X_FORWARDED_FOR);
        config(['activity.context.location_headers' => ['pais' => 'X-Pais', 'ciudad' => 'X-Ciudad']]);

        $contexto = ActivityContext::fromRequest($this->peticion(self::PROXY, ['HTTP_X_PAIS' => 'MX']));

        $this->assertSame(['pais' => 'MX'], $contexto['context']);
    }

    /** Las manda el cliente si el anfitrión confía en cualquier proxy: no entran sin tope a una tabla que no se borra. */
    public function test_cada_dato_de_la_ubicacion_se_recorta(): void
    {
        Request::setTrustedProxies([self::PROXY], Request::HEADER_X_FORWARDED_FOR);

        $contexto = ActivityContext::fromRequest($this->peticion(self::PROXY, ['HTTP_CF_IPCITY' => str_repeat('g', 5000)]));

        $this->assertSame(['country' => 'MX', 'region' => 'Jalisco', 'city' => str_repeat('g', 100)], $contexto['context']);
    }

    public function test_el_agente_se_recorta_y_sin_sesion_no_hay_llave(): void
    {
        $contexto = ActivityContext::fromRequest($this->peticion('203.0.113.9', ['HTTP_USER_AGENT' => str_repeat('a', 600)]));

        $this->assertSame(str_repeat('a', 500), $contexto['user_agent']);
        $this->assertNull($contexto['session_hash']);
    }

    /** Postgres y MySQL rechazan la fila entera, y el intento de entrar se quedaría sin rastro. */
    public function test_lo_que_no_es_utf8_no_impide_guardar_el_hecho(): void
    {
        Request::setTrustedProxies([self::PROXY], Request::HEADER_X_FORWARDED_FOR);

        $contexto = ActivityContext::fromRequest($this->peticion(self::PROXY, ['HTTP_USER_AGENT' => "Nav \xff", 'HTTP_CF_IPCITY' => "Le\xf3n"]));

        $this->assertSame(['Nav ?', 'Le?n'], [$contexto['user_agent'], $contexto['context']['city']]);
    }

    public function test_la_sesion_se_guarda_como_el_hash_de_su_llave(): void
    {
        $peticion = $this->peticion('203.0.113.9');
        $peticion->setLaravelSession($this->app->make('session.store'));
        $peticion->session()->put(ActivityContext::SESSION_KEY, 'llave-de-la-sesion');

        $this->assertSame(hash('sha256', 'llave-de-la-sesion'), ActivityContext::fromRequest($peticion)['session_hash']);
    }

    /** @param  array<string, string>  $servidor */
    private function peticion(string $desde, array $servidor = []): Request
    {
        return Request::create('/', 'GET', server: $servidor + [
            'REMOTE_ADDR' => $desde,
            'HTTP_X_FORWARDED_FOR' => '201.141.20.30',
            'HTTP_CF_IPCOUNTRY' => 'MX',
            'HTTP_CF_REGION' => 'Jalisco',
            'HTTP_CF_IPCITY' => 'Guadalajara',
        ]);
    }
}
