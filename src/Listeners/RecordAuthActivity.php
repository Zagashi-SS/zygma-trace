<?php

declare(strict_types=1);

namespace Zygma\Trace\Listeners;

use Zygma\Trace\ActivityRecorder;
use Zygma\Trace\Enums\AccessActivity;
use Zygma\Trace\Support\ActivityContext;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;

/** Anota accesos, salidas, intentos fallidos y restablecimientos. */
class RecordAuthActivity
{
    public function handleLogin(Login $event): void
    {
        if (request()->hasSession()) {
            request()->session()->put(ActivityContext::SESSION_KEY, (string) Str::uuid());
        }

        $this->record(AccessActivity::Login, $event->user);
    }

    public function handleLogout(Logout $event): void
    {
        $this->record(AccessActivity::Logout, $event->user);
    }

    /**
     * El correo intentado no se guarda en claro: su hash para agrupar y su
     * dominio para leer. Sin arroba no hay dominio: lo escrito puede ser un
     * usuario, o una contraseña en el campo equivocado, y solo queda su hash.
     */
    public function handleFailed(Failed $event): void
    {
        // Un acceso que no valida el tipo deja pasar un arreglo: se anota sin identificador.
        $correo = $event->credentials['email'] ?? '';
        $intento = is_string($correo) ? Str::lower(trim($correo)) : '';

        $this->record(AccessActivity::LoginFailed, $event->user, $intento === '' ? [] : array_filter([
            'identifier_hash' => hash('sha256', $intento),
            'identifier_domain' => str_contains($intento, '@') ? Str::limit(Str::after($intento, '@'), 255, '') : null,
        ]));
    }

    public function handlePasswordReset(PasswordReset $event): void
    {
        $this->record(AccessActivity::PasswordReset, $event->user);
    }

    /** @param  array<string, mixed>  $extra */
    private function record(AccessActivity $evento, ?Authenticatable $user, array $extra = []): void
    {
        app(ActivityRecorder::class)->record($evento, $user, $extra);
    }
}
