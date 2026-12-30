<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

/** Lo que valía un campo en una fecha y con qué certeza se dice. El motivo solo acompaña a `Unknown`. */
final readonly class FieldState
{
    public function __construct(
        public string $name,
        public mixed $value,
        public Certainty $certainty,
        public ?UnknownReason $reason = null,
    ) {}
}
