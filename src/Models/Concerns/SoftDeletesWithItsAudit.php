<?php

declare(strict_types=1);

namespace Zygma\Trace\Models\Concerns;

use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * `SoftDeletes` con la restauración dentro de la misma transacción que su auditoría.
 *
 * owen-it audita la restauración en el evento `restored`, que llega después de
 * `save()`: envolver `save()` no la cubre.
 */
trait SoftDeletesWithItsAudit
{
    use SavesWithItsAudit, SoftDeletes {
        SoftDeletes::restore as private restoreOutsideTransaction;
    }

    public function restore(): bool
    {
        return $this->getConnection()->transaction(fn (): bool => (bool) $this->restoreOutsideTransaction());
    }
}
