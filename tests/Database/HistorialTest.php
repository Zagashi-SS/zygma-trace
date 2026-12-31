<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\History\FieldChange;
use Zygma\Trace\History\HistoryEntry;
use Zygma\Trace\History\RecordHistory;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\SecretRedactor;
use Zygma\Trace\Support\Trace;
use Zygma\Trace\Tests\Support\Cliente;
use Zygma\Trace\Tests\Support\ClienteMudado;
use Zygma\Trace\Tests\Support\Ficha;
use Zygma\Trace\Tests\Support\Usuario;
use Zygma\Trace\Tests\Support\UsuarioConFicha;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Declara lo que se ve, en vez de lo que se esconde. */
class FichaConLista extends Ficha
{
    protected $hidden = [];

    protected $visible = ['folio'];
}

/** El historial de un registro: qué le pasó, quién fue y qué campos cambiaron. */
class HistorialTest extends HistoriaTestCase
{
    public function test_cuenta_lo_que_le_paso_a_un_registro_de_lo_mas_nuevo_a_lo_mas_viejo(): void
    {
        Context::add(Trace::KEY, 'a1b2c3d4-0000-4000-8000-000000000581');
        $this->el('2026-12-01 09:30:00');
        $ficha = Ficha::create(['folio' => 'A-1', 'nota' => 'uno']);
        $this->el('2026-12-02 10:00:00');
        $ficha->update(['nota' => 'dos']);
        $ficha->delete();
        $ficha->restore();
        $ficha->forceDelete();
        Ficha::create(['folio' => 'B-2']);

        $entradas = RecordHistory::for(Ficha::class, $ficha->id)->entries()->all();

        $this->assertSame(['deleted', 'restored', 'deleted', 'updated', 'created'], array_map(fn (HistoryEntry $entrada): string => $entrada->event, $entradas));
        $this->assertSame([true, false, false, false, false], array_map(fn (HistoryEntry $entrada): bool => $entrada->permanent, $entradas));
        $this->assertSame('2026-12-01 09:30:00', $entradas[4]->at?->toDateTimeString());
        $this->assertSame('a1b2c3d4-0000-4000-8000-000000000581', $entradas[3]->trace);
        $this->assertStringStartsWith('cli', (string) $entradas[3]->channel);
        $this->assertEquals([new FieldChange('nota', 'uno', 'dos', false, true)], $entradas[3]->changes);

        // Un alta no tiene antes y un borrado no tiene después.
        $this->assertEquals(new FieldChange('nota', null, 'uno', false, false), $this->cambio($entradas[4], 'nota'));
        $this->assertEquals(new FieldChange('nota', 'dos', null, false, true), $this->cambio($entradas[0], 'nota'));
        $this->assertEquals(new FieldChange('nota', null, 'dos', false, false), $this->cambio($entradas[1], 'nota'));
    }

    public function test_lista_lo_mismo_que_una_consulta_directa_a_audits(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1', 'precio' => 10, 'datos' => ['b' => 1, 'a' => 2]]);
        $ficha->update(['precio' => 20, 'activo' => true]);
        $ficha->fresh()?->update(['activo' => false]);

        $directa = Audit::query()->where('auditable_id', (string) $ficha->id)->orderByDesc('id')->get()
            ->map(fn (Audit $fila): array => [$fila->id, $fila->event, count(($fila->new_values ?? []) + ($fila->old_values ?? []))])->all();

        $this->assertSame($directa, RecordHistory::of($ficha)->entries()->map(fn (HistoryEntry $entrada): array => [$entrada->id, $entrada->event, count($entrada->changes)])->all());
    }

