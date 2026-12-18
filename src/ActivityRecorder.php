<?php

declare(strict_types=1);

namespace Zygma\Trace;

use Zygma\Trace\Contracts\ActivityKind;
use Zygma\Trace\Jobs\RecordActivity;
use Zygma\Trace\Support\ActivityContext;
use Zygma\Trace\Support\Channel;
use Zygma\Trace\Support\Trace;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Anota una fila de actividad por la cola de `activity.queue`, con la petición que la provocó. */
class ActivityRecorder
{
    /**
     * El contexto lleva siempre `canal`: el de la petición que se le pasa, por
     * su ruta según `activity.channels`, como lleva su IP y su agente. Sin
     * ella, por dónde entró lo que lo anota: la ruta de la petición en curso,
     * `worker` o `cli:<comando>`.
     *
     * @param  array<string, mixed>  $extra  Lo propio del evento; se suma al contexto de la petición y a su canal, y les gana si repite una clave.
     * @param  Request|null  $peticion  La que lo provocó, cuando se anota desde un job y `request()` ya no es ella.
     * @param  Model|null  $sujeto  El registro del que trata el hecho.
     */
    public function record(ActivityKind $evento, ?Authenticatable $user, array $extra = [], ?Request $peticion = null, ?Model $sujeto = null): void
    {
        if (! config('activity.enabled')) {
            return;
        }

        $canal = $peticion === null ? Channel::current() : Channel::of($peticion);
        $peticion = ActivityContext::fromRequest($peticion ?? request());

        RecordActivity::dispatch([
            'user_id' => $user?->getAuthIdentifier(),
            'user_name' => $this->nombre($user),
            'event' => $evento->value,
            'subject_type' => $sujeto?->getMorphClass(),
            'subject_id' => $sujeto === null ? null : (string) $sujeto->getKey(),
            'ip' => $peticion['ip'],
            'user_agent' => $peticion['user_agent'],
            'session_hash' => $peticion['session_hash'],
            'trace_id' => Trace::current(),
            'context' => ['canal' => $canal, ...$peticion['context'], ...$extra],
            'occurred_at' => now(),
        ])->onQueue(config('activity.queue'));
    }

    /**
     * El nombre que se copia junto al id, leído del atributo que declare el
     * anfitrión en `activity.actor.name_attribute`: el paquete no conoce la
     * clase de sus usuarios.
     */
    private function nombre(?Authenticatable $user): ?string
    {
        $atributo = config('activity.actor.name_attribute', 'name');
        $nombre = is_string($atributo) && $atributo !== '' ? data_get($user, $atributo) : null;

        return is_scalar($nombre) ? (string) $nombre : null;
    }
}
