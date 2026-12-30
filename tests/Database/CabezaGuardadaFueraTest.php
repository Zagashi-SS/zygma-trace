<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\Chain\ChainFailure;
use Zygma\Trace\Enums\AccessActivity;
use Zygma\Trace\Events\ChainVerificationFailed;
use Zygma\Trace\Models\Activity;
use Zygma\Trace\Models\Audit;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use ValueError;

/**
 * Quien corta la cola y borra el archivo de cabezas deja una cadena íntegra y más
 * corta. Solo la delata una cabeza guardada en otro lado.
 */
final class CabezaGuardadaFueraTest extends DatabaseTestCase
{
    /** @return array<string, array{string, class-string<Audit|Activity>}> */
    public static function verificaciones(): array
    {
        return VerificarLasCadenasTest::verificaciones();
    }

    /** @param  class-string<Audit|Activity>  $modelo */
    #[DataProvider('verificaciones')]
    public function test_la_cola_cortada_con_el_archivo_borrado_la_delata_la_cabeza_de_fuera(string $comando, string $modelo): void
    {
        [, , $ultima] = $this->tresFilas($modelo);
        $this->artisan($comando)->assertSuccessful();
        $cabeza = "{$ultima->getKey()}:{$ultima->hash}";
        $this->artisan($comando, ['--head' => $cabeza])->assertSuccessful();

        $this->borrar($ultima);
        $this->borrarElArchivoDeCabezas($modelo);

        Event::fake([ChainVerificationFailed::class]);
        $this->artisan($comando, ['--head' => $cabeza, '--strict' => true])
            ->expectsOutputToContain("Falta o cambió el registro {$ultima->getKey()}, la cabeza que se guardó fuera.")
            ->expectsOutputToContain('Puede ser que se borrara la cola, que se restaurara un respaldo anterior a esa cabeza, que la cabeza sea de otra base o que esté mal copiada.')
            ->assertExitCode(1);
        $this->assertNull($modelo::lastHead(), 'La cadena cortada no deja una cabeza que la siguiente pasada dé por buena.');
        Event::assertDispatched(fn (ChainVerificationFailed $aviso): bool => [$aviso->chain, $aviso->reason, $aviso->row] === [$ultima->getTable(), ChainFailure::LostExternalHead, (string) $ultima->getKey()]);

        // Sin ella no se nota: por eso existe.
        $this->artisan($comando)->assertSuccessful();
    }

    /** @param  class-string<Audit|Activity>  $modelo */
    #[DataProvider('verificaciones')]
    public function test_una_cabeza_vieja_sigue_valiendo_y_una_con_otro_hash_no(string $comando, string $modelo): void
    {
        [$primera, $segunda, $ultima] = $this->tresFilas($modelo);

        // Lo que respalda es hasta ella: lo que siga pudo perder la cola sin que esta lo note.
        $this->artisan($comando, ['--head' => strtoupper("{$primera->getKey()}:{$primera->hash}")])
            ->expectsOutputToContain("La cabeza de fuera respalda hasta el registro {$primera->getKey()}, que no es el último: de lo que sigue no dice nada.")
            ->assertSuccessful();
        $this->artisan($comando, ['--head' => "{$ultima->getKey()}:{$ultima->hash}"])
            ->expectsOutputToContain('La cabeza de fuera es la última fila: respalda la cadena entera.')
            ->assertSuccessful();
        $this->artisan($comando, ['--head' => "{$segunda->getKey()}:{$primera->hash}"])
            ->expectsOutputToContain('Puede ser que la cadena se reescribiera')
            ->assertExitCode(1);
    }

    /** @param  class-string<Audit|Activity>  $modelo */
    #[DataProvider('verificaciones')]
    public function test_en_estricto_una_cadena_con_filas_necesita_una_cabeza_anterior(string $comando, string $modelo): void
    {
        $this->artisan($comando, ['--strict' => true])->assertSuccessful();
        $this->tresFilas($modelo);

        Event::fake([ChainVerificationFailed::class]);
        $this->artisan($comando, ['--strict' => true])
            ->expectsOutputToContain('no hay ninguna cabeza guardada')
            ->expectsOutputToContain("Antes de darla por buena, comprueba la última que guardaste fuera: {$comando} --head=<registro>:<hash>")
            ->doesntExpectOutputToContain('sin --strict')
            ->assertExitCode(1);
        Event::assertDispatched(fn (ChainVerificationFailed $aviso): bool => $aviso->reason === ChainFailure::NoPreviousHead);
        $ultima = $modelo::query()->orderByDesc('id')->firstOrFail();
        $cabeza = "{$ultima->getKey()}:{$ultima->hash}";
        $this->artisan($comando, ['--strict' => true, '--head' => $cabeza])->expectsOutputToContain('La cabeza de fuera es la última fila')->assertFailed();

        $this->artisan($comando, ['--head' => $cabeza])->assertSuccessful();
        $this->artisan($comando, ['--strict' => true])->assertSuccessful();
    }

