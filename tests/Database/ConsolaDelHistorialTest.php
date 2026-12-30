<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\History\RecordHistory;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\ChangeReason;
use Zygma\Trace\Tests\Support\Cliente;
use Zygma\Trace\Tests\Support\Ficha;
use Zygma\Trace\Tests\Support\HechoDePrueba;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/** `audits:history` y `audits:reconcile`, con la cuenta de la app: dicen lo mismo que `RecordHistory` y nada más. */
final class ConsolaDelHistorialTest extends HistoriaTestCase
{
    public function test_la_historia_en_json_es_la_de_record_history(): void
    {
        $ficha = $this->fichaConSecretos();
        [$codigo, $salida] = $this->corre('audits:history', ['model' => Ficha::class, 'id' => $ficha->id, '--json' => true]);

        $visto = json_decode($salida, true, flags: JSON_THROW_ON_ERROR);
        $historial = RecordHistory::of($ficha);
        $this->assertSame(0, $codigo);
        $this->assertSame([Ficha::class, (string) $ficha->id], [$visto['type'], $visto['id']]);
        $this->assertSame(json_decode((string) json_encode($historial->entries()->values()->all()), true), $visto['entries']);
        $this->assertSame([['current-row', 'nota', 'dos', 'por fuera']], array_map(fn (array $salto): array => [$salto['kind'], $salto['field'], $salto['expected'], $salto['found']], $visto['gaps']));
        $this->assertSame(['corrige', 'asistente-mcp', true], [$visto['entries'][0]['reason'], $visto['entries'][0]['agent'], $visto['entries'][0]['sealMatches']]);
    }

    public function test_el_estado_en_una_fecha_es_el_de_record_history(): void
    {
        $ficha = $this->fichaConSecretos();
        [$codigo, $salida] = $this->corre('audits:history', ['model' => Ficha::class, 'id' => $ficha->id, '--at' => '2026-12-02', '--json' => true]);

        $visto = json_decode($salida, true, flags: JSON_THROW_ON_ERROR);
        $estado = RecordHistory::of($ficha)->at('2026-12-02');
        $this->assertSame([0, 'yes', '2026-12-02'], [$codigo, $visto['existed'], $visto['at']]);
        $this->assertSame(json_decode((string) json_encode($estado->fields), true), $visto['fields']);

        [, $texto] = $this->corre('audits:history', ['model' => Ficha::class, 'id' => $ficha->id, '--at' => '2026-12-02']);
        $this->assertStringContainsString('Existía · ', $texto);
        $this->assertStringContainsString('nota: "uno" · registrado', $texto);
        $this->assertStringContainsString('token: no se sabe, el historial no lo enseña', $texto);
    }

    public function test_en_texto_cuenta_quien_que_y_por_que(): void
    {
        $ficha = $this->fichaConSecretos();
        [$codigo, $salida] = $this->corre('audits:history', ['model' => Ficha::class, 'id' => $ficha->id]);

        $this->assertSame(0, $codigo);
        $this->assertStringContainsString('nota: "uno" → "dos"', $salida);
        $this->assertStringContainsString('motivo: corrige', $salida);
        $this->assertStringContainsString('agente asistente-mcp', $salida);
        $this->assertStringContainsString('token: cambió, y no se enseña su valor', $salida);
        $this->assertStringContainsString('nota difiere · registrado "dos" · encontrado "por fuera"', $salida);
    }

    /** Ni en el texto ni en el JSON, ni al revisar todos: ningún valor que `RecordHistory` calla. */
    public function test_nada_redactado_sale_por_la_consola(): void
    {
        $ficha = $this->fichaConSecretos();
        DB::table('fichas')->where('id', $ficha->id)->update(['interno' => 'SECRETO-por-fuera', 'clave' => 'SECRETO-hash']);
        $cifrado = (string) DB::table('fichas')->where('id', $ficha->id)->value('cifrado');

        $una = ['model' => Ficha::class, 'id' => $ficha->id];
        foreach ([['audits:history', $una], ['audits:history', $una + ['--at' => '2026-12-04']], ['audits:reconcile', ['model' => Ficha::class]]] as [$comando, $argumentos]) {
            foreach ([[], ['--json' => true]] as $forma) {
                [, $salida] = $this->corre($comando, $argumentos + $forma);
                $this->assertStringNotContainsString('SECRETO', $salida, $comando.json_encode($argumentos + $forma));
                $this->assertStringNotContainsString($cifrado, $salida, $comando.json_encode($argumentos + $forma));
            }
        }
        $this->assertStringContainsString('interno difiere · no se enseña su valor', $this->corre('audits:reconcile', ['model' => Ficha::class])[1]);
    }

