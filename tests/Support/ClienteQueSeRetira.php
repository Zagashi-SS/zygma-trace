<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support;

/**
 * Un modelo que decide en su `delete()`, como el usuario del boilerplate: si nadie
 * lo usa, la fila se borra de verdad; si alguien lo usa, se queda en la papelera.
 */
class ClienteQueSeRetira extends Cliente
{
    public static bool $enUso = false;

    #[\Override]
    public function delete(): ?bool
    {
        return self::$enUso || $this->isForceDeleting() ? parent::delete() : $this->forceDelete();
    }
}
