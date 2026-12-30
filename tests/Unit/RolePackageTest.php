<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Zygma\Trace\Support\RolePackage;
use Zygma\Trace\Tests\TestCase;

/** Con qué versión y con qué config spatie/laravel-permission avisa cada cambio. */
class RolePackageTest extends TestCase
{
    public function test_una_version_que_quita_permisos_sin_avisar_no_sirve_aunque_tenga_los_eventos(): void
    {
        config(['permission.events_enabled' => true]);

        foreach (['6.25.0', '7.4.2', '8.1.0', 'v8.1.0'] as $vieja) {
            $this->assertStringContainsString("{$vieja} quita permisos sin avisar", (string) RolePackage::missing($vieja));
        }

        foreach (['8.2.0', '8.6.7', 'v9.0.0', 'dev-main'] as $buena) {
            $this->assertNull(RolePackage::missing($buena), $buena);
        }
    }

    public function test_con_los_eventos_apagados_dice_como_se_encienden(): void
    {
        foreach ([false, null] as $apagado) {
            config(['permission.events_enabled' => $apagado]);

            $this->assertStringContainsString('pon `events_enabled` en true', (string) RolePackage::missing('8.6.7'));
        }
    }
}
