<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Carbon\CarbonImmutable;
use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Models\Activity;
use Zygma\Trace\Models\Audit;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * La cadena de hashes sobre una base de verdad: se escribe íntegra, y delata
 * la fila alterada y la cola borrada.
 */
class CadenaTest extends DatabaseTestCase
{
    /** @param  class-string<Audit|Activity>  $modelo */
    #[DataProvider('cadenas')]
    public function test_una_fila_alterada_con_la_proteccion_apagada_rompe_la_cadena_en_esa_fila(string $modelo): void
    {
        [, $segunda] = $filas = $this->tresFilas($modelo);
        $this->assertSame(['checked' => 3, 'broken' => null, 'head' => $filas[2]->hash], $modelo::verifyChain());

        $this->sinProteccion($segunda, fn (Connection $dueno) => $dueno->table($segunda->getTable())->where('id', $segunda->getKey())->update(['user_agent' => 'alterado']));

        $resultado = $modelo::verifyChain();
        $this->assertSame($segunda->getKey(), $resultado['broken']?->getKey());
        $this->assertSame(1, $resultado['checked']);
    }

    /**
     * Se verifica por partes: el eslabón que une dos partes también cuenta.
     *
     * @param  class-string<Audit|Activity>  $modelo
     */
    #[DataProvider('cadenas')]
    public function test_una_cadena_de_mas_de_una_parte_se_verifica_entera(string $modelo): void
    {
        $filas = DB::transaction(fn (): array => array_map(fn (): Audit|Activity => $modelo === Audit::class ? $this->registro() : $this->hecho(), range(1, 1002)));
        $this->assertSame(['checked' => 1002, 'broken' => null, 'head' => $filas[1001]->hash], $modelo::verifyChain());

        $this->sinProteccion($filas[999], fn (Connection $dueno) => $dueno->table($filas[999]->getTable())->where('id', $filas[999]->getKey())->delete());

        $resultado = $modelo::verifyChain();
        $this->assertSame([999, $filas[1000]->getKey()], [$resultado['checked'], $resultado['broken']?->getKey()]);
    }

    /** @param  class-string<Audit|Activity>  $modelo */
    #[DataProvider('cadenas')]
    public function test_borrar_la_cola_se_detecta_como_cabeza_perdida(string $modelo): void
    {
        [, , $ultima] = $this->tresFilas($modelo);
        $this->assertNull($modelo::lostHead(), 'Sin una verificación anterior no hay cabeza que exigir.');
        $modelo::recordHead(3);
        $this->assertNull($modelo::lostHead(), 'La cabeza sigue en su sitio.');

        $this->sinProteccion($ultima, fn (Connection $dueno) => $dueno->table($ultima->getTable())->where('id', $ultima->getKey())->delete());

        // Lo que queda es una cadena consistente: solo la cabeza guardada la delata.
        $this->assertNull($modelo::verifyChain()['broken']);
        $this->assertSame(['id' => $ultima->getKey(), 'hash' => $ultima->hash], array_intersect_key((array) $modelo::lostHead(), ['id' => 0, 'hash' => 0]));
    }

    /**
     * Un seeder de Laravel corre con `WithoutModelEvents`: una fila sin hash
     * deja la cadena rota desde ahí.
     *
     * @param  class-string<Audit|Activity>  $modelo
     */
    #[DataProvider('cadenas')]
    public function test_con_los_eventos_de_modelo_apagados_la_fila_se_encadena_igual(string $modelo): void
    {
        Model::withoutEvents(fn (): array => $this->tresFilas($modelo));
        $this->tresFilas($modelo);

        $this->assertSame([6, null], [$modelo::verifyChain()['checked'], $modelo::verifyChain()['broken']]);
        $this->assertSame(0, $modelo::query()->whereNull('hash')->count());
    }

    public function test_un_alta_dentro_de_una_transaccion_que_ya_leyo_se_encadena_al_ultimo_eslabon(): void
    {
        $this->registro();

        // Como llega una auditoría de verdad: dentro de una transacción de negocio que ya leyó algo.
        $registro = DB::transaction(function (): Audit {
            DB::table('audits')->count();
            $ajeno = $this->enOtraSesion(fn () => $this->registro());

            $registro = $this->registro();
            $this->assertSame($ajeno->hash, $registro->previous_hash);

            return $registro;
        });

        $this->assertSame(['checked' => 3, 'broken' => null, 'head' => $registro->hash], Audit::verifyChain());
    }

    public function test_el_alta_espera_el_candado_de_su_cadena(): void
    {
        $otra = DB::connection('otra');
        $otra->beginTransaction();
        $this->enOtraSesion(fn () => app(Engine::class)->previousHash(new Audit));

        DB::unprepared(self::enMySql() ? 'SET SESSION innodb_lock_wait_timeout = 1' : "SET lock_timeout = '300ms'");

        try {
            $this->registro();
            $this->fail('El alta no esperó el candado que tenía la otra sesión.');
        } catch (QueryException $error) {
            $this->assertStringContainsStringIgnoringCase('lock', $error->getMessage());
        }

        $otra->rollBack();
        $this->assertNull($this->registro()->previous_hash);
    }

    public function test_valores_dificiles_guardados_y_releidos_siguen_verificando(): void
    {
        $instante = CarbonImmutable::parse('2026-11-01 01:30:00.654321', 'America/Mexico_City');
        $this->hecho([
            'context' => ['importe' => 93.73249341441901, 'zona' => 'Mérida/Centro', 'anidado' => ['b' => 1, 'a' => [3, 2]]],
            'occurred_at' => $instante,
        ]);
        // 80 KB: más de lo que cabe en un `text` de MySQL.
        $this->registro(['new_values' => ['nota' => str_repeat('ñ', 40_000)], 'ip_address' => '2001:0DB8:0000:0000:0000:0000:0000:0001']);

        [$hechos, $registros, $leido] = $this->enOtraSesion(fn (): array => [Activity::verifyChain(), Audit::verifyChain(), Activity::query()->sole()->occurred_at]);

        $this->assertSame([1, null], [$hechos['checked'], $hechos['broken']]);
        $this->assertSame([1, null], [$registros['checked'], $registros['broken']]);
        $this->assertTrue($instante->equalTo($leido), "Se guardó {$instante->toIso8601String()} y se leyó {$leido->toIso8601String()}.");
        $this->assertSame('654321', $leido->format('u'));
    }

    /** @param  class-string<Audit|Activity>  $modelo */
    #[DataProvider('cadenas')]
    public function test_el_modelo_no_deja_editar_ni_borrar(string $modelo): void
    {
        [$fila] = $this->tresFilas($modelo);

        foreach ([fn () => $fila->update(['user_agent' => 'alterado']), fn () => $fila->delete()] as $intento) {
            $error = $this->error($intento);

            $this->assertInstanceOf(RuntimeException::class, $error);
            $this->assertNotInstanceOf(QueryException::class, $error, 'Lo tiene que atajar el modelo, antes que la base.');
        }
    }

    /** @return array<string, array{class-string<Audit|Activity>}> */
    public static function cadenas(): array
    {
        return ['audits' => [Audit::class], 'activity_log' => [Activity::class]];
    }
}
