<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Zygma\Trace\Support\Channel;
use Zygma\Trace\Tests\TestCase;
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
            'mcp:start' => 'mcp',
        ];

        foreach ($casos as $comando => $canal) {
            $_SERVER['argv'] = ['artisan', $comando];

            $this->assertSame($canal, Channel::current(), $comando);
        }

        $_SERVER['argv'] = ['artisan'];
        $this->assertSame('cli', Channel::current());
    }

    public function test_una_peticion_por_la_web_y_por_el_mcp_lleva_su_canal_y_no_tiene_operador(): void
    {
        $canal = fn (): string => Channel::current().'|'.json_encode(Channel::operator());
        Route::get('/_prueba/canal', $canal);
        Route::get('/mcp/_prueba/canal', $canal);

        $this->get('/_prueba/canal')->assertContent('web|[]');
        $this->get('/mcp/_prueba/canal')->assertContent('mcp|[]');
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
}
