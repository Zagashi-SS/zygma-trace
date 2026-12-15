<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Zygma\Trace\Notifications\CabezasDeLaCadenaNotification;
use Zygma\Trace\Tests\TestCase;
use Illuminate\Notifications\AnonymousNotifiable;

class CabezasDeLaCadenaNotificationTest extends TestCase
{
    public function test_el_correo_dice_la_cabeza_de_cada_cadena_y_la_que_nadie_ha_verificado(): void
    {
        $this->travelTo('2026-12-14 03:10:00');

        $correo = (new CabezasDeLaCadenaNotification([
            'audits' => ['at' => '2026-12-14T03:05:00+00:00', 'id' => 41, 'hash' => 'abc123', 'filas' => 40],
            'consents' => null,
        ]))->toMail(new AnonymousNotifiable);

        $this->assertSame('Cabeza de las cadenas · 2026-12-14', $correo->subject);
        $this->assertSame([
            'audits · 2026-12-14T03:05:00+00:00 · 40 filas · registro 41 · abc123',
            'consents · sin verificar todavía',
        ], array_slice($correo->introLines, 1));
    }
}
