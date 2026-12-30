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
    /** Cuántas filas se traen cada vez al verificar. */
    private const int VERIFY_PAGE = 1000;

    /** El hash de esta fila a partir de su contenido y del eslabón anterior. */
    abstract public function computeHash(?string $previous): string;

    /**
     * El alta va en su propia transacción: el candado del eslabón anterior dura
     * hasta el commit, así que la siguiente fila espera a que esta exista.
     *
     * El eslabón se pone aquí y no en el evento `creating`: con los eventos
     * apagados, como en un seeder con `WithoutModelEvents`, la fila entraba sin
     * hash y la cadena quedaba rota desde ahí.
     *
     * @param  Builder<static>  $query
     */
    protected function performInsert(Builder $query): bool
    {
        return $this->getConnection()->transaction(function () use ($query): bool {
            // Laravel pone el id después, y el hash de un hecho lo incluye.
            if ($this->usesUniqueIds()) {
                $this->setUniqueIds();
            }

            // También los timestamps: sin fijar aquí la fecha, la verificación no cuadraría.
            if ($this->usesTimestamps()) {
                $this->setAttribute('created_at', $this->getAttribute('created_at') ?? now());
                $this->setAttribute('updated_at', $this->getAttribute('updated_at') ?? $this->getAttribute('created_at'));
            }

            $this->previous_hash = app(Engine::class)->previousHash($this);
            $this->hash = $this->computeHash($this->previous_hash);

            return parent::performInsert($query);
        });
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

        // Por partes y no con `cursor()`: PDO trae de una vez la respuesta entera, y la cadena no deja de crecer.
        foreach (static::query()->lazyById(self::VERIFY_PAGE) as $fila) {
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
