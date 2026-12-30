<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

/**
 * Un salto: lo que se encontró difiere de lo último registrado.
 *
 * Dice que falta una fila que lo explique, no quién fue ni con qué intención.
 * Casi siempre es un cambio que no pasó por el modelo: una consulta suelta, un
 * `query()->update()`, un guardado sin eventos. También lo da un guardado con una
 * copia vieja en memoria: el modelo anota como «antes» lo que él tenía, no lo que
 * había en la tabla.
 */
final readonly class Gap
{
    /**
     * @param  string|null  $field  null si lo que difiere es que el registro esté o no esté
     * @param  mixed  $expected  lo último registrado
     * @param  HistoryEntry|null  $since  la última fila que respalda lo esperado: el cambio fue después de ella
     * @param  HistoryEntry|null  $until  la fila que lo notó: el cambio fue antes de ella; null si se nota contra lo que hay hoy
     * @param  bool  $redacted  el campo no se enseña: difiere, y los dos valores van en nulo
     */
    public function __construct(
        public GapKind $kind,
        public ?string $field,
        public mixed $expected,
        public mixed $found,
        public ?HistoryEntry $since,
        public ?HistoryEntry $until = null,
        public bool $redacted = false,
    ) {}
}
