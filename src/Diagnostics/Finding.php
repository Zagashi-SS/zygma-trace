<?php

declare(strict_types=1);

namespace Zygma\Trace\Diagnostics;

/**
 * Lo que encontró una revisión de `activity:doctor`: qué tan grave es y un
 * mensaje que dice qué falta y cómo arreglarlo.
 */
final readonly class Finding
{
    public function __construct(public Severity $severity, public string $message) {}

    public static function ok(string $mensaje): self
    {
        return new self(Severity::Ok, $mensaje);
    }

    public static function failure(string $mensaje): self
    {
        return new self(Severity::Failure, $mensaje);
    }
}
