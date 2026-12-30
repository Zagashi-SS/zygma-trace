<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\History\Gap;
use Zygma\Trace\History\GapKind;
use Zygma\Trace\History\RecordHistory;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\SecretRedactor;
use Zygma\Trace\Tests\Support\Cliente;
use Zygma\Trace\Tests\Support\ClienteSinPapelera;
use Zygma\Trace\Tests\Support\Ficha;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/** Lo que cambió sin dejar fila, y sobre todo lo que no hay que confundir con eso. */
class SaltosTest extends HistoriaTestCase
{
    public function test_un_cambio_por_fuera_da_exactamente_un_salto(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1', 'nota' => 'uno', 'precio' => 10]);
        $ficha->update(['nota' => 'dos']);
        $this->assertSame([], $this->saltos($ficha));

        Ficha::query()->whereKey($ficha->id)->update(['nota' => 'por fuera']);

        [$salto] = $saltos = $this->saltos($ficha);
        $this->assertCount(1, $saltos);
        $this->assertSame([GapKind::CurrentRow, 'nota', 'dos', 'por fuera', false], [$salto->kind, $salto->field, $salto->expected, $salto->found, $salto->redacted]);
        $this->assertSame('updated', $salto->since?->event, 'La última fila que habló de ese campo.');
        $this->assertNull($salto->until);
    }

    public function test_el_cambio_por_fuera_queda_entre_las_dos_filas_que_lo_encierran(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1', 'nota' => 'uno']);
        Ficha::query()->whereKey($ficha->id)->update(['nota' => 'por fuera']);
        $ficha->refresh()->update(['nota' => 'dos']);

        [$salto] = $saltos = $this->saltos($ficha);
        $this->assertCount(1, $saltos);
        $this->assertSame([GapKind::BetweenEntries, 'nota', 'uno', 'por fuera'], [$salto->kind, $salto->field, $salto->expected, $salto->found]);
        $this->assertSame(['created', 'updated'], [$salto->since?->event, $salto->until?->event]);
    }

    /** Uno entre dos filas y otro contra lo de hoy: `all()` conserva las claves, y con la misma se perdía el primero. */
    public function test_un_registro_con_dos_saltos_ensena_los_dos(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1', 'nota' => 'uno', 'piezas' => 1]);
        Ficha::query()->whereKey($ficha->id)->update(['nota' => 'por fuera']);
        $ficha->refresh()->update(['nota' => 'dos']);
        Ficha::query()->whereKey($ficha->id)->update(['piezas' => 9]);

        $this->assertSame(
            [[GapKind::BetweenEntries, 'nota'], [GapKind::CurrentRow, 'piezas']],
            array_map(fn (Gap $salto): array => [$salto->kind, $salto->field], RecordHistory::of($ficha)->gaps()->all()),
        );
    }

    public function test_lo_que_la_base_reescribe_no_es_un_salto(): void
    {
        $ficha = Ficha::create($this->valoresQueLaBaseReescribe());
        $this->assertSame([], $this->saltos($ficha), 'Recién creada.');

        // Un cambio desde la memoria y otro desde la base: sus «antes» están escritos distinto.
        $ficha->update(['precio' => '20', 'suelto' => '1.005', 'activo' => 0, 'marcado' => false, 'datos' => ['a' => 1, 'c' => ['z' => 1, 'm' => 2]], 'medida' => '1e-7', 'folio' => 7]);
        $this->assertSame([], $this->saltos($ficha), 'Desde la memoria.');

        $leida = Ficha::query()->findOrFail($ficha->id);
        $leida->update(['precio' => 30.10, 'suelto' => 3, 'activo' => true, 'marcado' => 1, 'piezas' => 5, 'datos' => null, 'nacimiento' => now(), 'publicado' => '2026-01-02', 'avisado' => now(), 'nota' => null, 'medida' => 2]);
        $this->assertSame([], $this->saltos($ficha), 'Desde la base.');

        $leida->fresh()?->delete();
        $this->assertSame([], $this->saltos($ficha), 'En la papelera.');
        Ficha::withTrashed()->findOrFail($ficha->id)->restore();
        $this->assertSame([], $this->saltos($ficha), 'Restaurada.');
        Ficha::query()->findOrFail($ficha->id)->update(['nota' => 'x', 'nacimiento' => '1990-05-04']);
        $this->assertSame([], $this->saltos($ficha), 'Y vuelta a cambiar.');
        Ficha::query()->findOrFail($ficha->id)->forceDelete();
        $this->assertSame([], $this->saltos($ficha), 'Borrada de verdad.');
    }

