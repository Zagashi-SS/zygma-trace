<?php

declare(strict_types=1);

namespace Zygma\Trace\Chain;

/** Por qué una verificación no dio por buena una cadena. */
enum ChainFailure: string
{
    /** Un eslabón no cuadra: lo guardado difiere de lo que se selló, en esa fila o antes de ella. */
    case BrokenLink = 'broken-link';

    /** Falta o cambió la cabeza que guardó la verificación anterior. */
    case LostHead = 'lost-head';

    /** Falta o cambió la cabeza guardada fuera, la de `--head`. */
    case LostExternalHead = 'lost-external-head';

    /** El `--head` no se entiende: no se comprobó nada. */
    case UnreadableExternalHead = 'unreadable-external-head';

    /** Con `--strict`: hay filas y ninguna verificación anterior dejó su cabeza. */
    case NoPreviousHead = 'no-previous-head';

    /** Un error la detuvo antes de terminar: de la cadena no se sabe nada. */
    case Interrupted = 'interrupted';
}
