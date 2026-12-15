<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\SecretRedactor;
use Zygma\Trace\Support\Trace;
use Zygma\Trace\Tests\Support\Cliente;
use Illuminate\Support\Facades\Context;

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
}
