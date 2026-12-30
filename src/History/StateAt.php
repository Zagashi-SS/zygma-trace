<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

use Carbon\CarbonImmutable;

/** Cómo estaba un registro en una fecha. */
final readonly class StateAt
{
    /**
     * @param  CarbonImmutable|null  $recordedSince  la primera fila de su historia; lo anterior a ella nunca es `Recorded`
     * @param  HistoryEntry|null  $lastEntry  la última fila hasta esa fecha: si no existía, dice si fue por un borrado
     * @param  list<FieldState>  $fields  vacía si no existía
     */
    public function __construct(
        public Existence $existed,
        public ?CarbonImmutable $recordedSince,
        public ?HistoryEntry $lastEntry,
        public array $fields,
    ) {}

    public function field(string $name): ?FieldState
    {
        return array_find($this->fields, fn (FieldState $campo): bool => $campo->name === $name);
    }
}
