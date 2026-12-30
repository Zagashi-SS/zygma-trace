<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

use Carbon\CarbonImmutable;
use Zygma\Trace\Models\Audit;

/** Una fila de `audits`, leída: cuándo, quién, qué pasó, por dónde y qué campos cambiaron. */
final class HistoryEntry
{
    /**
     * Si la fila coincide con su propio hash. No dice que la cadena esté
     * completa ni que las filas de al lado sean las que eran: eso lo dice
     * `audits:verify`, que la recorre entera.
     */
    public bool $sealMatches {
        get => self::isSealed($this->audit);
    }

    /**
     * @param  CarbonImmutable|null  $at  con precisión de un segundo; null solo en una fila metida por fuera sin fecha
     * @param  string|null  $channel  `web`, `mcp`, `worker`, `cli:<comando>`…; null en una fila anterior al paquete
     * @param  bool  $permanent  si la fila dice que se borró de verdad; un borrado sin canal no lo anotaba
     * @param  list<FieldChange>  $changes
     * @param  string|null  $reason  el que se declaró con `ChangeReason`: lo dice quien hizo el cambio, nadie lo comprobó
     * @param  string|null  $agent  el que se declaró, o `claude-code` si corrió el comando
     */
    public function __construct(
        public readonly int|string $id,
        public readonly ?CarbonImmutable $at,
        public readonly ?Actor $actor,
        public readonly string $event,
        public readonly ?string $channel,
        public readonly ?string $trace,
        public readonly bool $permanent,
        public readonly array $changes,
        public readonly ?string $reason,
        public readonly ?string $agent,
        private readonly Audit $audit,
    ) {}

    /** @internal */
    public static function isSealed(Audit $audit): bool
    {
        return $audit->hash !== null && hash_equals($audit->hash, $audit->computeHash($audit->previous_hash));
    }
}
