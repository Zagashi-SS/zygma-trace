<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

use Zygma\Trace\Models\Audit;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Los saltos de todos los registros de un modelo que tienen historia, leídos por
 * lotes: ni una consulta por registro ni la tabla entera en memoria.
 *
 * @internal lo usa `audits:reconcile`
 */
final readonly class Reconciler
{
    /** Cuántos registros van en un lote. */
    private const int RECORDS = 100;

    /** Cuántas filas de un lote se traen cada vez: con pocas se repetiría la búsqueda de sus cien claves. */
    private const int ROWS = 2000;

    private AuditedFields $fields;

    private EntryReader $reader;

    /** @param  Model  $model  uno vacío del tipo que se revisa */
    public function __construct(private Model $model)
    {
        $this->fields = new AuditedFields($model);
        $this->reader = new EntryReader($this->fields, new ActorNames);
    }

    /**
     * Cada registro con sus saltos, también el que no tiene ninguno. Van en el orden
     * de su clave, que es el del índice.
     *
     * @return Generator<int, array{string, list<Gap>}>
     */
    public function records(): Generator
    {
        $ultima = null;

        do {
            $claves = $this->rows()
                ->when($ultima !== null, fn (Builder $filas): Builder => $filas->where('auditable_id', '>', $ultima))
                ->distinct()->orderBy('auditable_id')->limit(self::RECORDS)->pluck('auditable_id');
            $ultima = $claves->last();

            yield from $this->batch($claves->all());
        } while ($claves->count() === self::RECORDS);
    }

    /**
     * @param  list<int|string>  $claves
     * @return Generator<int, array{string, list<Gap>}>
     */
    private function batch(array $claves): Generator
    {
        // Por lote y no una vez por corrida: con la de hace un minuto, un cambio hecho mientras corre parecería uno sin fila.
        $cabeza = Audit::query()->max('id') ?? 0;
        $buscadores = $saltos = [];

        foreach ($this->rows()->whereIn('auditable_id', $claves)->where('id', '<=', $cabeza)->lazyById(self::ROWS) as $fila) {
            // La clave de la fila y no la que se pidió: MySQL cuenta `aB3` y `Ab3` como una sola, y devuelve las filas de las dos.
            $id = (string) $fila->auditable_id;
            $buscadores[$id] ??= new GapFinder($this->fields, $this->reader);
            $saltos[$id] ??= [];
            array_push($saltos[$id], ...$buscadores[$id]->read($fila));
        }

        $ids = array_map(strval(...), array_keys($buscadores));
        $actuales = $this->fields->currentRows($ids);
        // Las filas se escriben una por una, así que por debajo de la cabeza no aparece ninguna después.
        $movidos = $this->rows()->where('id', '>', $cabeza)->whereIn('auditable_id', $ids)->pluck('auditable_id', 'auditable_id');

        foreach ($ids as $id) {
            // Lo que alguien guardó en medio se lee aparte: su fila de negocio ya es de otro momento.
            yield [$id, $movidos->has($id)
                ? RecordHistory::for($this->model::class, $id)->gaps()->all()
                : [...$saltos[$id], ...$buscadores[$id]->today($actuales[$id] ?? null)]];
        }
    }

    /** @return Builder<Audit> */
    private function rows(): Builder
    {
        return Audit::query()->where('auditable_type', $this->model->getMorphClass());
    }
}
