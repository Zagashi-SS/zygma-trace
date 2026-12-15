<?php

declare(strict_types=1);

namespace Zygma\Trace\Diagnostics;

/**
 * Qué tan grave es lo que encontró una revisión de `activity:doctor`.
 */
enum Severity
{
    /** La revisión pasó. */
    case Ok;

    /** Algo que el motor no puede dar: se dice, y no cuenta contra la instalación. */
    case Note;

    /** Conviene arreglarlo, pero lo ya instalado funciona: nunca cambia el código de salida. */
    case Warning;

    /** La instalación está mal. En `production` da código de salida distinto de cero; fuera de ahí se muestra como aviso. */
    case Failure;
}