    public function test_un_valor_que_no_se_debe_ver_no_sale_ni_con_su_marca(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1', 'token' => 'abc123', 'interno' => 'solo-adentro', 'clave' => 'secreta', 'cifrado' => 'rfc']);
        $ficha->update(['token' => 'xyz789', 'interno' => 'otro-adentro', 'clave' => 'nueva', 'cifrado' => 'curp']);

        [$cambio, $alta] = RecordHistory::of($ficha)->entries()->all();

        foreach (['token', 'interno', 'clave', 'cifrado'] as $campo) {
            $this->assertEquals(new FieldChange($campo, null, null, true, true), $this->cambio($cambio, $campo));
            $this->assertEquals(new FieldChange($campo, null, null, true, false), $this->cambio($alta, $campo));
        }
        $this->assertFalse($this->cambio($alta, 'folio')->redacted);
    }

    /** El redactor se declaró tarde: las filas viejas traen el secreto en claro, y así se quedan. */
    public function test_lo_que_se_guardo_en_claro_antes_de_declarar_el_redactor_tampoco_sale(): void
    {
        $this->registro(['auditable_type' => (new Cliente)->getMorphClass(), 'old_values' => ['token' => 'en-claro-1'], 'new_values' => ['token' => 'en-claro-2']]);

        [$entrada] = RecordHistory::for(Cliente::class, '0193b6a0-0000-7000-8000-0000000000c1')->entries()->all();

        $this->assertEquals([new FieldChange('token', null, null, true, true)], $entrada->changes);
    }

    /** Y al revés: el modelo ya no lo redacta, pero la fila guarda la marca y no el valor. */
    public function test_la_marca_del_redactor_no_pasa_por_un_valor(): void
    {
        $this->registro(['auditable_type' => (new Cliente)->getMorphClass(), 'old_values' => ['nombre' => SecretRedactor::MARCA], 'new_values' => ['nombre' => 'Pepe']]);

        [$entrada] = RecordHistory::for(Cliente::class, '0193b6a0-0000-7000-8000-0000000000c1')->entries()->all();

        $this->assertEquals([new FieldChange('nombre', null, null, true, true)], $entrada->changes);
    }

    public function test_dice_quien_fue_aunque_ya_lo_hayan_borrado(): void
    {
        $ana = $this->usuario('Ana', 'ana@ejemplo.test');
        $luis = $this->usuario('Luis', 'luis@ejemplo.test');
        $ficha = Ficha::create(['folio' => 'A-1']);
        Auth::login($ana);
        $ficha->update(['nota' => 'de Ana']);
        Auth::login($luis);
        $ficha->update(['nota' => 'de Luis']);
        Auth::logout();
        $ana->delete();
        $luis->forceDelete();

        [$deLuis, $deAna, $deConsola] = RecordHistory::of($ficha)->entries()->all();

        $this->assertSame([(new Usuario)->getMorphClass(), (string) $ana->id, 'Ana'], [$deAna->actor?->type, $deAna->actor?->id, $deAna->actor?->name]);
        $this->assertSame([(string) $luis->id, null], [$deLuis->actor?->id, $deLuis->actor?->name], 'Borrado de verdad: queda su clave y no se inventa un nombre.');

        // Sin usuario en la fila, quien corrió el comando: es una cuenta del sistema, no un usuario.
        $this->assertSame([null, null], [$deConsola->actor?->type, $deConsola->actor?->id]);
        $this->assertSame(posix_getpwuid(posix_geteuid())['name'] ?? (string) posix_geteuid(), $deConsola->actor?->name);
    }

    /** El nombre de la clase queda sellado en la cadena: lo que se muda es la clase, no sus filas. */
    public function test_una_clase_que_se_muda_conserva_su_historia_si_su_alias_es_el_nombre_viejo(): void
    {
        $id = Cliente::create(['nombre' => 'Pepe'])->getKey();
        $this->assertSame(0, ClienteMudado::findOrFail($id)->audits()->count(), 'Sin alias, lo de antes se queda con el nombre viejo.');

        try {
            Relation::morphMap([Cliente::class => ClienteMudado::class]);
            $cliente = ClienteMudado::findOrFail($id);
            $cliente->update(['nombre' => 'José']);

            $this->assertSame(['created', 'updated'], $cliente->audits()->orderBy('id')->pluck('event')->all());
            $this->assertInstanceOf(ClienteMudado::class, $cliente->audits()->oldest('id')->first()?->auditable);
            $this->assertCount(2, RecordHistory::of($cliente)->entries());
            $this->assertNull(Audit::verifyChain()['broken']);
        } finally {
            Relation::morphMap([], false);
        }
    }

