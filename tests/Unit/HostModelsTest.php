<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Zygma\Trace\Support\HostModels;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Huerfano;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Nota;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Pedido;
use Zygma\Trace\Tests\TestCase;

/** Los modelos que el paquete encuentra en el código del anfitrión, sin que nadie los declare. */
class HostModelsTest extends TestCase
{
    private const string ESPACIO = 'Zygma\\Trace\\Tests\\Support\\Anfitrion\\';

    private const string CARPETA = __DIR__.'/../Support/Anfitrion';

    public function test_encuentra_los_modelos_y_deja_fuera_lo_que_no_lo_es(): void
    {
        $modelos = new HostModels([self::ESPACIO => [self::CARPETA]]);

        $this->assertSame([Nota::class, Pedido::class], $this->clases($modelos));
    }

    /** Tampoco cuenta la prueba que un módulo lleva dentro: en producción no carga ninguna, y taparían a la que importa. */
    public function test_dice_que_clases_no_pudo_cargar(): void
    {
        $modelos = new HostModels([self::ESPACIO => [self::CARPETA]]);
        $modelos->all();

        $this->assertSame([Huerfano::class], $modelos->unreadable);
    }

    /** El código propio es lo que el `composer.json` carga siempre: ni sus pruebas ni sus dependencias. */
    public function test_lee_las_carpetas_del_composer_json_del_anfitrion_sin_las_de_desarrollo(): void
    {
        $raiz = sys_get_temp_dir().'/anfitrion-'.bin2hex(random_bytes(4));
        mkdir($raiz);
        symlink((string) realpath(self::CARPETA), $raiz.'/app');
        file_put_contents($raiz.'/composer.json', (string) json_encode([
            'autoload' => ['psr-4' => [self::ESPACIO => 'app/', 'Nadie\\' => 'no-existe/']],
            'autoload-dev' => ['psr-4' => ['Tests\\' => 'tests/']],
        ]));

        try {
            $this->assertSame([Nota::class, Pedido::class], $this->clases(HostModels::fromComposer($raiz)));
            $this->assertSame([], HostModels::fromComposer($raiz.'/nada')->all());
        } finally {
            unlink($raiz.'/app');
            unlink($raiz.'/composer.json');
            rmdir($raiz);
        }
    }

    /** @return list<class-string> */
    private function clases(HostModels $modelos): array
    {
        return array_map(get_class(...), $modelos->all());
    }
}
