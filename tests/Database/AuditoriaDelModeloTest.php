<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\SecretRedactor;
use Zygma\Trace\Support\Trace;
use Zygma\Trace\Tests\Support\Cliente;
use Illuminate\Support\Facades\Context;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Lo que deja en `audits` un modelo auditado desde la consola, y lo que el
 * redactor hace con lo vacío. Lo demás de un modelo auditado (el borrado
 * definitivo, la auditoría que falla y el job) lo prueba la batería
 * (`BateriaDeAceptacionTest`).
 */
class AuditoriaDelModeloTest extends AnfitrionTestCase
{
    private const TRAZA = 'a1b2c3d4-0000-4000-8000-000000000581';

    /** @var list<string> */
    private array $argvOriginal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->argvOriginal = $_SERVER['argv'];
        $_SERVER['argv'] = ['artisan', 'tinker'];
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'] = $this->argvOriginal;

        parent::tearDown();
    }

    /** Sin eso, quien manda la petición decide si su cambio deja rastro. */
    #[TestWith(['largo'])]
    #[TestWith(['ilegible'])]
    public function test_lo_que_diga_el_navegador_no_impide_el_registro(string $caso): void
    {
        [$manda, $queda] = ['largo' => [str_repeat('ñ', 5000), str_repeat('ñ', 1023)], 'ilegible' => ["Navegador \xff\xfe 1", 'Navegador ?? 1']][$caso];
        request()->headers->set('User-Agent', $manda);

        Cliente::create(['nombre' => 'Pepe']);

        $this->assertSame($queda, Audit::query()->sole()->user_agent);
        $this->assertNull(Audit::verifyChain()['broken']);
    }

    public function test_crear_actualizar_eliminar_y_restaurar_dejan_una_fila_por_cambio(): void
    {
        Context::add(Trace::KEY, self::TRAZA);

        $cliente = Cliente::create(['nombre' => 'Pepe']);
        $cliente->update(['nombre' => 'José']);
        $cliente->delete();
        $cliente->restore();

        $filas = Audit::query()->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'deleted', 'restored'], $filas->pluck('event')->all());
        $this->assertSame('Pepe', $filas[0]->new_values['nombre']);
        $this->assertSame([['nombre' => 'Pepe'], ['nombre' => 'José']], [$filas[1]->old_values, $filas[1]->new_values]);
        $this->assertSame('José', $filas[2]->old_values['nombre']);
        $this->assertSame('José', $filas[3]->new_values['nombre']);

        foreach ($filas as $fila) {
            $tags = explode(',', (string) $fila->tags);

            $this->assertSame([$cliente->getMorphClass(), $cliente->id], [$fila->auditable_type, $fila->auditable_id]);
            $this->assertContains('canal:cli:tinker', $tags);
            $this->assertContains('traza:'.self::TRAZA, $tags);
            $this->assertCount(1, preg_grep('/^terminal:(si|no)$/', $tags) ?: []);
            $this->assertNotContains('borrado:definitivo', $tags);
        }

        $this->assertNull($filas[0]->previous_hash);
        foreach ([1, 2, 3] as $i) {
            $this->assertSame($filas[$i - 1]->hash, $filas[$i]->previous_hash);
        }
        $this->artisan('audits:verify')->assertSuccessful();
    }

    public function test_un_atributo_secreto_se_guarda_oculto(): void
    {
        $cliente = Cliente::create(['nombre' => 'Pepe', 'token' => 'abc123']);
        $cliente->update(['token' => 'xyz789']);

        [$alta, $cambio] = Audit::query()->orderBy('id')->get()->all();
        $this->assertSame('[oculto]', $alta->new_values['token']);
        $this->assertSame([['token' => '[oculto]'], ['token' => '[oculto]']], [$cambio->old_values, $cambio->new_values]);
        $this->assertStringNotContainsString('abc123', (string) json_encode([$alta->getAttributes(), $cambio->getAttributes()]));
        $this->assertStringNotContainsString('xyz789', (string) json_encode($cambio->getAttributes()));

        // Lo vacío se queda vacío: no se inventa un secreto donde no lo había.
        $this->assertSame(['', ''], [SecretRedactor::redact(null), SecretRedactor::redact('')]);
    }

    /**
     * `audit.threshold` de owen-it borra los registros que pasan del límite. La
     * base lo rechaza, y como el cambio va en la misma transacción, tampoco
     * queda: el modelo ya no se puede guardar. Por eso `activity:survey` y el
     * doctor lo dan por falla.
     */
    public function test_con_un_limite_de_historial_el_modelo_deja_de_poder_guardarse(): void
    {
        $cliente = Cliente::create(['nombre' => 'Pepe']);
        config(['audit.threshold' => 1]);

        $error = $this->error(fn () => $cliente->update(['nombre' => 'José']));

        $this->assertMatchesRegularExpression('/no se modifica|command denied/', (string) $error?->getMessage());
        $this->assertSame('Pepe', $cliente->fresh()?->nombre);
        $this->assertSame(1, Audit::query()->count());
    }
}