    public function test_sin_usuario_ni_operador_no_hay_actor(): void
    {
        $this->registro(['user_type' => null, 'user_id' => null, 'tags' => null]);
        Relation::morphMap(['contacto-de-prueba' => Cliente::class]);
        $this->registro(['auditable_type' => 'contacto-de-prueba', 'user_type' => 'App\\Models\\YaNoExiste', 'user_id' => '9']);

        [$entrada] = RecordHistory::for('contacto-de-prueba', '0193b6a0-0000-7000-8000-0000000000c1')->entries()->all();
        $this->assertSame(['9', null, null, null], [$entrada->actor?->id, $entrada->actor?->name, $entrada->channel, $entrada->trace]);

        config(['auth.providers.users.model' => Usuario::class]);
        DB::table('audits')->insert(['event' => 'updated', 'auditable_type' => 'contacto-de-prueba', 'auditable_id' => 'sin-actor', 'created_at' => now(), 'updated_at' => now()]);
        [$huerfana] = RecordHistory::for(Cliente::class, 'sin-actor')->entries()->all();
        $this->assertNull($huerfana->actor);
        $this->assertSame([], $huerfana->changes);
        $this->assertFalse($huerfana->sealMatches, 'Una fila metida por fuera no trae sello.');

        Relation::morphMap([], false);
    }

    public function test_el_sello_dice_si_la_fila_coincide_con_su_propio_hash(): void
    {
        $ficha = Ficha::create(['folio' => 'A-1']);
        $ficha->update(['nota' => 'uno']);
        $ficha->update(['nota' => 'dos']);
        $fila = Audit::query()->orderBy('id')->skip(1)->firstOrFail();
        $this->sinProteccion($fila, fn (Connection $dueno) => $dueno->table('audits')->where('id', $fila->id)->update(['new_values' => '{"nota":"otra"}']));

        // La que sigue conserva su sello: que la cadena esté rota lo dice `audits:verify`.
        $this->assertSame([true, false, true], RecordHistory::of($ficha)->entries()->map(fn (HistoryEntry $entrada): bool => $entrada->sealMatches)->all());
    }

    /** Lo que necesita una pantalla que lista filas de varios registros: leerlas igual, sin una consulta por fila. */
    public function test_lee_filas_sueltas_de_varios_registros(): void
    {
        $ana = $this->usuario('Ana', 'ana@ejemplo.test');
        Auth::login($ana);
        $ficha = Ficha::create(['folio' => 'A-1', 'token' => 'abc']);
        $ficha->update(['nota' => 'uno']);
        $ficha->update(['nota' => 'dos']);
        Cliente::create(['nombre' => 'Pepe', 'token' => 'abc']);
        $ajena = $this->registro(['auditable_type' => 'App\\Models\\YaNoExiste']);
        $filas = Audit::query()->where('event', '!=', 'nada')->orderByDesc('id')->get();

        DB::enableQueryLog();
        $entradas = RecordHistory::read($filas);
        $this->assertLessThanOrEqual(2, count(DB::getQueryLog()), 'El nombre de Ana, una vez por tipo.');

        // De un tipo que ya no es un modelo no se sabe qué ocultar: no se lee.
        $this->assertSame($filas->pluck('id')->reject($ajena->id)->values()->all(), array_keys($entradas));
        $this->assertEquals(RecordHistory::of($ficha)->entries()->first()?->changes, $entradas[$filas[2]->id]->changes);
        $this->assertSame(['Ana'], array_values(array_unique(array_map(fn (HistoryEntry $entrada): ?string => $entrada->actor?->name, $entradas))));
        $this->assertTrue($this->cambio($entradas[$filas[1]->id], 'token')->redacted);
    }

