<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

use Zygma\Trace\Models\Audit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Cómo se llaman hoy los usuarios que hicieron los cambios. A cada uno se le
 * busca una vez.
 *
 * @internal
 */
final class ActorNames
{
    /** @var array<string, array<int|string, string|null>> por el tipo del usuario y su clave; null si ya no existe */
    private array $names = [];

    /**
     * Busca de una vez los que falten.
     *
     * @param  iterable<Audit>  $filas
     */
    public function load(iterable $filas): void
    {
        $faltan = [];

        foreach ($filas as $fila) {
            $tipo = (string) $fila->user_type;
            $id = (string) $fila->user_id;

            // Con `array_key_exists`: uno que ya no existe da null, y se buscaría otra vez.
            if ($fila->user_id !== null && ! array_key_exists($id, $this->names[$tipo] ?? [])) {
                $faltan[$tipo][$id] = null;
            }
        }

        foreach ($faltan as $tipo => $ids) {
            $this->names[$tipo] = ($this->names[$tipo] ?? []) + $this->find($tipo, array_map(strval(...), array_keys($ids))) + $ids;
        }
    }

    public function of(Audit $fila): ?string
    {
        $this->load([$fila]);

        return $this->names[(string) $fila->user_type][(string) $fila->user_id] ?? null;
    }

    /**
     * También los de la papelera. Sin eventos: un modelo que audita sus lecturas
     * ganaría una fila. Cada uno va por la clave que devuelve la base: MySQL encuentra
     * `Ab3` al preguntar por `aB3`, y ese es otro.
     *
     * @param  list<string>  $ids
     * @return array<int|string, string|null>
     */
    private function find(string $tipo, array $ids): array
    {
        $clase = Relation::getMorphedModel($tipo) ?? $tipo;

        if (! is_subclass_of($clase, Model::class)) {
            return [];
        }

        $usuario = new $clase;
        $atributo = (string) config('activity.actor.name_attribute', 'name');

        return $clase::withoutEvents(fn (): array => $usuario->newQueryWithoutScopes()
            ->whereKey((new AuditedFields($usuario))->possibleKeys($ids))
            ->get()
            // El nombre puede salir de una relación (`$this->profile->first_name`): se carga una vez para todos, y no una por usuario.
            ->withRelationshipAutoloading()
            ->mapWithKeys(function (Model $quien) use ($atributo): array {
                $nombre = $quien->getAttribute($atributo);

                return [(string) $quien->getKey() => is_scalar($nombre) ? (string) $nombre : null];
            })
            ->all());
    }
}
