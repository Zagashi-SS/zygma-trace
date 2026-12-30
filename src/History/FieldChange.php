<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

/**
 * Lo que una entrada dice de un campo, con los valores como están en la fila.
 *
 * Un alta no tiene `before` y un borrado no tiene `after`: ahí el nulo es que no
 * hay valor, no que estuviera vacío. En un cambio, un `before` nulo tampoco dice
 * que estuviera vacío: owen-it lo escribe igual si el modelo se cargó sin ese
 * campo. `beforeIsKnown` es falso en los tres casos en que no consta: alta,
 * restauración y ese nulo. Con `redacted` en verdadero los dos valores son nulos:
 * consta que el campo cambió, no de qué a qué.
 */
final readonly class FieldChange
{
    public function __construct(
        public string $field,
        public mixed $before,
        public mixed $after,
        public bool $redacted,
        public bool $beforeIsKnown,
    ) {}
}