    /** El reverso de la anterior: comparar con holgura no debe tapar un cambio. */
    #[DataProvider('cambiosDeVerdad')]
    public function test_un_cambio_pequeno_si_difiere(string $campo, mixed $antes, mixed $despues): void
    {
        $ficha = Ficha::create(['folio' => 'A-1', $campo => $antes]);
        $this->assertSame([], $this->saltos($ficha));

        Ficha::query()->whereKey($ficha->id)->update([$campo => is_array($despues) ? json_encode($despues) : $despues]);

        $this->assertSame([$campo], array_map(fn (Gap $salto): ?string => $salto->field, $this->saltos($ficha)));
    }

    /** @return array<string, array{string, mixed, mixed}> */
    public static function cambiosDeVerdad(): array
    {
        return [
            'un centavo' => ['precio', 10, '10.01'],
            'un centavo sin cast' => ['suelto', '99999999.98', '99999999.99'],
            'vacío contra nulo' => ['nota', '', null],
            'nulo contra vacío' => ['nota', null, ''],
            'un cero a la izquierda' => ['folio', '01000', '1000'],
            'ceros a la derecha en un texto' => ['folio', '1.0', '1.00'],
            'mayúsculas' => ['nota', 'ana', 'Ana'],
            'un sí por un no' => ['activo', true, false],
            'un día' => ['nacimiento', '1990-05-04', '1990-05-05'],
            'un segundo' => ['publicado', '2026-11-01 01:30:00', '2026-11-01 01:30:01'],
            'el orden de una lista' => ['datos', ['a' => [1, 2]], ['a' => [2, 1]]],
            'un texto por un número' => ['datos', ['a' => 1], ['a' => '1']],
            'cero contra nulo' => ['piezas', 0, null],
        ];
    }

    public function test_lo_que_no_se_audita_o_no_se_puede_comparar_no_cuenta(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1', 'visitas' => 1, 'token' => 'abc', 'cifrado' => 'rfc']);
        Ficha::query()->whereKey($ficha->id)->update(['visitas' => 9, 'token' => 'otro', 'cifrado' => encrypt('curp', false), 'updated_at' => '2020-01-01 00:00:00', 'created_at' => '2020-01-01 00:00:00']);

        $this->assertSame([], $this->saltos($ficha));
    }

    /** El campo se auditaba y dejó de auditarse: lo último registrado se quedó viejo y no prueba nada. */
    public function test_un_campo_que_se_dejo_de_auditar_no_cuenta(): void
    {
        $this->registro(['event' => 'created', 'auditable_type' => (new Ficha)->getMorphClass(), 'auditable_id' => '1', 'old_values' => [], 'new_values' => ['folio' => 'A-1', 'visitas' => 1, 'columna_que_ya_no_esta' => 'x']]);
        DB::table('fichas')->insert(['id' => 1, 'folio' => 'A-1', 'visitas' => 40]);

        $this->assertSame([], $this->saltos(Ficha::query()->findOrFail(1)));
    }

    /** Alguien cambió la contraseña en la base: se dice que difiere, y ninguno de los dos valores. */
    public function test_un_campo_escondido_difiere_sin_ensenar_sus_valores(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1', 'interno' => 'x', 'clave' => 'secreta']);
        $this->assertSame([], $this->saltos($ficha));
        Ficha::query()->whereKey($ficha->id)->update(['interno' => 'y', 'clave' => 'otra']);

        $saltos = $this->saltos($ficha);
        $this->assertSame(['interno', 'clave'], array_map(fn (Gap $salto): ?string => $salto->field, $saltos));
        foreach ($saltos as $salto) {
            $this->assertSame([null, null, true], [$salto->expected, $salto->found, $salto->redacted]);
        }
    }

    /** Las filas guardan la marca de un redactor que el modelo ya no declara: no hay con qué comparar. */
    public function test_la_marca_de_un_redactor_que_ya_no_esta_no_cuenta(): void
    {
        $cliente = ClienteSinPapelera::create(['nombre' => 'Pepe']);
        $this->registro(['auditable_type' => $cliente->getMorphClass(), 'auditable_id' => $cliente->id, 'old_values' => ['nombre' => SecretRedactor::MARCA], 'new_values' => ['nombre' => SecretRedactor::MARCA]]);

        $this->assertSame([], $this->saltos($cliente));
    }

