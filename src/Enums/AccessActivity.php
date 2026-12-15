<?php

declare(strict_types=1);

namespace Zygma\Trace\Enums;

use Zygma\Trace\Contracts\ActivityKind;

/**
 * Los hechos de acceso, que el paquete anota por sí solo a partir de los
 * eventos de Laravel. Los demás tipos de hecho los trae cada anfitrión.
 */
enum AccessActivity: string implements ActivityKind
{
    case Login = 'login';
    case Logout = 'logout';
    case LoginFailed = 'login_failed';
    case PasswordReset = 'password_reset';

    public function label(): string
    {
        return match ($this) {
            self::Login => 'Inició sesión',
            self::Logout => 'Cerró sesión',
            self::LoginFailed => 'Intento fallido',
            self::PasswordReset => 'Restableció su contraseña',
        };
    }
}
