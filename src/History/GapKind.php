<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

/** Dónde se nota que algo cambió sin dejar fila. */
enum GapKind: string
{
    /** Una fila encontró un valor distinto del que dejó la anterior. */
    case BetweenEntries = 'between-entries';

    /** El registro difiere hoy de lo último que se registró. */
    case CurrentRow = 'current-row';

    /** El registro ya no está y ninguna fila de borrado lo explica. */
    case MissingRow = 'missing-row';

    public function label(): string
    {
        return match ($this) {
            self::BetweenEntries => 'una fila encontró otro valor',
            self::CurrentRow => 'hoy difiere de lo último registrado',
            self::MissingRow => 'ya no está y ningún borrado lo explica',
        };
    }
}
