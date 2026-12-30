<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

/** Si un registro existía en una fecha. Son tres casos y no un booleano: «no se sabe» no es «no existía». */
enum Existence: string
{
    case Yes = 'yes';

    /** Aún no se creaba o ya estaba borrado, también en la papelera. */
    case No = 'no';

    /**
     * Las filas no alcanzan: la fecha es anterior a la primera y esa no es un alta,
     * el registro desapareció después sin fila de borrado, o la fila que lo dice no
     * coincide con su sello.
     */
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Yes => 'existía',
            self::No => 'no existía',
            self::Unknown => 'no se sabe si existía',
        };
    }
}
