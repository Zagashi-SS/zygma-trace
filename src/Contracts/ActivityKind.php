<?php

declare(strict_types=1);

namespace Zygma\Trace\Contracts;

use BackedEnum;

/**
 * Un tipo de hecho de la actividad, que trae el módulo al que pertenece.
 *
 * Lo cumple un enum respaldado por texto, registrado con `ActivityCatalog::kinds()`.
 */
interface ActivityKind extends BackedEnum
{
    public function label(): string;
}
