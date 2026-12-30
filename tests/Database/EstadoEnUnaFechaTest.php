<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Carbon\CarbonImmutable;
use Zygma\Trace\History\Certainty;
use Zygma\Trace\History\Existence;
use Zygma\Trace\History\FieldState;
use Zygma\Trace\History\RecordHistory;
use Zygma\Trace\History\StateAt;
use Zygma\Trace\History\UnknownReason;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Tests\Support\Ficha;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Cómo estaba un registro en una fecha, separando lo que dice una fila, lo que se deduce y lo que no se sabe. */
class EstadoEnUnaFechaTest extends HistoriaTestCase
{
    private string $zona;

    protected function setUp(): void
    {
        parent::setUp();

        $this->zona = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zona);

        parent::tearDown();
    }

    public function test_dice_lo_que_valia_cada_campo_en_esa_fecha(): void
    {
        $ficha = $this->fichaConDosCambios();
        $historial = RecordHistory::of($ficha);

        $estado = $historial->at('2026-12-02 00:00');
        $this->assertSame(Existence::Yes, $estado->existed);
        $this->assertSame('2026-12-01 09:00:00', $estado->recordedSince?->toDateTimeString());
        $this->assertSame('created', $estado->lastEntry?->event);
        $this->assertEstado($estado, 'nota', Certainty::Recorded, 'uno');
        $this->assertEstado($estado, 'folio', Certainty::Recorded, 'A-1');
        // El alta no lo menciona y ninguna otra fila tampoco: no se rellena con lo que vale hoy.
        $this->assertEstado($estado, 'plan', Certainty::Unknown, null, UnknownReason::Unrecorded);

        $this->assertEstado($historial->at('2026-12-03 09:00:00'), 'nota', Certainty::Recorded, 'dos');
        $this->assertEstado($historial->at('2026-12-06'), 'nota', Certainty::Recorded, 'tres');
    }

    public function test_antes_del_alta_no_existia(): void
    {
        $estado = RecordHistory::of($this->fichaConDosCambios())->at('2026-12-01 08:59:59');

        $this->assertSame(Existence::No, $estado->existed);
        $this->assertNull($estado->lastEntry);
        $this->assertSame([], $estado->fields);
    }

    /** Lo guardado tiene precisión de un segundo: ese segundo cuenta como ya pasado. */
    public function test_lo_que_se_escribio_en_ese_mismo_segundo_ya_cuenta(): void
    {
        $historial = RecordHistory::of($this->fichaConDosCambios());

        $this->assertEstado($historial->at('2026-12-03 08:59:59'), 'nota', Certainty::Recorded, 'uno');
        $this->assertEstado($historial->at('2026-12-03 09:00:00'), 'nota', Certainty::Recorded, 'dos');
    }

    /** Un sistema que empezó a registrar tarde: el registro ya estaba, y su primera fila es un cambio. */
    public function test_sin_fila_de_alta_se_deduce_del_primer_cambio_y_no_se_afirma_que_existia(): void
    {
        $id = DB::table('fichas')->insertGetId(['folio' => 'V-1', 'nota' => 'vieja', 'token' => 'abc']);
        $this->el('2026-12-05 09:00:00');
        Ficha::query()->findOrFail($id)->update(['nota' => 'nueva', 'interno' => 'x', 'piezas' => 3]);
        $this->el('2026-12-09 09:00:00');

        $antes = RecordHistory::for(Ficha::class, $id)->at('2026-12-01');
        $this->assertSame(Existence::Unknown, $antes->existed, 'Nada dice desde cuándo existía.');
        $this->assertSame('2026-12-05 09:00:00', $antes->recordedSince?->toDateTimeString());
        $this->assertEstado($antes, 'nota', Certainty::Inferred, 'vieja');
        $this->assertEstado($antes, 'piezas', Certainty::Unknown, null, UnknownReason::Unrecorded);
        $this->assertEstado($antes, 'folio', Certainty::Unknown, null, UnknownReason::Unrecorded);
        $this->assertEstado($antes, 'interno', Certainty::Unknown, null, UnknownReason::Withheld);

        $despues = RecordHistory::for(Ficha::class, $id)->at('2026-12-06');
        $this->assertSame(Existence::Yes, $despues->existed);
        $this->assertEstado($despues, 'nota', Certainty::Recorded, 'nueva');
        $this->assertEstado($despues, 'folio', Certainty::Unknown, null, UnknownReason::Unrecorded);
    }

    /**
     * owen-it también escribe `null` cuando el atributo no estaba cargado, como
     * el valor por defecto de la base justo después de un alta: no se deduce.
     */
    public function test_el_valor_por_defecto_de_la_base_no_se_deduce_de_un_antes_nulo(): void
    {
        $this->el('2026-12-01 09:00:00');
        $ficha = Ficha::create(['folio' => 'A-1']);
        $this->el('2026-12-03 09:00:00');
        $ficha->update(['plan' => 'pro']);

        $this->assertEstado(RecordHistory::of($ficha)->at('2026-12-02'), 'plan', Certainty::Unknown, null, UnknownReason::Unrecorded);
        $this->assertEstado(RecordHistory::of($ficha)->at('2026-12-03 09:00:00'), 'plan', Certainty::Recorded, 'pro');
    }

    public function test_en_la_papelera_no_estaba_y_al_restaurarlo_vuelve(): void
    {
        $this->el('2026-12-01 09:00:00');
        $ficha = Ficha::create(['folio' => 'A-1']);
        $this->el('2026-12-03 09:00:00');
        $ficha->delete();
        $this->el('2026-12-05 09:00:00');
        $ficha->restore();
        $this->el('2026-12-07 09:00:00');
        $ficha->forceDelete();
        $this->el('2026-12-09 09:00:00');
        $historial = RecordHistory::of($ficha);

        $this->assertSame([Existence::Yes, Existence::No, Existence::Yes, Existence::No], array_map(fn (int $dia): Existence => $historial->at("2026-12-0{$dia}")->existed, [2, 4, 6, 8]));
        $this->assertSame([], $historial->at('2026-12-04')->fields);
        $this->assertSame(['deleted', false], [$historial->at('2026-12-04')->lastEntry?->event, $historial->at('2026-12-04')->lastEntry?->permanent]);
        $this->assertTrue($historial->at('2026-12-08')->lastEntry?->permanent);
        $this->assertEstado($historial->at('2026-12-06'), 'folio', Certainty::Recorded, 'A-1');
    }

    public function test_un_campo_oculto_nunca_se_sabe(): void
    {
        $this->el('2026-12-01 09:00:00');
        $ficha = Ficha::create(['folio' => 'A-1', 'token' => 'abc', 'interno' => 'x', 'clave' => 'secreta', 'cifrado' => 'rfc']);
        $estado = RecordHistory::of($ficha)->at('2026-12-01 09:00:00');

        foreach (['token', 'interno', 'clave', 'cifrado'] as $campo) {
            $this->assertEstado($estado, $campo, Certainty::Unknown, null, UnknownReason::Withheld);
        }
    }

    /**
     * Entre una fila que dejó «uno» y otra que encontró «por fuera» hubo un
     * cambio sin fila, y nada dice cuándo: afirmar «uno» en medio sería de más.
     */
    public function test_si_la_fila_siguiente_encontro_otro_valor_no_se_afirma_ninguno(): void
    {
        $this->el('2026-12-01 09:00:00');
        $ficha = Ficha::create(['folio' => 'A-1', 'nota' => 'uno']);
        Ficha::query()->whereKey($ficha->id)->update(['nota' => 'por fuera']);
        $this->el('2026-12-05 09:00:00');
        $ficha->refresh()->update(['nota' => 'dos']);
        $this->el('2026-12-09 09:00:00');

        $this->assertEstado(RecordHistory::of($ficha)->at('2026-12-03'), 'nota', Certainty::Unknown, null, UnknownReason::Differs);
        $this->assertEstado(RecordHistory::of($ficha)->at('2026-12-03'), 'folio', Certainty::Recorded, 'A-1');
        $this->assertEstado(RecordHistory::of($ficha)->at('2026-12-06'), 'nota', Certainty::Recorded, 'dos');

        // Lo mismo cuando quien lo contradice es la fila de hoy.
        Ficha::query()->whereKey($ficha->id)->update(['nota' => 'otra vez']);
        $this->assertEstado(RecordHistory::of($ficha)->at('2026-12-06'), 'nota', Certainty::Unknown, null, UnknownReason::Differs);
    }

    /** Una fila que no coincide con su sello no respalda nada: ni lo que dejó, ni lo que encontró, ni que existiera. */
    public function test_una_fila_que_no_coincide_con_su_sello_no_respalda_nada(): void
    {
        $this->el('2026-12-01 09:00:00');
        $ficha = Ficha::create(['folio' => 'A-1', 'nota' => 'uno']);
        $this->el('2026-12-03 09:00:00');
        $ficha->update(['nota' => 'dos']);
        $this->el('2026-12-05 09:00:00');
        $editar = fn (string $evento, array $valores) => $this->sinProteccion(
            $fila = Audit::query()->where('event', $evento)->firstOrFail(),
            fn (Connection $dueno) => $dueno->table('audits')->where('id', $fila->id)->update($valores),
        );

        $editar('updated', ['new_values' => '{"nota":"otra"}']);
        DB::table('fichas')->where('id', $ficha->id)->update(['nota' => 'otra']);
        $estado = RecordHistory::of($ficha)->at('2026-12-04');
        $this->assertSame(Existence::Yes, $estado->existed);
        $this->assertEstado($estado, 'nota', Certainty::Unknown, null, UnknownReason::BrokenSeal);
        $this->assertEstado($estado, 'folio', Certainty::Recorded, 'A-1');

        // Y si la que no coincide es el alta, queda en duda todo lo que solo dice ella.
        $editar('created', ['old_values' => '{"x":1}']);
        $estado = RecordHistory::of($ficha)->at('2026-12-02');
        $this->assertSame(Existence::Unknown, $estado->existed);
        $this->assertEstado($estado, 'folio', Certainty::Unknown, null, UnknownReason::BrokenSeal);

        // Tampoco dice que antes no existiera: pudo ser un cambio al que le pusieron «alta».
        $this->assertSame(Existence::Unknown, RecordHistory::of($ficha)->at('2026-11-30')->existed);
    }

    /** En el segundo exacto en que se escribió, la fila es la prueba: lo que vino después no la desmiente. */
    public function test_en_el_segundo_de_la_fila_vale_lo_que_ella_dice(): void
    {
        $this->el('2026-12-01 09:00:00');
        $ficha = Ficha::create(['folio' => 'A-1', 'nota' => 'uno']);
        $this->el('2026-12-05 09:00:00');
        DB::table('fichas')->where('id', $ficha->id)->update(['nota' => 'por fuera']);
        $this->assertEstado(RecordHistory::of($ficha)->at('2026-12-01 09:00:00'), 'nota', Certainty::Recorded, 'uno');
        $this->assertEstado(RecordHistory::of($ficha)->at('2026-12-01 09:00:01'), 'nota', Certainty::Unknown, null, UnknownReason::Differs);

        DB::table('fichas')->where('id', $ficha->id)->delete();
        $this->assertSame(Existence::Yes, RecordHistory::of($ficha)->at('2026-12-01 09:00:00')->existed);
        $this->assertSame(Existence::Unknown, RecordHistory::of($ficha)->at('2026-12-01 09:00:01')->existed);
    }

    public function test_si_desaparecio_sin_fila_de_borrado_no_se_afirma_que_estaba(): void
    {
        $ficha = $this->fichaConDosCambios();
        $this->el('2026-12-09 09:00:00');
        $this->assertSame(Existence::Yes, RecordHistory::of($ficha)->at('2026-12-08')->existed);

        Ficha::query()->whereKey($ficha->id)->delete();
        $this->assertSame(Existence::Unknown, RecordHistory::of($ficha)->at('2026-12-08')->existed, 'A la papelera por fuera.');
        $this->assertSame(Existence::Yes, RecordHistory::of($ficha)->at('2026-12-04')->existed, 'La fila del día 5 sí prueba que seguía.');

        DB::table('fichas')->where('id', $ficha->id)->delete();
        $this->assertSame(Existence::Unknown, RecordHistory::of($ficha)->at('2026-12-08')->existed, 'Borrado por fuera.');
        $this->assertEstado(RecordHistory::of($ficha)->at('2026-12-08'), 'nota', Certainty::Recorded, 'tres');
    }

    public function test_que_la_base_reescriba_un_valor_no_lo_vuelve_dudoso(): void
    {
        $this->el('2026-12-01 09:00:00');
        $ficha = Ficha::create($valores = $this->valoresQueLaBaseReescribe());
        $estado = RecordHistory::of($ficha)->at('2026-12-01 09:00:00');

        foreach (array_keys($valores) as $campo) {
            $this->assertSame(Certainty::Recorded, $estado->field($campo)?->certainty, $campo);
        }
    }

    public function test_la_fecha_se_lee_en_su_zona(): void
    {
        date_default_timezone_set('America/Mexico_City');
        $ficha = $this->fichaConDosCambios();
        $historial = RecordHistory::of($ficha);

        // El segundo cambio fue a las 09:00 de México, que son las 15:00 UTC y las 00:00 del día 4 en Tokio.
        foreach (['2026-12-03 09:00', '2026-12-03T15:00:00Z', CarbonImmutable::parse('2026-12-04 00:00', 'Asia/Tokyo')] as $fecha) {
            $this->assertEstado($historial->at($fecha), 'nota', Certainty::Recorded, 'dos');
        }
        foreach (['2026-12-03 08:59:59', '2026-12-03T14:59:59Z', CarbonImmutable::parse('2026-12-03 23:59:59', 'Asia/Tokyo')] as $fecha) {
            $this->assertEstado($historial->at($fecha), 'nota', Certainty::Recorded, 'uno');
        }
    }

    public function test_sin_historia_no_se_afirma_nada(): void
    {
        $id = DB::table('fichas')->insertGetId(['folio' => 'V-1', 'nota' => 'vieja']);
        $estado = RecordHistory::for(Ficha::class, $id)->at('2026-12-01');

        $this->assertSame([Existence::Unknown, null, null], [$estado->existed, $estado->recordedSince, $estado->lastEntry]);
        $this->assertNotSame([], $estado->fields);
        $this->assertSame([], array_filter($estado->fields, fn (FieldState $campo): bool => $campo->certainty !== Certainty::Unknown || $campo->value !== null));
    }

    public function test_una_fecha_que_no_ha_pasado_se_rechaza(): void
    {
        $this->el('2026-12-05 09:00:00');
        $this->expectException(InvalidArgumentException::class);

        RecordHistory::for(Ficha::class, 1)->at('2026-12-05 09:00:01');
    }

    private function fichaConDosCambios(): Ficha
    {
        $this->el('2026-12-01 09:00:00');
        $ficha = Ficha::create(['folio' => 'A-1', 'nota' => 'uno']);
        $this->el('2026-12-03 09:00:00');
        $ficha->update(['nota' => 'dos']);
        $this->el('2026-12-05 09:00:00');
        $ficha->update(['nota' => 'tres']);
        $this->el('2026-12-07 09:00:00');

        return $ficha;
    }

    private function assertEstado(StateAt $estado, string $campo, Certainty $certeza, mixed $valor, ?UnknownReason $motivo = null): void
    {
        $this->assertEquals(new FieldState($campo, $valor, $certeza, $motivo), $estado->field($campo));
    }

    public function test_un_antes_nulo_de_un_modelo_cargado_a_medias_no_deja_deducir_un_vacio(): void
    {
        $this->el('2026-12-01 10:00:00');
        $ficha = Ficha::withoutEvents(fn () => Ficha::query()->create(['folio' => 'A-1', 'nota' => 'original']));

        $this->el('2026-12-02 10:00:00');
        Ficha::query()->findOrFail($ficha->id)->update(['folio' => 'A-2']);

        $this->el('2026-12-03 10:00:00');
        Ficha::query()->select(['id', 'folio'])->findOrFail($ficha->id)->update(['nota' => 'nueva']);

        $this->el('2026-12-04 10:00:00');
        $this->assertEstado(RecordHistory::of($ficha)->at('2026-12-02 12:00:00'), 'nota', Certainty::Unknown, null, UnknownReason::Unrecorded);
    }
}