    public function test_falta_la_fila_y_ningun_borrado_lo_explica(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1']);
        DB::table('fichas')->where('id', $ficha->id)->delete();

        [$salto] = $saltos = $this->saltos($ficha);
        $this->assertCount(1, $saltos);
        $this->assertSame([GapKind::MissingRow, null, 'created'], [$salto->kind, $salto->field, $salto->since?->event]);
    }

    public function test_un_borrado_registrado_explica_que_falte(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1']);
        $ficha->forceDelete();
        $cliente = ClienteSinPapelera::create(['nombre' => 'Pepe']);
        $cliente->delete();

        $this->assertSame([[], []], [$this->saltos($ficha), $this->saltos($cliente)]);
    }

    /** En la papelera seguía en la tabla. Si ya no está, alguien la vació por fuera. */
    public function test_vaciar_la_papelera_por_fuera_se_nota(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1']);
        $ficha->delete();
        $this->assertSame([], $this->saltos($ficha));
        DB::table('fichas')->where('id', $ficha->id)->delete();
        $this->assertSame([GapKind::MissingRow], array_map(fn (Gap $salto): GapKind => $salto->kind, $this->saltos($ficha)));

        // Un borrado sin canal es anterior al paquete y no decía si fue de verdad: no se afirma.
        $this->registro(['event' => 'deleted', 'auditable_type' => (new Ficha)->getMorphClass(), 'auditable_id' => '88', 'old_values' => ['folio' => 'V-1'], 'new_values' => [], 'tags' => null]);
        $this->assertSame([], RecordHistory::for(Ficha::class, 88)->gaps()->all());
    }

    public function test_entrar_o_salir_de_la_papelera_por_fuera_se_nota(): void
    {
        $this->el('2026-12-01 09:00:00');
        $ficha = Ficha::create(['folio' => 'A-1']);
        Ficha::query()->whereKey($ficha->id)->delete();
        [$salto] = $saltos = $this->saltos($ficha);
        $this->assertCount(1, $saltos);
        $this->assertSame([GapKind::CurrentRow, 'deleted_at', null], [$salto->kind, $salto->field, $salto->expected]);
        $this->assertStringStartsWith('2026-12-01 09:00:00', (string) $salto->found);

        $otra = Ficha::create(['folio' => 'B-1']);
        $otra->delete();
        Ficha::onlyTrashed()->whereKey($otra->id)->restore();
        [$salto] = $saltos = $this->saltos($otra);
        $this->assertCount(1, $saltos);
        $this->assertSame([GapKind::CurrentRow, 'deleted_at', '2026-12-01 09:00:00', null], [$salto->kind, $salto->field, $salto->expected, $salto->found]);
    }

    public function test_volver_despues_de_un_borrado_definitivo_se_nota(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1']);
        $ficha->forceDelete();
        DB::table('fichas')->insert(['id' => $ficha->id, 'folio' => 'otra']);

        [$salto] = $saltos = $this->saltos($ficha);
        $this->assertCount(1, $saltos);
        $this->assertSame([GapKind::CurrentRow, null, 'deleted'], [$salto->kind, $salto->field, $salto->since?->event]);
    }

    /** El valor por defecto de la base no entra en el alta, y el primer cambio lo encuentra como nulo. */
    public function test_un_atributo_que_no_estaba_cargado_no_es_un_salto(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1', 'plan' => 'pro']);
        Ficha::query()->select('id', 'folio')->findOrFail($ficha->id)->update(['plan' => 'basico']);

        $this->assertNull(Audit::query()->orderByDesc('id')->first()?->old_values['plan']);
        $this->assertSame([], $this->saltos($ficha));
    }

    public function test_un_evento_propio_de_la_app_no_mueve_lo_registrado(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1', 'nota' => 'uno']);
        $this->registro(['event' => 'exportada', 'auditable_type' => $ficha->getMorphClass(), 'auditable_id' => (string) $ficha->id, 'old_values' => ['nota' => 'a'], 'new_values' => ['nota' => 'b']]);

        $this->assertSame([], $this->saltos($ficha));
    }

    /** El borrado fotografía lo que encontró. El mismo cambio por fuera no se cuenta otra vez contra la fila en la papelera. */
    public function test_un_cambio_por_fuera_antes_de_borrar_se_cuenta_una_vez(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1', 'nota' => 'uno']);
        Ficha::query()->whereKey($ficha->id)->update(['nota' => 'por fuera']);
        Ficha::query()->findOrFail($ficha->id)->delete();

        $this->assertSame([GapKind::BetweenEntries], array_map(fn (Gap $salto): GapKind => $salto->kind, $this->saltos($ficha)));
    }

