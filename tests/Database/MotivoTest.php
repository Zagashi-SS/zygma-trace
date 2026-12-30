<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\History\HistoryEntry;
use Zygma\Trace\History\RecordHistory;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\ChangeReason;
use Zygma\Trace\Support\Trace;
use Zygma\Trace\Tests\Support\Ficha;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class FichaConEtiquetas extends Ficha
{
    /** @return list<string> */
    public function generateTags(): array
    {
        return ['cliente:42', $this->nota ?? 'nota:'.str_repeat('x', (int) $this->visitas)];
    }
}

/** Un seguro: su agente es quien lo vendió, y su motivo, por qué se contrató. */
class Poliza extends Ficha
{
    /** @return list<string> */
    public function generateTags(): array
    {
        return ['motivo:viaje', 'agente:Lucía', 'borrado:definitivo', 'canal:sucursal', 'traza:ninguna'];
    }
}

class PonerNota implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public int $id, public string $nota = 'del job') {}

    public function handle(): void
    {
        Ficha::query()->findOrFail($this->id)->update(['nota' => $this->nota]);
    }
}

/** El motivo y el agente de un cambio, con la cuenta de la app: viajan en `tags`, que ya entra en el sello. */
final class MotivoTest extends HistoriaTestCase
{
    public function test_el_motivo_y_el_agente_quedan_en_la_fila_y_solo_mientras_dura(): void
    {
        Trace::start();
        $motivo = "Folio 4821: corrige el RFC, a petición\nsuya · 100%";
        $ficha = ChangeReason::during($motivo, fn (): Ficha => Ficha::create(['folio' => 'A-1']), agent: 'asistente-mcp');
        $ficha->update(['nota' => 'sin motivo']);

        [$despues, $alta] = RecordHistory::of($ficha)->entries()->all();
        $this->assertSame([$motivo, 'asistente-mcp'], [$alta->reason, $alta->agent]);
        $this->assertNull($despues->reason);
        $this->artisan('audits:verify')->assertSuccessful();

        // Lo que ya partía `tags` por comas sigue viendo las mismas etiquetas, cada una entera.
        $etiquetas = explode(',', (string) Audit::query()->orderBy('id')->firstOrFail()->tags);
        $this->assertCount(1, preg_grep('/^canal:/', $etiquetas));
        $this->assertCount(1, preg_grep('/^traza:[0-9a-f-]{36}$/', $etiquetas));
        $this->assertCount(1, preg_grep('/^agente:/', $etiquetas), 'El declarado reemplaza al que se dedujo de la consola.');
    }

    public function test_editar_el_motivo_en_la_base_rompe_la_cadena(): void
    {
        ChangeReason::during('corrige el RFC', fn () => Ficha::create(['folio' => 'A-1']));
        $fila = Audit::query()->firstOrFail();
        $this->assertStringContainsString('motivo:corrige el RFC', (string) $fila->tags);
        $this->artisan('audits:verify')->assertSuccessful();

        $this->sinProteccion($fila, fn (Connection $dueno) => $dueno->table('audits')->where('id', $fila->id)->update(['tags' => str_replace('corrige', 'borra', (string) $fila->tags)]));

        $this->artisan('audits:verify')->expectsOutputToContain("Cadena rota en el registro de auditoría {$fila->id}.")->assertFailed();
        $this->assertFalse(RecordHistory::for(Ficha::class, $fila->auditable_id)->entries()->firstOrFail()->sealMatches);
    }

    /** @return array<string, array{string, string|null}> */
    public static function noSeDeclara(): array
    {
        return [
            'largo' => [str_repeat('a', 250), null],
            'largo por los acentos' => [str_repeat('á', 60), null],
            'largo por el agente' => [str_repeat('a', 100), str_repeat('b', 100)],
            'vacío' => ["  \n", null],
            'solo invisibles' => ["\u{200B}\u{00A0}", null],
            'agente vacío' => ['corrige', ' '],
            'UTF-8 roto' => ["corrige \xC3\x28", null],
            'agente con UTF-8 roto' => ['corrige', "\xE1"],
        ];
    }

    #[DataProvider('noSeDeclara')]
    public function test_lo_que_no_cabe_o_no_dice_nada_se_rechaza_antes_de_guardar(string $motivo, ?string $agente): void
    {
        $corrio = false;
        $error = $this->error(function () use ($motivo, $agente, &$corrio): void {
            ChangeReason::during($motivo, function () use (&$corrio): void {
                $corrio = true;
            }, $agente);
        });

        $this->assertInstanceOf(InvalidArgumentException::class, $error);
        $this->assertFalse($corrio);
    }

    /** El más largo que se acepta cabe en la peor fila: un borrado definitivo con traza. */
    public function test_el_mas_largo_que_se_acepta_cabe_siempre(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1']);
        Trace::start();
        $largo = 255;
        while ($this->error(fn () => ChangeReason::during(str_repeat('a', $largo), fn () => null, 'asistente-mcp')) !== null) {
            $largo--;
        }
        $this->assertGreaterThan(80, $largo);

        ChangeReason::during(str_repeat('a', $largo), fn () => $ficha->forceDelete(), 'asistente-mcp');

        $entrada = RecordHistory::of($ficha)->entries()->firstOrFail();
        $this->assertSame([true, str_repeat('a', $largo), 'asistente-mcp'], [$entrada->permanent, $entrada->reason, $entrada->agent]);
        $this->assertSame(Trace::current(), $entrada->trace);
    }