    /** Un valor de la base no le da órdenes a la terminal: ni colores de Symfony ni secuencias de escape. */
    public function test_un_dato_no_pinta_la_terminal(): void
    {
        $ficha = Ficha::create(['folio' => "<error>rojo</error>\e[31m", 'nota' => "dos\nlíneas"]);

        [, $salida] = $this->corre('audits:history', ['model' => Ficha::class, 'id' => $ficha->id]);
        $this->assertStringContainsString('folio: "<error>rojo</error>\u001b[31m"', $salida);
        $this->assertStringNotContainsString("\e", $salida);
        $this->assertStringContainsString('nota: "dos\nlíneas"', $salida);
    }

    /** `U+009B` abre una secuencia de escape como `ESC [`, y `json_encode()` lo deja pasar. */
    public function test_en_json_tampoco_y_el_valor_se_lee_igual(): void
    {
        $folio = "\u{9B}31mrojo\u{7F} añejo\u{85}";
        $ficha = Ficha::create(['folio' => $folio]);

        [, $salida] = $this->corre('audits:history', ['model' => Ficha::class, 'id' => $ficha->id, '--json' => true]);

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x09\x0B-\x1F\x7F]|\xC2[\x80-\x9F]/', $salida);
        $this->assertStringContainsString('añejo', $salida);
        $cambios = json_decode($salida, true, flags: JSON_THROW_ON_ERROR)['entries'][0]['changes'];
        $this->assertSame($folio, array_column($cambios, 'after', 'field')['folio']);
    }

    public function test_reconciliar_sale_con_cero_si_todo_cuadra_y_con_uno_si_algo_difiere(): void
    {
        $fichas = [];
        foreach (range(1, 4) as $numero) {
            $fichas[$numero] = Ficha::create(['folio' => "A-{$numero}", 'nota' => 'uno']);
            $fichas[$numero]->update(['nota' => 'dos']);
        }
        $fichas[1]->delete();
        $fichas[2]->forceDelete();

        [$codigo, $salida] = $this->corre('audits:reconcile', ['model' => Ficha::class]);
        $this->assertSame(0, $codigo, $salida);
        $this->assertStringContainsString('4 registros con historia · ninguno difiere.', $salida);

        Ficha::query()->whereKey($fichas[3]->id)->update(['nota' => 'por fuera']);
        Ficha::query()->whereKey($fichas[4]->id)->toBase()->delete();
        [$codigo, $salida] = $this->corre('audits:reconcile', ['model' => Ficha::class]);
        $this->assertSame(1, $codigo);
        $this->assertStringContainsString("{$fichas[3]->id} · nota difiere", $salida);
        $this->assertStringContainsString("{$fichas[4]->id} · el registro difiere · ya no está", $salida);
        $this->assertStringContainsString('2 difieren.', $salida);

        [$codigo, $json] = $this->corre('audits:reconcile', ['model' => Ficha::class, '--json' => true]);
        $visto = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([1, 4, 2, 2], [$codigo, $visto['checked'], $visto['differ'], count($visto['gaps'])]);
    }

    /** Se lee por lotes: ni una consulta por registro, ni un falso aviso si alguien guarda entre que se lee la cadena y se lee la tabla. */
    public function test_reconciliar_lee_por_lotes_y_no_se_confunde_si_alguien_guarda_en_medio(): void
    {
        $fichas = array_map(fn (int $numero): Ficha => Ficha::create(['folio' => "A-{$numero}", 'nota' => 'uno']), range(1, 120));
        $consultas = 0;
        $falta = true;
        DB::listen(function (QueryExecuted $consulta) use (&$consultas, &$falta, $fichas): void {
            $consultas++;
            if ($falta && str_contains($consulta->sql, 'max(')) {
                $falta = false;
                $fichas[7]->update(['nota' => 'dos']);
            }
        });

        [$codigo, $salida] = $this->corre('audits:reconcile', ['model' => Ficha::class]);

        $this->assertFalse($falta);
        $this->assertSame(0, $codigo, $salida);
        $this->assertLessThan(30, $consultas);
    }

    /** Más filas que una parte, y registros cuyas filas caen en partes distintas: cada uno se revisa una vez. */
    public function test_reconciliar_no_repite_ni_se_salta_un_registro_en_una_tabla_grande(): void
    {
        $fila = fn (int $id): array => ['event' => 'exportada', 'auditable_type' => (new Ficha)->getMorphClass(), 'auditable_id' => (string) $id, 'created_at' => now(), 'updated_at' => now()];
        DB::table('audits')->insert(array_map($fila, range(1, 400)));
        DB::table('audits')->insert(array_map($fila, [...range(200, 700)]));

        [, $json] = $this->corre('audits:reconcile', ['model' => Ficha::class, '--json' => true]);

        $this->assertSame(700, json_decode($json, true)['checked']);
    }

    public function test_un_registro_que_ya_no_existe_cuenta_su_historia_y_uno_sin_filas_lo_dice(): void
    {
        Relation::morphMap(['ficha' => Ficha::class]);
        $ficha = Ficha::create(['folio' => 'A-1']);
        $ficha->forceDelete();

        [$codigo, $salida] = $this->corre('audits:history', ['model' => 'ficha', 'id' => $ficha->id]);
        $this->assertSame(0, $codigo);
        $this->assertStringContainsString('deleted definitivo', $salida);

        [$codigo, $salida] = $this->corre('audits:history', ['model' => 'ficha', 'id' => 'no-es-un-numero']);
        $this->assertSame(0, $codigo);
        $this->assertStringContainsString('Ninguna fila habla de', $salida);
        Relation::morphMap([], false);
    }

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function noSePuede(): array
    {
        return [
            'clase que no existe' => ['audits:history', ['model' => 'App\\Models\\NoExiste', 'id' => 1], 'No hay una clase ni un alias «App\\Models\\NoExiste».'],
            'no es un modelo' => ['audits:reconcile', ['model' => HechoDePrueba::class], 'no es un modelo de Eloquent'],
            'no se audita' => ['audits:reconcile', ['model' => Audit::class], 'no se audita'],
            'fecha que no se entiende' => ['audits:history', ['model' => Cliente::class, 'id' => 1, '--at' => 'ayer no más'], 'no es una fecha que se entienda'],
            'fecha que no pasa' => ['audits:history', ['model' => Cliente::class, 'id' => 1, '--at' => '2999-01-01'], 'todavía no pasa'],
        ];
    }

    /** @param  array<string, mixed>  $argumentos */
    #[DataProvider('noSePuede')]
    public function test_lo_que_no_se_puede_pedir_dice_cual_es_el_problema_y_sale_con_dos(string $comando, array $argumentos, string $problema): void
    {
        [$codigo, $salida] = $this->corre($comando, $argumentos);

        $this->assertSame(2, $codigo);
        $this->assertStringContainsString($problema, $salida);
    }

    private function fichaConSecretos(): Ficha
    {
        $this->el('2026-12-01 09:00:00');
        $ficha = Ficha::create(['folio' => 'A-1', 'nota' => 'uno', 'token' => 'SECRETO-1', 'interno' => 'SECRETO-2', 'clave' => 'SECRETO-3', 'cifrado' => 'SECRETO-4']);
        $this->el('2026-12-03 09:00:00');
        ChangeReason::during('corrige', fn () => $ficha->update(['nota' => 'dos', 'token' => 'SECRETO-5', 'interno' => 'SECRETO-6']), 'asistente-mcp');
        $this->el('2026-12-05 09:00:00');
        DB::table('fichas')->where('id', $ficha->id)->update(['nota' => 'por fuera']);

        return $ficha;
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array{int, string}
     */
    private function corre(string $comando, array $argumentos): array
    {
        return [Artisan::call($comando, $argumentos), Artisan::output()];
    }
}
