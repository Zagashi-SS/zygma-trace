<?php

declare(strict_types=1);

namespace Zygma\Trace\Support;

use OwenIt\Auditing\Contracts\AttributeRedactor;

/**
 * Lo que guarda la auditoría en lugar de un secreto: que había uno, no cuál.
 *
 * Sigue constando que se regeneró un token o se cambió una contraseña, sin que
 * una lectura de `audits` o un respaldo lo entreguen. Lo vacío se queda vacío.
 */
final class SecretRedactor implements AttributeRedactor
{
    public const MARCA = '[oculto]';

    public static function redact(mixed $value): string
    {
        return $value === null || $value === '' ? '' : self::MARCA;
    }
}
