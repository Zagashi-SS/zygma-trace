<?php

declare(strict_types=1);

namespace Zygma\Trace\Support;

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;

/**
 * La traza de lo que está pasando: una petición, un job o un comando.
 *
 * Va en el `Context` visible, así que Laravel la copia a los jobs que se despachen
 * y a cada línea de log, y desde ahí la leen la auditoría y la actividad.
 */
final class Trace
{
    public const string KEY = 'traza';

    /** Abre una traza nueva aunque haya otra: una petición nunca continúa la anterior, ni en un proceso que sobrevive entre peticiones. */
    public static function start(): void
    {
        Context::add(self::KEY, (string) Str::uuid());
    }

    /** Abre una solo si no hay: un job conserva la que heredó de quien lo despachó. */
    public static function ensure(): void
    {
        if (! Context::has(self::KEY)) {
            self::start();
        }
    }

    public static function current(): ?string
    {
        $traza = Context::get(self::KEY);

        return is_string($traza) ? $traza : null;
    }
}
