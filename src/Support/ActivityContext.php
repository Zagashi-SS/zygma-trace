<?php

declare(strict_types=1);

namespace Zygma\Trace\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Lo que la petición dice de dónde y con qué se hizo una acción. */
class ActivityContext
{
    /** La llave de sesión que une acceso, navegación y salida: el login regenera el id. */
    public const SESSION_KEY = 'activity.session';

    /** La llave de esta sesión; la crea si falta, como en una sesión recordada que no pasó por el login. */
    public static function sessionKey(Request $request): string
    {
        $session = $request->session();

        if (! $session->has(self::SESSION_KEY)) {
            $session->put(self::SESSION_KEY, (string) Str::uuid());
        }

        return (string) $session->get(self::SESSION_KEY);
    }

    /**
     * IP, agente, sesión y ubicación de la petición actual.
     *
     * La ubicación sale de las cabeceras de `activity.context.location_headers`
     * (por defecto, las de Cloudflare) solo si la petición llegó por un proxy
     * de confianza: desde fuera de su red, cualquiera las inventa.
     *
     * @return array{ip: ?string, user_agent: ?string, session_hash: ?string, context: array<string, string>}
     */
    public static function fromRequest(Request $request): array
    {
        $ubicacion = [];

        if ($request->isFromTrustedProxy()) {
            $ubicacion = array_filter(array_map(
                fn (string $cabecera): string => Str::limit(mb_scrub((string) $request->header($cabecera), 'UTF-8'), 100, ''),
                config('activity.context.location_headers') ?? [],
            ));
        }

        $sesion = $request->hasSession() ? self::sessionKey($request) : null;

        return [
            'ip' => $request->ip(),
            'user_agent' => Str::limit(mb_scrub((string) $request->userAgent(), 'UTF-8'), 500, '') ?: null,
            'session_hash' => $sesion === null ? null : hash('sha256', (string) $sesion),
            'context' => $ubicacion,
        ];
    }
}
