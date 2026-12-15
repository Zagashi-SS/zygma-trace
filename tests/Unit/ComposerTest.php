<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * `composer.json` declara lo que el código del paquete usa: quien lo instala
 * no debe enterarse de lo que falta cuando algo truena.
 */
class ComposerTest extends TestCase
{
    public function test_declara_cada_pieza_de_laravel_y_cada_extension_que_usa(): void
    {
        $raiz = dirname(__DIR__, 2);
        $requiere = array_keys(json_decode((string) file_get_contents($raiz.'/composer.json'), true)['require']);
        $codigo = '';

        foreach (['src', 'config', 'database'] as $carpeta) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz.'/'.$carpeta, RecursiveDirectoryIterator::SKIP_DOTS)) as $archivo) {
                $codigo .= file_get_contents($archivo->getPathname());
            }
        }

        preg_match_all('/Illuminate\\\\(\w+)\\\\/', $codigo, $piezas);
        $this->assertContains('Foundation', $piezas[1], 'La prueba no está leyendo el código.');

        // `laravel/framework` trae todas las piezas; `Illuminate\Foundation` solo existe ahí.
        foreach (array_unique($piezas[1]) as $pieza) {
            $this->assertTrue(
                in_array('laravel/framework', $requiere, true) || in_array('illuminate/'.strtolower($pieza), $requiere, true),
                "El código usa Illuminate\\{$pieza} y composer.json no lo declara.",
            );
        }

        // `illuminate/database` exigía PDO; `laravel/framework` solo lo sugiere.
        if (preg_match('/PDOException|getPdo\(/', $codigo) === 1) {
            $this->assertContains('ext-pdo', $requiere, 'El código usa PDO y composer.json no declara ext-pdo.');
        }

        if (preg_match('/\bposix_\w+\(/', $codigo) === 1) {
            $this->assertContains('ext-posix', $requiere, 'El código llama a funciones posix_* y composer.json no declara ext-posix.');
        }
    }

    /**
     * Lo que el código solo usa dentro de las pruebas del sistema no va en
     * `require`, porque en producción no se instala: se sugiere, y el paquete
     * lo instala para sus propias pruebas.
     */
    public function test_sugiere_lo_que_el_codigo_solo_usa_en_las_pruebas_del_sistema(): void
    {
        $raiz = dirname(__DIR__, 2);
        $composer = json_decode((string) file_get_contents($raiz.'/composer.json'), true);
        $codigo = '';

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz.'/src', RecursiveDirectoryIterator::SKIP_DOTS)) as $archivo) {
            $codigo .= file_get_contents($archivo->getPathname());
        }

        $usos = [
            'fakerphp/faker' => '/\bfake\(\)/',
            'phpunit/phpunit' => '/\bPHPUnit\\\\/',
        ];

        foreach ($usos as $paquete => $uso) {
            $this->assertSame(1, preg_match($uso, $codigo), "La prueba no está leyendo el código: nada usa {$paquete}.");
            $this->assertArrayHasKey($paquete, $composer['suggest'] ?? [], "El código usa {$paquete} en las pruebas del sistema y composer.json no lo sugiere.");
            $this->assertArrayHasKey($paquete, $composer['require-dev'], "Las pruebas del paquete usan {$paquete} y composer.json no lo declara en require-dev.");
            $this->assertArrayNotHasKey($paquete, $composer['require'], "{$paquete} no se instala en producción: no va en require.");
        }
    }
}