    /** @param  class-string<Audit|Activity>  $modelo */
    #[DataProvider('verificaciones')]
    public function test_una_cabeza_mal_escrita_no_acaba_en_integra_ni_en_silencio(string $comando, string $modelo): void
    {
        [$primera] = $this->tresFilas($modelo);
        Event::fake([ChainVerificationFailed::class]);
        Log::spy();
        $otra = $modelo === Audit::class ? (string) Str::uuid() : '1';

        foreach (['', 'hola', (string) $primera->getKey(), "{$primera->getKey()}:abc", "{$otra}:{$primera->hash}", ":{$primera->hash}", "{$primera->getKey()}:{$primera->hash}:x"] as $mala) {
            $this->artisan($comando, ['--head' => $mala])->expectsOutputToContain('La cabeza va como')->assertExitCode(2);
        }
        Event::assertDispatchedTimes(ChainVerificationFailed::class, 7);
        Event::assertDispatched(fn (ChainVerificationFailed $aviso): bool => [$aviso->chain, $aviso->reason, $aviso->row] === [$primera->getTable(), ChainFailure::UnreadableExternalHead, null]);
        Log::shouldHaveReceived('critical')->times(7);
        $this->assertNull($modelo::lastHead());
    }

    /** @param  class-string<Audit|Activity>  $modelo */
    #[DataProvider('verificaciones')]
    public function test_una_cadena_rota_y_una_cabeza_perdida_tambien_avisan(string $comando, string $modelo): void
    {
        [, $segunda, $ultima] = $this->tresFilas($modelo);
        $this->artisan($comando)->assertSuccessful();
        $avisos = [];
        Event::listen(function (ChainVerificationFailed $aviso) use (&$avisos): void {
            $avisos[] = [$aviso->chain, $aviso->reason, $aviso->row];
        });

        $this->borrar($ultima);
        $this->artisan($comando)->assertFailed();
        $this->sinProteccion($segunda, fn (Connection $dueno) => $dueno->table($segunda->getTable())->where('id', $segunda->getKey())->update(['user_agent' => 'alterado']));
        $this->artisan($comando)->assertFailed();

        $this->assertSame([
            [$ultima->getTable(), ChainFailure::LostHead, $ultima->getKey()],
            [$ultima->getTable(), ChainFailure::BrokenLink, $segunda->getKey()],
        ], $avisos);
    }

    /** @param  class-string<Audit|Activity>  $modelo */
    #[DataProvider('verificaciones')]
    public function test_una_verificacion_que_se_detiene_por_un_error_tambien_avisa(string $comando, string $modelo): void
    {
        [$primera] = $this->tresFilas($modelo);
        config(['activity.chain.key' => '']);
        Event::fake([ChainVerificationFailed::class]);
        Log::spy();

        $error = $this->error(fn () => Artisan::call($comando));

        $this->assertStringContainsString('Falta AUDIT_CHAIN_KEY', (string) $error?->getMessage());
        Event::assertDispatchedTimes(ChainVerificationFailed::class, 1);
        Event::assertDispatched(fn (ChainVerificationFailed $aviso): bool => [$aviso->chain, $aviso->reason, $aviso->row] === [$primera->getTable(), ChainFailure::Interrupted, null]);
        Log::shouldHaveReceived('critical')->once();
        $this->assertNull($modelo::lastHead());
    }

    /** Si quien escucha falla, la cadena sigue rota: se dice, se sale con 1 y no parece otra cosa. */
    public function test_un_aviso_que_falla_no_tapa_la_cadena_rota(): void
    {
        Exceptions::fake();
        [, $segunda] = $this->tresFilas(Audit::class);
        $this->sinProteccion($segunda, fn (Connection $dueno) => $dueno->table('audits')->where('id', $segunda->getKey())->update(['user_agent' => 'alterado']));
        $razones = [];
        Event::listen(function (ChainVerificationFailed $aviso) use (&$razones): never {
            $razones[] = $aviso->reason;

            throw new RuntimeException('sin correo');
        });

        $this->artisan('audits:verify')->expectsOutputToContain('Cadena rota')->assertExitCode(1);

        $this->assertSame([ChainFailure::BrokenLink], $razones);
        Exceptions::assertReported(RuntimeException::class);
    }