    public function test_un_registro_sin_historia_da_una_lista_vacia(): void
    {
        $this->assertSame([], RecordHistory::for(Ficha::class, 999)->entries()->all());
        $this->assertSame([], RecordHistory::for(Ficha::class, 'no-es-una-clave')->entries()->all());
        $this->assertSame([], RecordHistory::of(new Ficha)->entries()->all());
    }

    public function test_un_tipo_que_no_es_un_modelo_se_rechaza_con_su_nombre(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('App\\Models\\NoExiste');

        RecordHistory::for('App\\Models\\NoExiste', 1);
    }

    /** Un modelo que audita sus lecturas no debe ganar una fila porque alguien leyó su historial. */
    public function test_leer_el_historial_no_escribe_en_audits(): void
    {
        config(['audit.events' => ['created', 'updated', 'deleted', 'restored', 'retrieved']]);
        $ana = $this->usuario('Ana', 'ana@ejemplo.test');
        $ficha = Ficha::create(['folio' => 'A-1']);
        Auth::login($ana);
        $ficha->update(['nota' => 'x']);
        $antes = Audit::query()->count();

        $this->assertSame('Ana', RecordHistory::of($ficha)->entries()->first()?->actor?->name);
        $this->assertSame($antes, Audit::query()->count());
    }

    /** Los nombres de una parte se piden juntos, y el de quien ya no existe no se vuelve a buscar. */
    public function test_los_nombres_de_quienes_lo_cambiaron_cuestan_una_consulta(): void
    {
        $ficha = ['auditable_type' => (new Ficha)->getMorphClass(), 'auditable_id' => '1', 'user_type' => Usuario::class];
        $quienes = [$this->usuario('Ana', 'ana@ejemplo.test')->id, $this->usuario('Beto', 'beto@ejemplo.test')->id, 999];
        foreach ([...$quienes, ...$quienes] as $quien) {
            $this->registro([...$ficha, 'user_id' => (string) $quien]);
        }
        $consultas = 0;
        DB::listen(function ($consulta) use (&$consultas): void {
            $consultas += preg_match('/from [`"]usuarios[`"]/', $consulta->sql);
        });
        $nombres = fn (iterable $entradas): array => array_map(fn (HistoryEntry $entrada): ?string => $entrada->actor?->name, [...$entradas]);

        $this->assertSame([null, 'Beto', 'Ana', null, 'Beto', 'Ana'], $nombres(RecordHistory::for(Ficha::class, 1)->entries()));
        $this->assertSame(1, $consultas);
        $this->assertSame(['Ana', 'Beto', null, 'Ana', 'Beto', null], array_values($nombres(RecordHistory::read(Audit::query()->orderBy('id')->get()))));
        $this->assertSame(2, $consultas);
    }

    /** Un nombre que sale de otra tabla: con `preventLazyLoading()`, pedir juntos a varios usuarios no puede tumbar la historia. */
    public function test_un_nombre_que_lee_una_relacion_la_carga_de_una_vez_para_todos(): void
    {
        foreach (['ana', 'beto', 'cris'] as $numero => $quien) {
            $this->usuario($quien, "{$quien}@ejemplo.test");
            DB::table('fichas')->insert(['id' => $numero + 1, 'folio' => ucfirst($quien).' Prueba']);
            $this->registro(['auditable_type' => Ficha::class, 'auditable_id' => '1', 'user_type' => UsuarioConFicha::class, 'user_id' => (string) ($numero + 1)]);
        }
        $consultas = 0;
        DB::listen(function ($consulta) use (&$consultas): void {
            $consultas += preg_match('/from [`"]fichas[`"]/', $consulta->sql);
        });
        Model::preventLazyLoading();

        try {
            $entradas = RecordHistory::for(Ficha::class, 1)->entries()->all();
        } finally {
            Model::preventLazyLoading(false);
        }

        $this->assertSame(['Cris Prueba', 'Beto Prueba', 'Ana Prueba'], array_map(fn (HistoryEntry $entrada): ?string => $entrada->actor?->name, $entradas));
        $this->assertSame(1, $consultas);
    }

