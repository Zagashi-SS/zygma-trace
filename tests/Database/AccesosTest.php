<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\Enums\AccessActivity;
use Zygma\Trace\Models\Activity;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Quién entró, cuándo, desde dónde y con qué, y quién restableció su
 * contraseña. Entrar, salir y fallar, encadenados, lo prueba la batería
 * (`BateriaDeAceptacionTest`); aquí quedan los casos que ella no cubre.
 */
class AccesosTest extends AnfitrionTestCase
{
    public function test_entrar_deja_quien_cuando_y_con_que(): void
    {
        $oscar = $this->usuario();

        $this->withHeader('User-Agent', 'Mozilla/5.0 (X11; Linux x86_64) Chrome/140.0')
            ->post('/entrar', ['email' => $oscar->email, 'password' => 'password'])
            ->assertContent('dentro');

        $acceso = Activity::sole();
        $this->assertSame(AccessActivity::Login, $acceso->event);
        $this->assertSame([$oscar->id, 'Oscar Prueba'], [$acceso->user_id, $acceso->user_name]);
        $this->assertSame('127.0.0.1', $acceso->ip);
        $this->assertStringContainsString('Chrome', (string) $acceso->user_agent);
        $this->assertSame(64, strlen((string) $acceso->session_hash));
        $this->assertTrue(Str::isUuid((string) $acceso->trace_id));
        $this->assertSame(['canal' => 'web'], $acceso->context);
    }

    public function test_el_nombre_sale_del_atributo_que_declare_el_anfitrion(): void
    {
        $oscar = $this->usuario();

        config(['activity.actor.name_attribute' => 'email']);
        $this->post('/entrar', ['email' => $oscar->email, 'password' => 'password']);

        config(['activity.actor.name_attribute' => 'no_existe']);
        $this->post('/entrar', ['email' => $oscar->email, 'password' => 'password']);

        $this->assertSame(['oscar@ejemplo.test', null], Activity::query()->orderBy('id')->pluck('user_name')->all());
    }

    /** Un acceso que no valida el tipo deja pasar un arreglo: el intento se anota igual, sin identificador. */
    public function test_un_intento_fallido_con_un_correo_que_no_es_texto_tambien_se_anota(): void
    {
        $this->post('/entrar', ['email' => ['alguien@ejemplo.test'], 'password' => 'mal'])->assertContent('fuera');

        $intento = Activity::sole();
        $this->assertSame(AccessActivity::LoginFailed, $intento->event);
        $this->assertSame(['canal' => 'web'], $intento->context);
    }

    /** Un usuario sin arroba, o una contraseña escrita en el campo equivocado, no deja nada legible. */
    public function test_un_intento_fallido_sin_arroba_solo_guarda_su_hash_y_el_dominio_tiene_tope(): void
    {
        $this->post('/entrar', ['email' => 'Oscar-Secreto', 'password' => 'mal']);
        $this->post('/entrar', ['email' => 'a@'.str_repeat('x', 1000).'.test', 'password' => 'mal']);

        [$sinArroba, $largo] = Activity::query()->orderBy('id')->get()->all();
        // En Postgres `jsonb` reordena las claves: se compara sin orden.
        $this->assertEquals(['canal' => 'web', 'identifier_hash' => hash('sha256', 'oscar-secreto')], $sinArroba->context);
        $this->assertSame(str_repeat('x', 255), $largo->context['identifier_domain']);
    }

    /** El canal de una ruta del anfitrión llega al hecho que dejó la petición. */
    public function test_el_hecho_lleva_el_canal_de_la_ruta_por_la_que_entro(): void
    {
        $oscar = $this->usuario();
        config(['activity.channels' => ['api/*' => 'app']]);
        Route::middleware('web')->post('/api/entrar', fn (Request $peticion): string => Auth::attempt($peticion->only('email', 'password')) ? 'dentro' : 'fuera');

        $this->post('/api/entrar', ['email' => $oscar->email, 'password' => 'password'])->assertContent('dentro');

        $this->assertSame(['canal' => 'app'], Activity::sole()->context);
    }

    public function test_restablecer_la_contrasena_deja_su_hecho(): void
    {
        $oscar = $this->usuario();

        event(new PasswordReset($oscar));

        $hecho = Activity::sole();
        $this->assertSame(AccessActivity::PasswordReset, $hecho->event);
        $this->assertSame([$oscar->id, 'Oscar Prueba'], [$hecho->user_id, $hecho->user_name]);
    }

    /** Apagado, que es como nace en producción hasta que el aviso de privacidad lo cubra. */
    public function test_apagado_no_registra_nada(): void
    {
        config(['activity.enabled' => false]);
        $oscar = $this->usuario();

        $this->post('/entrar', ['email' => $oscar->email, 'password' => 'password'])->assertContent('dentro');

        $this->assertSame(0, Activity::query()->count());
    }
}