    public function test_sin_historia_o_con_historia_tardia_no_hay_saltos(): void
    {
        $id = DB::table('fichas')->insertGetId(['folio' => 'V-1', 'nota' => 'vieja', 'precio' => 5, 'deleted_at' => '2026-01-01 00:00:00']);
        $ficha = Ficha::withTrashed()->findOrFail($id);
        $this->assertSame([], $this->saltos($ficha));

        // Se cambia en la papelera, a la que entró antes de que hubiera registro.
        $ficha->update(['nota' => 'nueva']);
        $this->assertSame([], $this->saltos($ficha));
    }

    public function test_con_las_fechas_auditadas_borrar_y_restaurar_no_son_saltos(): void
    {
        config(['audit.timestamps' => true]);
        $this->el('2026-12-01 09:00:00');
        $ficha = Ficha::create(['folio' => 'A-1']);
        $this->el('2026-12-02 09:00:00');
        $ficha->fresh()?->update(['nota' => 'x']);
        $this->el('2026-12-03 09:00:00');
        $ficha->fresh()?->delete();
        $this->assertSame([], $this->saltos($ficha));
        $this->el('2026-12-04 09:00:00');
        Ficha::withTrashed()->findOrFail($ficha->id)->restore();
        $this->assertSame([], $this->saltos($ficha));

        Ficha::query()->whereKey($ficha->id)->toBase()->update(['created_at' => '2020-01-01 00:00:00']);
        $this->assertSame(['created_at'], array_map(fn (Gap $salto): ?string => $salto->field, $this->saltos($ficha)));
    }

    public function test_una_zona_en_la_columna_no_es_una_diferencia(): void
    {
        $zona = date_default_timezone_get();
        date_default_timezone_set('America/Mexico_City');

        try {
            $ficha = Ficha::create(['folio' => 'A-1', 'avisado' => now(), 'publicado' => now()]);
            $this->assertSame([], $this->saltos($ficha));
            Ficha::query()->findOrFail($ficha->id)->update(['avisado' => '2026-11-01 10:00:00']);
            $this->assertSame([], $this->saltos($ficha));
        } finally {
            date_default_timezone_set($zona);
        }
    }

    public function test_un_modelo_de_otro_inquilino_no_parece_borrado(): void
    {
        $cliente = Cliente::create(['nombre' => 'Pepe']);
        Cliente::addGlobalScope('inquilino', fn ($consulta) => $consulta->where('nombre', 'nadie'));

        try {
            $this->assertSame([], $this->saltos($cliente));
        } finally {
            (function (): void {
                static::$globalScopes[Cliente::class] = array_diff_key(static::$globalScopes[Cliente::class], ['inquilino' => 0]);
            })->bindTo(null, Cliente::class)();
        }
    }

    /** @return list<Gap> */
    private function saltos(Ficha|Cliente|ClienteSinPapelera $registro): array
    {
        return RecordHistory::of($registro)->gaps()->values()->all();
    }

    /** owen-it anota `null` como «antes» de lo que no estaba cargado: no consta qué había, y eso no difiere de nada. */
    public function test_guardar_un_modelo_cargado_a_medias_no_da_salto(): void
    {
        $this->el('2026-12-01 10:00:00');
        $ficha = Ficha::query()->create(['folio' => 'A-1', 'nota' => 'original']);

        $this->el('2026-12-02 10:00:00');
        Ficha::query()->select(['id', 'folio'])->findOrFail($ficha->id)->update(['nota' => 'nueva']);

        $this->assertSame([], RecordHistory::of($ficha)->gaps()->all());
        [$cambio] = RecordHistory::of($ficha)->entries()->firstOrFail()->changes;
        $this->assertSame([null, false, 'nueva'], [$cambio->before, $cambio->beforeIsKnown, $cambio->after]);
    }

    /** Los dos contestan sobre lo mismo, y la última fila y la de negocio se leen una vez. */
    public function test_el_estado_y_los_saltos_comparten_el_mismo_presente(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1', 'nota' => 'uno']);
        $historial = RecordHistory::of($ficha);
        $lecturas = 0;
        DB::listen(function ($consulta) use (&$lecturas): void {
            $lecturas += preg_match('/from [`"]fichas[`"]/', $consulta->sql);
        });

        $historial->at(now());
        Ficha::query()->whereKey($ficha->id)->update(['nota' => 'por fuera']);
        $this->assertSame([], $historial->gaps()->all());
        $historial->gaps()->all();
        $this->assertSame(1, $lecturas);
        $this->assertCount(1, RecordHistory::of($ficha)->gaps()->all());
    }
}
