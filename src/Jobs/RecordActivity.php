<?php

declare(strict_types=1);

namespace Zygma\Trace\Jobs;

use Zygma\Trace\Models\Activity;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Escribe una fila de actividad fuera de la petición.
 *
 * Recibe los datos ya capturados y no modelos: en la cola no hay petición ni
 * sesión de donde sacarlos.
 */
class RecordActivity implements ShouldQueue
{
    use Queueable;

    /** @param  array<string, mixed>  $attributes */
    public function __construct(public readonly array $attributes) {}

    public function handle(): void
    {
        Activity::create($this->attributes);
    }
}