    /** Las etiquetas del modelo no se conocen al declarar. Si no caben juntos, el cambio se guarda y la falta se reporta. */
    public function test_si_las_etiquetas_del_modelo_no_le_dejan_sitio_el_guardado_sigue(): void
    {
        Exceptions::fake();
        $motivo = str_repeat('a', 60);

        ChangeReason::during($motivo, function (): void {
            FichaConEtiquetas::create(['folio' => 'cabe', 'visitas' => 1]);
            FichaConEtiquetas::create(['folio' => 'no cabe', 'visitas' => 170]);
        });

        $filas = Audit::query()->orderBy('id')->get();
        $this->assertSame([$motivo, null], array_values(array_map(fn (HistoryEntry $entrada): ?string => $entrada->reason, RecordHistory::read($filas))));
        $this->assertStringStartsWith('cliente:42,', (string) $filas[1]->tags);
        $this->assertStringNotContainsString('motivo', (string) $filas[1]->tags);
        Exceptions::assertReported(RuntimeException::class);
    }

    /** El paquete sella las suyas detrás de las del modelo: con el mismo nombre no se confunden, y ninguna se pierde. */
    public function test_las_etiquetas_del_modelo_no_pasan_por_lo_que_se_declaro(): void
    {
        config(['activity.operator' => []]);
        Trace::start();
        $poliza = Poliza::create(['folio' => 'P-1']);
        ChangeReason::during('sube la prima', fn () => $poliza->update(['precio' => 10]), agent: 'asistente-mcp');

        [$cambio, $alta] = RecordHistory::of($poliza)->entries()->all();
        $this->assertSame([null, null, false], [$alta->reason, $alta->agent, $alta->permanent]);
        $this->assertSame(Trace::current(), $alta->trace);
        $this->assertStringStartsWith('cli', (string) $alta->channel);
        $this->assertSame(['sube la prima', 'asistente-mcp'], [$cambio->reason, $cambio->agent]);
        $this->assertStringStartsWith('motivo:viaje,agente:Lucía,', (string) Audit::query()->orderByDesc('id')->firstOrFail()->tags);
    }

    public function test_uno_dentro_de_otro_lo_reemplaza_y_una_excepcion_no_lo_deja_puesto(): void
    {
        $guardar = fn (string $folio) => Ficha::create(['folio' => $folio]);

        ChangeReason::during('de fuera', function () use ($guardar): void {
            ChangeReason::during('de dentro', fn () => $guardar('1'));
            $this->error(fn () => ChangeReason::during('falla', fn () => throw new RuntimeException, 'otro'));
            $guardar('2');
        }, 'asistente-mcp');
        $guardar('3');

        $visto = array_map(fn (HistoryEntry $entrada): array => [$entrada->reason, $entrada->reason === null ? null : $entrada->agent], array_values(RecordHistory::read(Audit::query()->orderBy('id')->get())));
        $this->assertSame([['de dentro', 'asistente-mcp'], ['de fuera', 'asistente-mcp'], [null, null]], $visto);
    }

    /** El motivo es de quien hizo el cambio: heredado, firmaría reintentos y consecuencias de días después. */
    public function test_un_job_despachado_dentro_hereda_el_agente_y_no_el_motivo(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1']);

        // La cola `sync`: el job corre en medio, y no le quita el motivo a lo que sigue.
        ChangeReason::during('recalcula', function () use ($ficha): void {
            PonerNota::dispatch($ficha->id);
            $ficha->refresh()->update(['folio' => 'A-2']);
        }, 'asistente-mcp');
        PonerNota::dispatch($ficha->id, 'suelto');

        $this->assertSame([[null, false], ['recalcula', true], [null, true]], $this->motivoYSiFueElAgente($ficha, 3));
    }

    public function test_un_job_que_falla_dentro_no_deja_sin_motivo_lo_que_sigue(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1']);

        ChangeReason::during('recalcula', function () use ($ficha): void {
            $this->error(fn () => PonerNota::dispatch(0));
            $ficha->update(['folio' => 'A-2']);
        });

        $this->assertSame([['recalcula', false]], $this->motivoYSiFueElAgente($ficha, 1));
    }

    /** Lo que recibe un worker, que es otro proceso: el agente, sin el motivo ni en el payload. */
    public function test_en_el_worker_llega_el_agente_y_el_job_declara_su_motivo(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1']);
        $carga = ChangeReason::during('recalcula', fn (): ?array => Context::dehydrate(), 'asistente-mcp');
        $this->assertStringNotContainsString('recalcula', (string) json_encode($carga));

        Context::flush();
        Context::hydrate($carga);
        $ficha->update(['folio' => 'A-2']);
        ChangeReason::during('el del job', fn () => $ficha->update(['folio' => 'A-3']));

        $this->assertSame([['el del job', true], [null, true]], $this->motivoYSiFueElAgente($ficha, 2));
        $this->artisan('audits:verify')->assertSuccessful();
    }

