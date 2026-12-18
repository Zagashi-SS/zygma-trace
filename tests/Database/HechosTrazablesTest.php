<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\Contracts\ActivityKind;
use Zygma\Trace\Contracts\Trazable;
use Zygma\Trace\Models\Activity;
use Zygma\Trace\Tests\Support\HechoDePrueba;
use Zygma\Trace\Tests\Support\Usuario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/** Un evento de dominio trazable deja su hecho sin que quien lo emite conozca la actividad. */
class HechosTrazablesTest extends AnfitrionTestCase
{
    /** @var list<string> */
    private array $argvOriginal;

    protected function setUp(): void
    {
        parent::setUp();

        // Fuera de una petición el canal sale del comando que corre.
        $this->argvOriginal = $_SERVER['argv'];
        $_SERVER['argv'] = ['artisan', 'contactos:importar'];
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'] = $this->argvOriginal;

        parent::tearDown();
    }

    public function test_un_evento_trazable_deja_su_hecho_con_su_actor_y_su_sujeto(): void
    {
        $oscar = $this->usuario();
        $ana = $this->usuario('Ana Prueba', 'ana@ejemplo.test');

        event($this->importacion($oscar->id, $ana));

        $hecho = Activity::sole();
        $this->assertSame(HechoDePrueba::ContactsImported, $hecho->event);
        $this->assertSame([$oscar->id, 'Oscar Prueba'], [$hecho->user_id, $hecho->user_name]);
        $this->assertSame([$ana->getMorphClass(), (string) $ana->id], [$hecho->subject_type, $hecho->subject_id]);
        // En Postgres `jsonb` reordena las claves: se compara sin orden.
        $this->assertEquals(['canal' => 'cli:contactos:importar', 'total' => 3], $hecho->context);
    }

    /** Lo que el evento dice de sí mismo le gana al canal: no se pierde en silencio. */
    public function test_un_evento_con_su_propio_canal_lo_conserva(): void
    {
        event($this->importacion(null, null, ['canal' => 'whatsapp']));

        $this->assertSame(['canal' => 'whatsapp'], Activity::sole()->context);
    }

    public function test_quien_se_dio_de_baja_sigue_siendo_quien_lo_hizo(): void
    {
        $oscar = $this->usuario();
        $oscar->delete();

        event($this->importacion($oscar->id, null));

        $this->assertSame([$oscar->id, 'Oscar Prueba'], [Activity::sole()->user_id, Activity::sole()->user_name]);
    }

    /** Una API con tokens cambia el guard de la petición por uno que no tiene proveedor de usuarios. */
    public function test_el_actor_no_depende_del_guard_por_el_que_entro_la_peticion(): void
    {
        $oscar = $this->usuario();
        Auth::viaRequest('fichas', fn (): null => null);
        config(['auth.guards.fichas' => ['driver' => 'fichas']]);
        Auth::shouldUse('fichas');

        event($this->importacion($oscar->id, null));

        $this->assertSame([$oscar->id, 'Oscar Prueba'], [Activity::sole()->user_id, Activity::sole()->user_name]);
    }

    /** Un hecho sin actor en una tabla que no se corrige se leería como «lo hizo el sistema». */
    public function test_un_proveedor_de_usuarios_que_no_existe_falla_en_vez_de_callar_al_actor(): void
    {
        $oscar = $this->usuario();
        config(['activity.actor.provider' => 'no_existe']);

        $error = $this->error(fn () => event($this->importacion($oscar->id, null)));

        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertStringContainsString('activity.actor.provider', $error->getMessage());
        $this->assertSame(0, Activity::query()->count());

        // Lo que hizo el sistema no busca a nadie.
        event($this->importacion(null, null));
        $this->assertSame(1, Activity::query()->count());
    }

    public function test_lo_que_hizo_el_sistema_no_tiene_actor(): void
    {
        event($this->importacion(null, null));

        $hecho = Activity::sole();
        $this->assertSame([null, null, null], [$hecho->user_id, $hecho->user_name, $hecho->subject_id]);
    }

    /** @param  array<string, mixed>  $contexto */
    private function importacion(?int $actor, ?Usuario $sujeto, array $contexto = ['total' => 3]): Trazable
    {
        return new class($actor, $sujeto, $contexto) implements Trazable
        {
            /** @param  array<string, mixed>  $contexto */
            public function __construct(private ?int $actor, private ?Usuario $sujeto, private array $contexto) {}

            public function activityKind(): ActivityKind
            {
                return HechoDePrueba::ContactsImported;
            }

            public function actorId(): ?int
            {
                return $this->actor;
            }

            public function activityContext(): array
            {
                return $this->contexto;
            }

            public function activitySubject(): ?Model
            {
                return $this->sujeto;
            }
        };
    }
}
