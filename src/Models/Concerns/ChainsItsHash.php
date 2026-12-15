<?php

declare(strict_types=1);

namespace Zygma\Trace\Models\Concerns;

use Zygma\Trace\Engines\Engine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Encadena cada fila nueva con el hash de la anterior.
 *
 * Alterar o borrar una fila rompe el hash de todo lo que sigue, y
 * `verifyChain()` lo detecta. El eslabón anterior se lee bajo un candado por
 * cadena, que pone la pieza de cada motor (`Engine::previousHash()`): sin él,
 * dos altas simultáneas se encadenaban al mismo padre y la cadena quedaba
 * bifurcada.
 *
 * Quien lo use declara `computeHash()` y tiene las columnas `hash` y
 * `previous_hash`.
 *
 * @phpstan-require-extends Model
 */
trait ChainsItsHash
{
    /** El hash de esta fila a partir de su contenido y del eslabón anterior. */
    abstract public function computeHash(?string $previous): string;

    public static function bootChainsItsHash(): void
    {
        static::creating(function (self $model): void {
            // Los timestamps se ponen después de este evento y el hash incluye
            // la fecha: se fija aquí o la verificación no cuadraría.
            if ($model->usesTimestamps()) {
                $model->setAttribute('created_at', $model->getAttribute('created_at') ?? now());
                $model->setAttribute('updated_at', $model->getAttribute('updated_at') ?? $model->getAttribute('created_at'));
            }

            $previous = app(Engine::class)->previousHash($model);

            $model->previous_hash = $previous;
            $model->hash = $model->computeHash($previous);
        });
    }

    /**
     * El alta va en su propia transacción: el candado de `creating` dura hasta
     * el commit, así que la siguiente fila espera a que esta exista.
     *
     * @param  Builder<static>  $query
     */
    protected function performInsert(Builder $query): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::performInsert($query));
    }

    /**
     * Recorre la cadena en orden y recalcula cada eslabón.
     *
     * @return array{checked: int, broken: ?static, head: ?string}
     */
    public static function verifyChain(): array
    {
        $previous = null;
        $revisados = 0;
        $consulta = static::query();

        foreach ($consulta->orderBy($consulta->getModel()->getKeyName())->cursor() as $fila) {
            if ($fila->hash !== $fila->computeHash($previous) || $fila->previous_hash !== $previous) {
                return ['checked' => $revisados, 'broken' => $fila, 'head' => $previous];
            }

            $previous = $fila->hash;
            $revisados++;
        }

        return ['checked' => $revisados, 'broken' => null, 'head' => $previous];
    }

    /**
     * La llave de la huella. Vive en el entorno, no en la base: quien solo tiene
     * la base no puede recalcular la cadena ni falsificar una fila.
     */
    protected static function chainKey(): string
    {
        $llave = (string) config('activity.chain.key');

        if ($llave === '') {
            throw new RuntimeException('Falta AUDIT_CHAIN_KEY: sin ella no se puede encadenar ni verificar.');
        }

        return $llave;
    }

    /**
     * La cabeza que guardó la verificación anterior, si ya no está idéntica.
     *
     * Una cadena sin la cola sigue siendo consistente: lo que la delata es que
     * falte, o haya cambiado, la fila que la pasada anterior dio por buena.
     *
     * @return array{at: string, id: int|string, hash: string}|null
     */
    public static function lostHead(): ?array
    {
        $anterior = static::lastHead();

        if ($anterior === null || static::query()->whereKey($anterior['id'])->value('hash') === $anterior['hash']) {
            return null;
        }

        return $anterior;
    }

    /**
     * La última cabeza que guardó una verificación, o null si nunca corrió.
     *
     * @return array{at: string, id: int|string, hash: string, filas?: int}|null
     */
    public static function lastHead(): ?array
    {
        $disco = Storage::disk('local');
        $archivo = self::headFile();

        if (! $disco->exists($archivo)) {
            return null;
        }

        $lineas = array_filter(explode("\n", (string) $disco->get($archivo)));
        $ultima = $lineas === [] ? null : json_decode((string) end($lineas), true);

        return is_array($ultima) ? $ultima : null;
    }

    /** Guarda la cabeza actual fuera de la base, para que la siguiente pasada la exija. */
    public static function recordHead(int $filas): void
    {
        $consulta = static::query();
        $cabeza = $consulta->orderByDesc($consulta->getModel()->getKeyName())->first();

        if ($cabeza !== null) {
            Storage::disk('local')->append(self::headFile(), (string) json_encode([
                'at' => now()->toIso8601String(),
                'id' => $cabeza->getKey(),
                'hash' => $cabeza->hash,
                'filas' => $filas,
            ]));
        }
    }

    private static function headFile(): string
    {
        return 'chain-heads/'.static::query()->getModel()->getTable().'.jsonl';
    }
}
