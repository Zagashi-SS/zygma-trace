<?php

declare(strict_types=1);

namespace Zygma\Trace\Models\Concerns;

/**
 * El cambio y su registro de auditoría se guardan juntos o no se guarda ninguno.
 *
 * owen-it escribe la auditoría en los eventos del modelo, después del UPDATE o
 * el DELETE. Sin esta transacción, si la auditoría falla el cambio ya quedó
 * guardado sin rastro. Dentro de otra transacción se vuelve un savepoint.
 */
trait SavesWithItsAudit
{
    /** @param  array<string, mixed>  $options */
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::save($options));
    }

    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(fn (): ?bool => parent::delete());
    }
}
