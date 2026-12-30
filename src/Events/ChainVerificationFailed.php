<?php

declare(strict_types=1);

namespace Zygma\Trace\Events;

use Carbon\CarbonImmutable;
use Zygma\Trace\Chain\ChainFailure;

/**
 * Una verificación encontró una cadena que no puede dar por buena.
 *
 *     Event::listen(ChainVerificationFailed::class, fn ($e) => $guardia->notify(new CadenaRota($e->chain, $e->reason)));
 *
 * El paquete no avisa a nadie: a quién y por dónde lo decide el anfitrión.
 */
final readonly class ChainVerificationFailed
{
    /**
     * @param  string  $chain  la tabla: `audits` o `activity_log`
     * @param  int|string|null  $row  la fila que no cuadra o que falta; null si lo que falta es una cabeza que comparar o si un error detuvo la verificación
     */
    public function __construct(
        public string $chain,
        public ChainFailure $reason,
        public CarbonImmutable $at,
        public int|string|null $row = null,
    ) {}
}