    public function test_cinco_mil_entradas_se_leen_por_partes(): void
    {
        $fila = ['event' => 'updated', 'auditable_type' => (new Ficha)->getMorphClass(), 'auditable_id' => '77', 'user_type' => (new Usuario)->getMorphClass(), 'user_id' => '404', 'old_values' => '{"nota":"a"}', 'new_values' => (string) json_encode(['nota' => str_repeat('x', 2000)]), 'created_at' => now(), 'updated_at' => now()];
        foreach (range(1, 10) as $_) {
            DB::table('audits')->insert(array_fill(0, 500, $fila));
        }

        $historial = RecordHistory::for(Ficha::class, 77);
        DB::enableQueryLog();
        $this->assertCount(10, $historial->entries()->take(10)->all());
        $this->assertCount(2, DB::getQueryLog(), 'Una parte y el nombre: ver las primeras no trae las demás.');
        DB::flushQueryLog();

        memory_reset_peak_usage();
        $base = memory_get_usage();
        $this->assertSame(5000, $historial->entries()->count());
        // Diez partes y ni una consulta por fila, aunque quien las hizo ya no exista.
        $this->assertLessThanOrEqual(13, count(DB::getQueryLog()));
        $this->assertLessThan(20 * 1024 * 1024, memory_get_peak_usage() - $base, 'Las 5,000 juntas pesan más.');
    }

    private function cambio(HistoryEntry $entrada, string $campo): FieldChange
    {
        foreach ($entrada->changes as $cambio) {
            if ($cambio->field === $campo) {
                return $cambio;
            }
        }

        $this->fail("La entrada {$entrada->event} no menciona «{$campo}».");
    }

    public function test_lo_que_no_se_enseña_no_sale_por_ninguna_de_las_tres_preguntas(): void
    {
        $this->el('2026-12-01 10:00:00');
        $ficha = Ficha::query()->create(['folio' => 'A-1', 'interno' => 'secreto-interno', 'clave' => 'abc12345', 'cifrado' => 'privado']);
        $ficha->update(['folio' => 'A-2', 'interno' => 'otro-secreto']);

        $historial = RecordHistory::of($ficha);
        $visto = (string) json_encode([$historial->entries()->all(), $historial->at('2026-12-01 10:00:00'), $historial->gaps()->all()]);

        $this->assertStringNotContainsString('secreto', $visto);
        $this->assertStringNotContainsString('privado', $visto);
    }

    public function test_lo_que_no_esta_en_la_lista_de_visibles_tampoco_sale(): void
    {
        $this->el('2026-12-01 10:00:00');
        $ficha = FichaConLista::query()->create(['folio' => 'A-1', 'nota' => 'secreto']);
        $ficha->update(['folio' => 'A-2', 'nota' => 'otro-secreto']);
        DB::table('fichas')->where('id', $ficha->id)->update(['nota' => 'secreto-por-fuera']);

        $historial = RecordHistory::of($ficha);
        $visto = (string) json_encode([$historial->entries()->all(), $historial->at('2026-12-01 10:00:00'), $historial->gaps()->all()]);

        $this->assertStringNotContainsString('secreto', $visto);
        $this->assertStringContainsString('A-2', $visto);

        // En modo estricto owen-it ni siquiera los registra, y la historia no los echa de menos.
        config(['audit.strict' => true]);
        $this->assertSame(['folio'], array_column(RecordHistory::of(FichaConLista::query()->create(['folio' => 'A-3', 'nota' => 'secreto']))->at('2026-12-01 10:00:00')->fields, 'name'));
    }
}
