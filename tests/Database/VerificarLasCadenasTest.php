<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Carbon\CarbonImmutable;
use Zygma\Trace\ActivityRecorder;
use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Enums\AccessActivity;
use Zygma\Trace\Models\Activity;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Tests\Support\Vectores;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * `audits:verify` y `activity:verify` sobre una base de verdad, con la cuenta
 * de la app: dan por buena la cadena íntegra y guardan su cabeza, y delatan la
 * fila alterada y la cola borrada.
 */
class VerificarLasCadenasTest extends DatabaseTestCase
{
    /** @param  class-string<Audit|Activity>  $modelo */
    #[DataProvider('verificaciones')]
    public function test_una_cadena_integra_sale_con_cero_y_guarda_su_cabeza(string $comando, string $modelo): void
    {
        [, , $ultima] = $this->tresFilas($modelo);

        $this->artisan($comando)
            ->expectsOutputToContain('Cadena íntegra · 3')
            ->expectsOutputToContain('Cabeza de la cadena: '.$ultima->hash)
            ->assertExitCode(0);

        $this->assertSame(
            ['id' => $ultima->getKey(), 'hash' => $ultima->hash, 'filas' => 3],
            array_intersect_key((array) $modelo::lastHead(), ['id' => 0, 'hash' => 0, 'filas' => 0]),
        );
    }

    /** @param  class-string<Audit|Activity>  $modelo */
    #[DataProvider('verificaciones')]
    public function test_una_fila_alterada_sale_distinto_de_cero_y_nombra_esa_fila(string $comando, string $modelo): void
    {
        [, $segunda] = $this->tresFilas($modelo);
        $fila = $modelo === Audit::class ? 'el registro de auditoría' : 'la actividad';
        $this->sinProteccion($segunda, fn (Connection $dueno) => $dueno->table($segunda->getTable())->where('id', $segunda->getKey())->update(['user_agent' => 'alterado']));

        $this->artisan($comando)
            ->expectsOutputToContain("Cadena rota en {$fila} {$segunda->getKey()}.")
            ->expectsOutputToContain('eslabones íntegros antes de la ruptura: 1')
            ->assertFailed();

        $this->assertNull($modelo::lastHead(), 'Una cadena rota no deja cabeza que dar por buena.');
    }

    /** @param  class-string<Audit|Activity>  $modelo */
    #[DataProvider('verificaciones')]
    public function test_con_la_cola_borrada_avisa_de_la_cabeza_perdida(string $comando, string $modelo): void
    {
        [, , $ultima] = $this->tresFilas($modelo);
        $fila = $modelo === Audit::class ? 'el registro' : 'la actividad';
        $this->artisan($comando)->assertSuccessful();

        $this->sinProteccion($ultima, fn (Connection $dueno) => $dueno->table($ultima->getTable())->where('id', $ultima->getKey())->delete());

        $this->artisan($comando)
            ->expectsOutputToContain("Falta o cambió {$fila} {$ultima->getKey()}, cabeza de la cadena el")
            ->assertFailed();

        $this->assertSame($ultima->hash, $modelo::lastHead()['hash'] ?? null, 'La cabeza perdida sigue guardada: la pasada que la echa de menos no la pisa.');
    }

    /**
     * Desde la `v0.2.0` cada hecho lleva su canal en el contexto. Lo que cambia
     * es lo que dice la fila nueva, no la receta: las filas de antes, sin
     * canal, y las de después, con él, son una sola cadena íntegra. Las de
     * antes son las de los vectores, tal cual: la primera sin contexto y la
     * segunda con contexto y sin canal.
     */
    public function test_una_cadena_con_hechos_de_antes_y_de_despues_del_canal_es_integra(): void
    {
        Vectores::fijarLlaveYZona();
        config(['activity.enabled' => true]);

        $deAntes = array_slice(array_values(Vectores::casos('activity_log')), 0, 2);
        foreach ($deAntes as [$fila]) {
            // La fila del vector trae la fecha como la devuelve Postgres: se guarda como la guarda este motor.
            $fila['occurred_at'] = app(Engine::class)->instantToStorage(CarbonImmutable::parse($fila['occurred_at']));
            (new Activity)->setRawAttributes($fila)->save();
        }
        app(ActivityRecorder::class)->record(AccessActivity::Logout, null);
        app(ActivityRecorder::class)->record(AccessActivity::Login, null, ['total' => 3]);

        $hechos = Activity::query()->orderBy('id')->get();
        $this->assertSame(array_column($deAntes, 2), $hechos->take(2)->pluck('hash')->all(), 'Las filas de antes no dan su hash literal.');
        $this->assertSame($hechos[1]->hash, $hechos[2]->previous_hash, 'La primera fila con canal no encadena con la última de antes.');

        [$sinContexto, $sinCanal, $salida, $entrada] = $hechos->pluck('context')->all();
        $this->assertNull($sinContexto);
        $this->assertArrayNotHasKey('canal', $sinCanal);
        $this->assertArrayHasKey('canal', $salida);
        $this->assertEqualsCanonicalizing(['canal', 'total'], array_keys($entrada));

        $this->artisan('activity:verify')
            ->expectsOutputToContain('Cadena íntegra · 4')
            ->assertExitCode(0);
    }

    /**
     * La regla vigente en MySQL: la app solo lee e inserta. A la verificación
     * le basta, porque la cabeza se guarda en el disco y no en la base.
     */
    #[Group('solo-mysql')]
    public function test_en_mysql_verificar_corre_con_la_cuenta_de_la_app_que_no_puede_editar(): void
    {
        $this->tresFilas(Audit::class);
        $this->tresFilas(Activity::class);

        $this->assertStringStartsWith('traza_app@', (string) DB::scalar('select current_user()'));
        $this->assertStringContainsString('command denied', (string) $this->rechazo(DB::connection(), "UPDATE audits SET tags = 'x'"));

        $this->artisan('audits:verify')->assertSuccessful();
        $this->artisan('activity:verify')->assertSuccessful();

        $this->assertSame([3, 3], [Audit::lastHead()['filas'] ?? null, Activity::lastHead()['filas'] ?? null]);
    }

    /** @return array<string, array{string, class-string<Audit|Activity>}> */
    public static function verificaciones(): array
    {
        return [
            'audits:verify' => ['audits:verify', Audit::class],
            'activity:verify' => ['activity:verify', Activity::class],
        ];
    }
}
