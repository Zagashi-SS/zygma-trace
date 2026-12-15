<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\ChainRegistry;
use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Notifications\CabezasDeLaCadenaNotification;
use Zygma\Trace\Tests\Support\Consentimiento;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/** La cabeza de cada cadena registrada sale del servidor por correo. */
class CabezasFueraDelServidorTest extends DatabaseTestCase
{
    public function test_manda_la_cabeza_de_cada_cadena_registrada_incluida_la_del_anfitrion(): void
    {
        Notification::fake();
        config(['activity.chain.heads_to' => 'ancla@ejemplo.test']);
        $registro = $this->registro();
        $hecho = $this->hecho();
        $this->artisan('audits:verify')->assertSuccessful();
        $this->artisan('activity:verify')->assertSuccessful();
        $consentimiento = $this->cadenaDelAnfitrion();

        $this->artisan('chains:send-heads')
            ->expectsOutputToContain('Cabezas enviadas a ancla@ejemplo.test.')
            ->assertSuccessful();

        Notification::assertSentOnDemand(
            CabezasDeLaCadenaNotification::class,
            fn (CabezasDeLaCadenaNotification $aviso, array $canales, AnonymousNotifiable $destino): bool => $destino->routes['mail'] === 'ancla@ejemplo.test'
                && array_map(fn (?array $cabeza): ?string => $cabeza['hash'] ?? null, $aviso->cabezas) === [
                    'audits' => $registro->hash,
                    'activity_log' => $hecho->hash,
                    'consents' => $consentimiento->hash,
                ],
        );
    }

    public function test_sin_destino_avisa_no_manda_nada_y_sale_con_cero(): void
    {
        Notification::fake();
        config(['activity.chain.heads_to' => null]);

        $this->artisan('chains:send-heads')
            ->expectsOutputToContain('Sin AUDIT_HEADS_TO')
            ->assertExitCode(0);

        Notification::assertNothingSent();
    }

    /**
     * Lo que hace un anfitrión con una cadena suya: la crea y le da su candado
     * en una migración, la registra desde su provider y la verifica con su
     * propio comando, que guarda la cabeza.
     */
    private function cadenaDelAnfitrion(): Consentimiento
    {
        ChainRegistry::register(Consentimiento::class);

        return $this->comoDueno(function (Connection $dueno): Consentimiento {
            $dueno->getSchemaBuilder()->create('consents', function (Blueprint $tabla): void {
                $tabla->id();
                $tabla->string('texto');
                $tabla->char('previous_hash', 64)->nullable();
                $tabla->char('hash', 64)->nullable();
                $tabla->timestamps();
            });
            app(Engine::class)->registerChain($dueno, 'consents');

            $consentimiento = Consentimiento::create(['texto' => 'Acepto el aviso de privacidad.']);
            Consentimiento::recordHead(1);

            return $consentimiento;
        });
    }
}