    /**
     * No se resuelve: se sabe. El motivo vale mientras corre el closure, y aquí el
     * cambio o su evento llegan después.
     */
    public function test_lo_que_se_guarda_o_se_avisa_despues_de_cerrar_sale_sin_motivo(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1']);

        DB::transaction(fn () => ChangeReason::during('después del commit', fn () => DB::afterCommit(fn () => $ficha->update(['folio' => 'A-2']))));
        Event::defer(fn () => ChangeReason::during('eventos aplazados', fn () => $ficha->update(['folio' => 'A-3'])));
        // Adentro, sí.
        ChangeReason::during('eventos aplazados', fn () => Event::defer(fn () => $ficha->update(['folio' => 'A-4'])));

        $this->assertSame([['eventos aplazados', false], [null, false], [null, false]], $this->motivoYSiFueElAgente($ficha, 3));
    }

    /** @return array<string, array{string}> */
    public static function textos(): array
    {
        return [
            'acentos y ñ' => ['Corrección del señor Núñez, ¿sí?'],
            'emoji' => ["\u{1F9FE} pagó \u{1F468}\u{200D}\u{1F469}"],
            'lo que parte las etiquetas' => ['Folio 4821: RFC, CURP, canal:web,motivo:otro'],
            'saltos y tabuladores' => ["uno\ndos\r\n\ttres"],
            'lo que ya parece codificado' => ['100% de %20 y %C3%B1, a+b'],
            'comillas y barras' => ['"dijo" \'sí\' \\ / <info> & ~'],
        ];
    }

    #[DataProvider('textos')]
    public function test_el_texto_vuelve_igual_y_se_guarda_en_ascii(string $texto): void
    {
        $ficha = ChangeReason::during(" {$texto}\n", fn (): Ficha => Ficha::create(['folio' => 'A-1']), $agente = mb_substr($texto, 0, 1));

        $entrada = RecordHistory::of($ficha)->entries()->firstOrFail();
        $this->assertSame([$texto, $agente], [$entrada->reason, $entrada->agent]);
        $etiquetas = (string) Audit::query()->firstOrFail()->tags;
        $this->assertMatchesRegularExpression('/^[\x20-\x7E]+\z/', $etiquetas);
        $this->assertCount(1, preg_grep('/^motivo:/', explode(',', $etiquetas)));
        $this->artisan('audits:verify')->assertSuccessful();
    }

    /** Lo sellado no se recodifica: las filas que llevan `%20` por espacio se tienen que seguir leyendo. */
    public function test_se_lee_lo_que_se_sello_con_los_espacios_codificados(): void
    {
        $fila = $this->registro(['auditable_type' => (new Ficha)->getMorphClass(), 'auditable_id' => '1', 'tags' => 'canal:web,motivo:'.rawurlencode($texto = 'Folio 4830: unificar teléfonos, a 10 dígitos')]);

        $this->assertStringContainsString('motivo:Folio%204830%3A%20unificar', (string) $fila->tags);
        $entrada = RecordHistory::for(Ficha::class, '1')->entries()->firstOrFail();
        $this->assertSame([$texto, true], [$entrada->reason, $entrada->sealMatches]);
    }

    /** Lo que `fits()` acepta, `during()` lo guarda, y al revés: con su agente y con el que hereda. */
    public function test_fits_contesta_lo_mismo_que_during(): void
    {
        foreach ([null, 'asistente-mcp'] as $agente) {
            foreach (['a', ' ', "\xC3\x28", 'ñ', str_repeat('a b', 80), ...array_map(fn (int $largo): string => str_repeat('a', $largo), range(90, 200))] as $motivo) {
                $this->assertSame($this->error(fn () => ChangeReason::during($motivo, fn () => null, $agente)) === null, ChangeReason::fits($motivo, $agente), strlen($motivo).' con '.($agente ?? 'nadie'));
            }
        }

        $justo = max(array_filter(range(90, 200), fn (int $largo): bool => ChangeReason::fits(str_repeat('a', $largo))));
        ChangeReason::during('de fuera', fn () => $this->assertFalse(ChangeReason::fits(str_repeat('a', $justo)), 'El agente que se hereda también ocupa.'), 'un-agente-de-nombre-largo');
    }

    public function test_devuelve_lo_que_devuelve_el_cambio(): void
    {
        $this->assertSame(7, ChangeReason::during('suma', fn (): int => 7));
    }

    /** @return list<array{string|null, bool}> lo último que le pasó, de lo más nuevo a lo más viejo */
    private function motivoYSiFueElAgente(Ficha $ficha, int $cuantos): array
    {
        return RecordHistory::of($ficha)->entries()->take($cuantos)->map(fn (HistoryEntry $entrada): array => [$entrada->reason, $entrada->agent === 'asistente-mcp'])->all();
    }
}
