<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

use Carbon\CarbonImmutable;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\ChangeReason;
use Zygma\Trace\Support\Trace;
use Generator;

/**
 * Lee una fila de `audits` como una entrada de la historia.
 *
 * @internal
 */
final readonly class EntryReader
{
    /** Los eventos cuyos valores son los del registro. Uno propio de la app puede llevar cualquier cosa: se lista, pero no cuenta. */
    public const array LIFECYCLE = ['created', 'updated', 'deleted', 'restored'];

    public function __construct(private AuditedFields $fields, private ActorNames $names) {}

    /**
     * Varias filas, con los nombres de quienes las hicieron en una sola consulta.
     *
     * @param  iterable<Audit>  $filas
     * @return Generator<int, HistoryEntry>
     */
    public function entries(iterable $filas): Generator
    {
        $this->names->load($filas);

        foreach ($filas as $fila) {
            yield $this->entry($fila);
        }
    }

    public function entry(Audit $fila): HistoryEntry
    {
        $etiquetas = self::tags($fila);

        return new HistoryEntry(
            id: $fila->getKey(),
            at: $fila->created_at === null ? null : CarbonImmutable::instance($fila->created_at),
            actor: $this->actor($fila, $etiquetas),
            event: $fila->event,
            channel: $etiquetas['canal'] ?? null,
            trace: $etiquetas[Trace::KEY] ?? null,
            permanent: ($etiquetas['borrado'] ?? null) === 'definitivo',
            changes: $this->changes($fila),
            reason: self::decoded($etiquetas[ChangeReason::KEY] ?? null),
            agent: self::decoded($etiquetas[ChangeReason::AGENT] ?? null),
            audit: $fila,
        );
    }

    /**
     * Las etiquetas `clave:valor` que puso el paquete: las que van desde el último
     * `canal:`. Las del modelo, con `generateTags()`, van antes y dicen lo suyo
     * aunque se llamen igual: el `agente:` de una póliza es quien la vendió.
     *
     * @return array<string, string>
     */
    public static function tags(Audit $fila): array
    {
        $pares = [];
        $todas = explode(',', (string) $fila->tags);
        $canal = array_key_last(preg_grep('/^canal:/', $todas) ?: []);

        foreach ($canal === null ? [] : array_slice($todas, $canal) as $etiqueta) {
            [$clave, $valor] = [...explode(':', $etiqueta, 2), ''];
            $pares[$clave] = $valor;
        }

        return $pares;
    }

    /** @return list<FieldChange> */
    private function changes(Audit $fila): array
    {
        $antes = (array) $fila->old_values;
        $despues = (array) $fila->new_values;
        $cambios = [];

        foreach (array_keys($despues + $antes) as $campo) {
            $campo = (string) $campo;
            $oculto = $this->fields->withholds($campo, $antes[$campo] ?? null, $despues[$campo] ?? null);
            $cambios[] = new FieldChange(
                field: $campo,
                before: $oculto ? null : $antes[$campo] ?? null,
                after: $oculto ? null : $despues[$campo] ?? null,
                redacted: $oculto,
                beforeIsKnown: isset($antes[$campo]) || ($fila->event === 'deleted' && array_key_exists($campo, $antes)),
            );
        }

        return $cambios;
    }

    private static function decoded(?string $etiqueta): ?string
    {
        return $etiqueta === null ? null : mb_scrub(rawurldecode($etiqueta));
    }

    /** @param  array<string, string>  $etiquetas */
    private function actor(Audit $fila, array $etiquetas): ?Actor
    {
        if ($fila->user_id !== null) {
            return new Actor((string) $fila->user_type, (string) $fila->user_id, $this->names->of($fila));
        }

        return isset($etiquetas['usuario-so']) ? new Actor(null, null, $etiquetas['usuario-so']) : null;
    }
}