    /** El tipo de un hecho entra en su sello: cambiarlo por uno que nadie registra es alterar la fila, no un error del comando. */
    public function test_un_hecho_con_un_tipo_que_nadie_registra_se_nombra_como_cualquier_fila_alterada(): void
    {
        [, $segunda] = $this->tresFilas(Activity::class);
        $this->sinProteccion($segunda, fn (Connection $dueno) => $dueno->table('activity_log')->where('id', $segunda->getKey())->update(['event' => 'inventado']));

        $this->artisan('activity:verify')
            ->expectsOutputToContain("Cadena rota en la actividad {$segunda->getKey()}.")
            ->expectsOutputToContain('evento   : inventado')
            ->assertExitCode(1);
    }

    /**
     * Quien altera la fila escribe lo que quiera en ella: `ESC [2J` borraría la pantalla con el aviso.
     *
     * @param  class-string<Audit|Activity>  $modelo
     */
    #[DataProvider('verificaciones')]
    public function test_lo_que_diga_la_fila_alterada_no_le_da_ordenes_a_la_terminal(string $comando, string $modelo): void
    {
        [, $segunda] = $this->tresFilas($modelo);
        $this->sinProteccion($segunda, fn (Connection $dueno) => $dueno->table($segunda->getTable())->where('id', $segunda->getKey())->update(['event' => "\e[2J\u{9B}2J<error>x"]));

        $this->assertSame(1, Artisan::call($comando));

        $salida = Artisan::output();
        $this->assertStringContainsString('Cadena rota', $salida);
        $this->assertStringContainsString('<error>x', $salida);
        $this->assertDoesNotMatchRegularExpression('/\e|\xC2\x9B/', $salida);
    }

    /** En MySQL el id de un hecho es texto, y también lo escribe quien altera la fila. */
    #[Group('solo-mysql')]
    public function test_el_id_de_un_hecho_alterado_tampoco(): void
    {
        [$primera] = $this->tresFilas(Activity::class);
        $this->sinProteccion($primera, fn (Connection $dueno) => $dueno->table('activity_log')->where('id', $primera->getKey())->update(['id' => "\e[2J<error>x"]));

        $this->assertSame(1, Artisan::call('activity:verify'));

        $salida = Artisan::output();
        $this->assertStringContainsString('Cadena rota en la actividad  [2J<error>x.', $salida);
        $this->assertStringNotContainsString("\e", $salida);
    }

    /** Leer lo que nadie registra es verificar; guardarlo dejaría para siempre una fila que nadie puede mostrar. */
    public function test_un_hecho_con_un_tipo_que_nadie_registra_no_se_guarda(): void
    {
        $this->assertInstanceOf(ValueError::class, $this->error(fn () => $this->hecho(['event' => 'inventado'])));
        config(['activity.kinds' => []]);
        $this->assertInstanceOf(ValueError::class, $this->error(fn () => $this->hecho(['event' => AccessActivity::Login])));
        $this->assertSame(0, Activity::query()->count());
    }

    /** Y si el módulo que lo traía se quitó, lo que se selló sigue como estaba. */
    public function test_los_hechos_de_un_modulo_que_ya_no_esta_siguen_integros(): void
    {
        $this->tresFilas(Activity::class);
        config(['activity.kinds' => []]);

        $this->artisan('activity:verify')->expectsOutputToContain('Cadena íntegra · 3')->assertSuccessful();
    }

    private function borrar(Model $fila): void
    {
        $this->sinProteccion($fila, fn (Connection $dueno) => $dueno->table($fila->getTable())->where('id', $fila->getKey())->delete());
    }

    /** @param  class-string<Model>  $modelo */
    private function borrarElArchivoDeCabezas(string $modelo): void
    {
        $archivo = 'chain-heads/'.(new $modelo)->getTable().'.jsonl';
        $this->assertTrue(Storage::disk('local')->delete($archivo));
        $this->assertNull($modelo::lastHead());
    }
}
