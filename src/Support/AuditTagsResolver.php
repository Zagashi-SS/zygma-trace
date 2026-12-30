<?php

declare(strict_types=1);

namespace Zygma\Trace\Support;

use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Contracts\Resolver;

/**
 * Anota en `tags` el canal del cambio, su traza y, en la consola, quién corrió el comando. Un borrado de
 * verdad lleva además `borrado:definitivo`: owen-it registra igual el que va a la papelera y el que no.
 * Al final van el motivo y el agente que se declararon con `ChangeReason`.
 *
 * Las del modelo van antes del canal, y por eso se distinguen al leerlas aunque se llamen igual.
 */
class AuditTagsResolver implements Resolver
{
    public static function resolve(Auditable $auditable): string
    {
        $tags = ['canal:'.Channel::current()];

        if ($auditable->getAuditEvent() === 'deleted' && method_exists($auditable, 'isForceDeleting') && $auditable->isForceDeleting()) {
            $tags[] = 'borrado:definitivo';
        }

        // `tags` entra en el hash de la cadena: la traza queda sellada junto con el cambio.
        if (($traza = Trace::current()) !== null) {
            $tags[] = Trace::KEY.':'.$traza;
        }

        foreach (Channel::operator() as $clave => $valor) {
            $tags[] = $clave.':'.$valor;
        }

        return implode(',', ChangeReason::addTo(array_values($auditable->generateTags()), $tags));
    }
}
