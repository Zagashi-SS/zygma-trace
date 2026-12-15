<?php

declare(strict_types=1);

namespace Zygma\Trace\Contracts;

use Zygma\Trace\Models\Audit;

/** Cómo quedó un registro justo después de un cambio auditado · lo da el módulo dueño del registro. */
interface DescribesAuditedState
{
    /** @return list<array<string, mixed>>|null null si el cambio no es de un registro suyo */
    public function filas(Audit $fila): ?array;
}
