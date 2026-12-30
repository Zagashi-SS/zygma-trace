<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;

/** La base de las pruebas que leen la historia de un registro: la tabla de `Ficha` y el paso del tiempo. */
abstract class HistoriaTestCase extends AnfitrionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->comoDueno(fn (Connection $dueno) => $dueno->getSchemaBuilder()->create('fichas', function (Blueprint $tabla): void {
            $tabla->id();
            $tabla->string('folio')->nullable();
            $tabla->decimal('precio', 10, 2)->nullable();
            $tabla->decimal('suelto', 10, 2)->nullable();
            $tabla->boolean('activo')->nullable();
            $tabla->boolean('marcado')->nullable();
            $tabla->integer('piezas')->nullable();
            $tabla->double('medida')->nullable();
            $tabla->date('nacimiento')->nullable();
            $tabla->dateTime('publicado')->nullable();
            $tabla->timestampTz('avisado')->nullable();
            $tabla->json('datos')->nullable();
            $tabla->string('nota')->nullable();
            $tabla->string('plan')->default('basico');
            $tabla->integer('visitas')->default(0);
            $tabla->string('interno')->nullable();
            $tabla->string('token')->nullable();
            $tabla->string('clave')->nullable();
            $tabla->text('cifrado')->nullable();
            $tabla->timestamps();
            $tabla->softDeletes();
        }));
        $this->darALaApp('SELECT, INSERT, UPDATE, DELETE', 'fichas');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Valores que la base devuelve escritos de otra manera: `10` como `10.00`,
     * una fecha con hora como solo fecha, el JSON con las claves en otro orden.
     *
     * @return array<string, mixed>
     */
    protected function valoresQueLaBaseReescribe(): array
    {
        return [
            'folio' => 555,
            'precio' => 10,
            'suelto' => 7.5,
            'activo' => true,
            'marcado' => true,
            'piezas' => '12',
            'medida' => 0.1 + 0.2,
            'nacimiento' => '1990-05-04 15:30:00',
            'publicado' => CarbonImmutable::parse('2026-11-01 01:30:00.654321'),
            'avisado' => '2026-11-01 01:30:00',
            'datos' => ['zona' => 'Mérida/Centro', 'b' => 1.0, 'a' => ['y' => 2, 'x' => [3, 1]]],
            'nota' => '',
        ];
    }

    /** Lo que sigue pasa en esta fecha, en la zona de la app. */
    protected function el(string $fecha): void
    {
        Carbon::setTestNow(CarbonImmutable::parse($fecha));
    }
}
