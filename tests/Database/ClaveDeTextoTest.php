<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\History\Existence;
use Zygma\Trace\History\Gap;
use Zygma\Trace\History\GapKind;
use Zygma\Trace\History\RecordHistory;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Tests\Support\ClaveDeTexto;
use Zygma\Trace\Tests\Support\Cliente;
use Zygma\Trace\Tests\Support\Usuario;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;

/** MySQL y MariaDB encuentran `Ab3` cuando se pregunta por `aB3`: es otro registro, y sus valores no son los de este. */
final class ClaveDeTextoTest extends HistoriaTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->comoDueno(fn (Connection $dueno) => $dueno->getSchemaBuilder()->create('claves', function (Blueprint $tabla): void {
            $tabla->string('id', 20)->primary();
            $tabla->string('name')->nullable();
        }));
        $this->darALaApp('SELECT, INSERT, UPDATE, DELETE', 'claves');

        $this->el('2026-12-01 10:00:00');
        ClaveDeTexto::query()->create(['id' => 'aB3', 'name' => 'uno']);
        ClaveDeTexto::query()->where('id', 'aB3')->delete();
        $this->el('2026-12-02 10:00:00');
        ClaveDeTexto::query()->create(['id' => 'Ab3', 'name' => 'dos']);
        $this->el('2026-12-03 10:00:00');
    }

    public function test_la_fila_de_otra_clave_no_se_toma_por_la_de_este_registro(): void
    {
        $historial = RecordHistory::for(ClaveDeTexto::class, 'aB3');

        $this->assertSame([[GapKind::MissingRow, null]], $historial->gaps()->map(fn ($salto): array => [$salto->kind, $salto->field])->all());
        $this->assertSame(Existence::Unknown, $historial->at('2026-12-01 12:00:00')->existed, 'Desapareció sin fila: no se sabe.');

        // Y por lote, que las pide todas juntas: en MySQL y MariaDB, las dos claves son una.
        $this->artisan('audits:reconcile', ['model' => ClaveDeTexto::class])
            ->expectsOutputToContain('aB3 · el registro difiere · ya no está')
            ->expectsOutputToContain('2 registros con historia · 1 difieren.')
            ->assertFailed();
    }

    /** `1000`, `01000` y `1e3` valen lo mismo como número, y son tres registros. */
    public function test_reconciliar_revisa_cada_clave_aunque_como_numero_sean_la_misma(): void
    {
        foreach (['1000', '01000', '1e3'] as $id) {
            ClaveDeTexto::query()->create(['id' => $id, 'name' => 'uno']);
            ClaveDeTexto::query()->where('id', $id)->update(['name' => 'por fuera']);
        }

        $this->artisan('audits:reconcile', ['model' => ClaveDeTexto::class])
            ->expectsOutputToContain('01000 · name difiere')
            ->expectsOutputToContain('1e3 · name difiere')
            ->expectsOutputToContain('5 registros con historia · 4 difieren.')
            ->assertFailed();
    }

    /**
     * Una fila de antes de cambiar el tipo de la clave: `7` no cabe en un `uuid` ni
     * veinte cifras en un entero. Postgres daba un error y la historia no se leía.
     */
    public function test_una_clave_que_no_cabe_en_su_columna_no_tumba_la_historia(): void
    {
        $cliente = Cliente::create(['nombre' => 'Pepe']);
        $this->registro(['auditable_type' => Cliente::class, 'auditable_id' => '7', 'user_type' => Cliente::class, 'user_id' => '8']);
        $this->registro(['auditable_type' => Cliente::class, 'auditable_id' => $cliente->id, 'user_type' => Usuario::class, 'user_id' => str_repeat('9', 20)]);

        $this->assertSame([GapKind::MissingRow], RecordHistory::for(Cliente::class, '7')->gaps()->map(fn (Gap $salto): GapKind => $salto->kind)->all());
        $this->assertNull(RecordHistory::for(Cliente::class, '7')->entries()->first()?->actor?->name);
        $this->assertNull(RecordHistory::of($cliente)->entries()->first()?->actor?->name);
        $this->artisan('audits:reconcile', ['model' => Cliente::class])->expectsOutputToContain('7 · el registro difiere · ya no está')->assertFailed();
    }

    public function test_el_nombre_de_otra_clave_no_se_toma_por_el_de_quien_hizo_el_cambio(): void
    {
        $this->registro(['auditable_type' => ClaveDeTexto::class, 'user_type' => ClaveDeTexto::class, 'user_id' => 'aB3']);
        $this->registro(['auditable_type' => ClaveDeTexto::class, 'user_type' => ClaveDeTexto::class, 'user_id' => 'Ab3']);
        $filas = Audit::query()->where('user_type', ClaveDeTexto::class)->orderBy('id')->get();

        $this->assertSame([null, 'dos'], array_values(array_map(fn ($entrada): ?string => $entrada->actor?->name, RecordHistory::read($filas))));
    }
}
