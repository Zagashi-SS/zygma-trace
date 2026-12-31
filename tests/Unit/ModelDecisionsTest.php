<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Zygma\Trace\ActivityCatalog;
use Zygma\Trace\ChainRegistry;
use Zygma\Trace\Models\Activity;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\ModelDecisions;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Base;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Huerfano;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Nota;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Pedido;
use Zygma\Trace\Tests\Support\Cliente;
use Zygma\Trace\Tests\Support\Colaborador;
use Zygma\Trace\Tests\Support\Consentimiento;
use Zygma\Trace\Tests\Support\Usuario;
use Zygma\Trace\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Traits\HasPermissions;

/** Qué se decidió de cada modelo del anfitrión, y de cuáles nadie ha dicho nada. */
class ModelDecisionsTest extends TestCase
{
    public function test_un_modelo_sin_registrar_esta_pendiente_hasta_que_se_excluye_con_su_motivo(): void
    {
        $antes = ModelDecisions::of([new Nota, new Pedido]);
        ActivityCatalog::exclude([Nota::class => 'Es un borrador: se borra al enviarla.']);
        $despues = ModelDecisions::of([new Nota, new Pedido]);

        $this->assertSame([[Pedido::class], [], [Nota::class]], [$antes->recorded, $antes->excluded, $antes->pending]);
        $this->assertSame([[Pedido::class], [Nota::class => 'Es un borrador: se borra al enviarla.'], []], [$despues->recorded, $despues->excluded, $despues->pending]);
    }

    /** Excluir la clase de la que heredan otros no decide por ellos: el siguiente que nazca quedaría fuera sin que nadie lo diga. */
    public function test_la_exclusion_no_se_hereda(): void
    {
        ActivityCatalog::exclude([Base::class => 'Nadie la guarda.']);

        $this->assertSame([Nota::class], ModelDecisions::of([new Nota])->pending);
    }

    /** Excluir no apaga owen-it. Quien lo crea piensa que un dato no se guarda, y se guarda. */
    public function test_un_modelo_que_se_registra_y_esta_excluido_se_contradice(): void
    {
        ActivityCatalog::exclude([Pedido::class => 'Trae datos de salud.']);

        $modelos = ModelDecisions::of([new Pedido]);

        $this->assertSame([[Pedido::class], [], [Pedido::class]], [$modelos->recorded, $modelos->excluded, $modelos->contradicted]);
    }

    /**
     * Un hijo hereda el contrato de su padre y puede apagar la auditoría. No deja ni una fila: cuenta como el que nunca
     * la tuvo, y excluirlo no lo contradice.
     */
    public function test_un_modelo_con_la_auditoria_apagada_no_cuenta_como_registrado(): void
    {
        $apagado = new class extends Cliente
        {
            public static $auditingDisabled = true;
        };
        $sinEventos = new class extends Cliente
        {
            /** @var list<string> */
            protected $auditEvents = [];
        };

        $antes = ModelDecisions::of([$apagado, $sinEventos, new Cliente]);
        ActivityCatalog::exclude([$apagado::class => 'Es temporal.', $sinEventos::class => 'Es temporal.']);
        $despues = ModelDecisions::of([$apagado, $sinEventos, new Cliente]);

        $this->assertSame([[Cliente::class], [$apagado::class, $sinEventos::class]], [$antes->recorded, $antes->pending]);
        $this->assertSame([[], []], [$despues->pending, $despues->contradicted]);
        $this->assertCount(2, $despues->excluded);
    }

    public function test_una_clase_que_no_carga_no_se_da_por_decidida(): void
    {
        $antes = ModelDecisions::of([], [Huerfano::class]);
        ActivityCatalog::exclude([Huerfano::class => 'No es un modelo: su paquete ya no está.']);

        $this->assertSame([Huerfano::class], $antes->unreadable);
        $this->assertSame([], ModelDecisions::of([], [Huerfano::class])->unreadable);
    }

    /** El autor va en cada fila, y un cambio de rol se registra a nombre de quien lo recibe aunque nadie lo audite. */
    public function test_un_modelo_excluido_necesita_alias_si_otra_fila_lo_nombra(): void
    {
        $rol = new class extends Model
        {
            use HasPermissions;
        };
        ActivityCatalog::exclude([
            Nota::class => 'Es un borrador.',
            Usuario::class => 'Lo administra otro sistema.',
            Colaborador::class => 'Lo administra otro sistema.',
            $rol::class => 'Sus permisos ya se registran.',
        ]);

        $modelos = ModelDecisions::of([new Nota, new Usuario, new Colaborador, $rol]);

        $this->assertCount(4, $modelos->excluded);
        $this->assertSame([Usuario::class, Colaborador::class, $rol::class], $modelos->withoutAlias);
    }

    /** Su nombre ya no depende de la carpeta. */
    public function test_un_modelo_que_dice_como_se_llama_no_necesita_alias(): void
    {
        $conNombre = new class extends Cliente
        {
            public function getMorphClass(): string
            {
                return 'cliente';
            }
        };

        $this->assertSame([Cliente::class], ModelDecisions::of([$conNombre, new Cliente])->withoutAlias);
    }

    /** El anfitrión puede extender el registro o encadenar otra tabla: eso es la historia, no algo que registrar. */
    public function test_las_tablas_del_registro_no_piden_decision(): void
    {
        ChainRegistry::register(Consentimiento::class);

        $modelos = ModelDecisions::of([new class extends Audit {}, new class extends Activity {}, new Consentimiento]);

        $this->assertSame([[], [], []], [$modelos->recorded, $modelos->excluded, $modelos->pending]);
    }
}
