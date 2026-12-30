<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

/** De dónde sale el valor que tenía un campo en una fecha. */
enum Certainty: string
{
    /** Lo dice una fila de esa fecha o anterior, y nada posterior la contradice. */
    case Recorded = 'recorded';

    /** Ninguna fila anterior lo dice, pero el primer cambio posterior encontró ese valor. */
    case Inferred = 'inferred';

    /** No se puede saber. El valor es nulo y nunca se rellena con el de hoy. */
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Recorded => 'registrado',
            self::Inferred => 'deducido',
            self::Unknown => 'no se sabe',
        };
    }
}
