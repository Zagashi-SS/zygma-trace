<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Zygma\Trace\ActivityCatalog;
use Zygma\Trace\Contracts\DescribesAuditedState;
use Zygma\Trace\Enums\AccessActivity;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Tests\Support\HechoDePrueba;
use Zygma\Trace\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;

/** Lo que cada módulo le declara a la actividad, y lo que el paquete ya trae. */
class ActivityCatalogTest extends TestCase
{
    public function test_los_cuatro_casos_de_acceso_vienen_con_el_paquete_y_con_sus_valores_de_siempre(): void
    {
        $this->assertSame(
            ['login', 'logout', 'login_failed', 'password_reset'],
            array_column(AccessActivity::cases(), 'value'),
        );
        $this->assertSame(AccessActivity::LoginFailed, ActivityCatalog::find('login_failed'));
        $this->assertSame('Intento fallido', AccessActivity::LoginFailed->label());
    }

    public function test_junta_los_tipos_de_hecho_de_todos_los_modulos(): void
    {
        ActivityCatalog::kinds(HechoDePrueba::class);

        $this->assertSame([...AccessActivity::cases(), ...HechoDePrueba::cases()], ActivityCatalog::all());
    }

    public function test_cada_modulo_dice_como_se_nombran_sus_registros(): void
    {
        ActivityCatalog::subjects(['App\\Models\\Contact' => 'el contacto']);
        ActivityCatalog::subjects(['App\\Models\\Loan' => 'el préstamo']);

        $this->assertSame(
            ['App\\Models\\Contact' => 'el contacto', 'App\\Models\\Loan' => 'el préstamo'],
            ActivityCatalog::sujetos(),
        );
    }

    public function test_como_quedo_un_registro_lo_dice_el_primer_modulo_que_lo_reconoce(): void
    {
        $this->assertNull(ActivityCatalog::comoQuedo(new Audit));

        $this->app->bind('prueba.ajeno', fn (): DescribesAuditedState => $this->describe(null));
        $this->app->bind('prueba.suyo', fn (): DescribesAuditedState => $this->describe([['k' => 'Alias', 'v' => 'Pepe']]));
        ActivityCatalog::snapshot('prueba.ajeno');
        ActivityCatalog::snapshot('prueba.suyo');

        $this->assertSame([['k' => 'Alias', 'v' => 'Pepe']], ActivityCatalog::comoQuedo(new Audit));
    }

    public function test_los_componentes_que_anotan_intenciones_se_declaran_una_vez(): void
    {
        ActivityCatalog::intents('App\\Livewire\\Contactos');
        ActivityCatalog::intents('App\\Livewire\\Contactos');

        $this->assertSame(['App\\Livewire\\Contactos'], config('activity.intents.modulos'));
    }

    public function test_cada_modulo_excluye_sus_modelos_con_su_motivo(): void
    {
        ActivityCatalog::exclude(['App\\Models\\ContactImportRow' => 'Se borra al terminar la importación.']);
        ActivityCatalog::exclude(['App\\Models\\Setting' => 'Solo guarda la apariencia.']);

        $this->assertSame(
            ['App\\Models\\ContactImportRow' => 'Se borra al terminar la importación.', 'App\\Models\\Setting' => 'Solo guarda la apariencia.'],
            ActivityCatalog::excluidos(),
        );
    }

    /**
     * Sin el motivo no se distingue una decisión de un olvido, que es lo único que se quiere saber.
     *
     * @param  array<array-key, mixed>  $motivos
     */
    #[TestWith([['App\\Models\\Setting']])]
    #[TestWith([['App\\Models\\Setting' => '']])]
    #[TestWith([['App\\Models\\Setting' => "  \n"]])]
    #[TestWith([['App\\Models\\Setting' => null]])]
    public function test_una_exclusion_sin_motivo_no_se_acepta(array $motivos): void
    {
        try {
            ActivityCatalog::exclude(['App\\Models\\ContactImportRow' => 'Se borra al terminar.', ...$motivos]);
            $this->fail('Aceptó una exclusión sin motivo.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('App\\Models\\Setting', $error->getMessage());
        }

        $this->assertSame([], ActivityCatalog::excluidos());
    }

    /** @param  list<array<string, mixed>>|null  $filas */
    private function describe(?array $filas): DescribesAuditedState
    {
        return new class($filas) implements DescribesAuditedState
        {
            /** @param  list<array<string, mixed>>|null  $filas */
            public function __construct(private ?array $filas) {}

            public function filas(Audit $fila): ?array
            {
                return $this->filas;
            }
        };
    }
}
