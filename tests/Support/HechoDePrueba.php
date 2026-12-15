<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support;

use Zygma\Trace\Contracts\ActivityKind;

/**
 * El tipo de hecho de un anfitrión en las pruebas: el que traen los vectores
 * de hash y no viene con el paquete.
 *
 * En un sistema de verdad los declara cada módulo y los registra con
 * `ActivityCatalog::kinds()`.
 */
enum HechoDePrueba: string implements ActivityKind
{
    case ContactsImported = 'contacts_imported';

    public function label(): string
    {
        return $this->value;
    }
}
