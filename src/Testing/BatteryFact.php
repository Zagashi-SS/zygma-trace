<?php

declare(strict_types=1);

namespace Zygma\Trace\Testing;

use Zygma\Trace\Contracts\ActivityKind;

/**
 * El tipo de hecho que anota la batería de aceptación: el que traen sus
 * vectores de hash. Solo se registra mientras ella corre.
 */
enum BatteryFact: string implements ActivityKind
{
    case ContactsImported = 'contacts_imported';

    public function label(): string
    {
        return 'Hecho de la batería de aceptación';
    }
}
