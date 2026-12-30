<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

/** Por qué no se sabe lo que valía un campo en una fecha. */
enum UnknownReason: string
{
    /** Ninguna fila lo menciona. */
    case Unrecorded = 'unrecorded';

    /** Es un secreto: el historial no lo enseña. */
    case Withheld = 'withheld';

    /** Una fila lo dice, pero lo siguiente que se encontró difiere: cambió sin dejar fila y no se sabe cuándo. */
    case Differs = 'differs';

    /** La fila que lo dice no coincide con su sello: no respalda nada. */
    case BrokenSeal = 'broken-seal';

    public function label(): string
    {
        return match ($this) {
            self::Unrecorded => 'ninguna fila lo menciona',
            self::Withheld => 'el historial no lo enseña',
            self::BrokenSeal => 'la fila que lo dice no coincide con su sello',
            self::Differs => 'después apareció con otro valor sin una fila que lo explique',
        };
    }
}
