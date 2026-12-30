<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

/** Quién hizo un cambio: un usuario del sistema o, si la fila no trae ninguno, la cuenta que corrió el comando. */
final readonly class Actor
{
    /**
     * @param  string|null  $type  el tipo del usuario, tal como quedó en la fila; null si fue un comando
     * @param  string|null  $id  su clave; null si fue un comando
     * @param  string|null  $name  cómo se llama hoy, o null si ya no existe: la fila guarda su clave, no su nombre
     */
    public function __construct(public ?string $type, public ?string $id, public ?string $name) {}
}
