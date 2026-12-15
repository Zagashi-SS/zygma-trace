<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Zygma\Trace\ChainRegistry;
use Zygma\Trace\Models\Activity;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Tests\Support\Consentimiento;
use Zygma\Trace\Tests\Support\HechoDePrueba;
use Zygma\Trace\Tests\TestCase;
use InvalidArgumentException;

/** Qué cadenas conoce el paquete: las dos suyas y las que suma el anfitrión. */
class ChainRegistryTest extends TestCase
{
    public function test_el_paquete_registra_la_auditoria_y_la_actividad_por_el_nombre_de_su_tabla(): void
    {
        $this->assertSame(['audits' => Audit::class, 'activity_log' => Activity::class], ChainRegistry::all());
    }

    public function test_el_anfitrion_suma_la_suya_y_repetirla_no_la_duplica(): void
    {
        ChainRegistry::register(Consentimiento::class);
        ChainRegistry::register(Consentimiento::class);

        $this->assertSame(
            ['audits' => Audit::class, 'activity_log' => Activity::class, 'consents' => Consentimiento::class],
            ChainRegistry::all(),
        );
    }

    public function test_un_modelo_que_no_encadena_falla_al_registrarlo(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(HechoDePrueba::class.' no usa ChainsItsHash');

        ChainRegistry::register(HechoDePrueba::class);
    }
}
