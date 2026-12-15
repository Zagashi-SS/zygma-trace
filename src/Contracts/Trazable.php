<?php

declare(strict_types=1);

namespace Zygma\Trace\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Un evento de dominio que la actividad graba por sí sola, lo emita quien lo emita.
 *
 * Lo escucha `RecordTrazableFact`; el evento lleva ids y resuelve lo demás al grabarse.
 */
interface Trazable
{
    public function activityKind(): ActivityKind;

    /** Quién lo hizo; null si fue el sistema. */
    public function actorId(): ?int;

    /** @return array<string, mixed> lo propio del hecho, como lo guarda la actividad */
    public function activityContext(): array;

    /** El registro del que trata. */
    public function activitySubject(): ?Model;
}
