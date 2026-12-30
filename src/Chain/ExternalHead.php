<?php

declare(strict_types=1);

namespace Zygma\Trace\Chain;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Una cabeza guardada fuera del servidor, como la del correo de `chains:send-heads`.
 *
 * Es lo único que delata un corte de la cola cuando también se borró el archivo
 * de cabezas: lo que queda sigue siendo una cadena íntegra, solo que más corta.
 */
final readonly class ExternalHead
{
    /** @param  class-string<Model>  $model  la cadena: un modelo que usa `ChainsItsHash` */
    private function __construct(private string $model, public string $id, public string $hash) {}

    /**
     * @param  class-string<Model>  $model
     *
     * @throws InvalidArgumentException si no tiene la forma `registro:hash` de esa cadena
     */
    public static function parse(string $model, string $text): self
    {
        [$id, $hash] = [...explode(':', strtolower(trim($text)), 2), ''];
        $esEntera = (new $model)->getKeyType() === 'int';

        if (preg_match('/^[0-9a-f]{64}\z/', $hash) !== 1 || ! ($esEntera ? preg_match('/^\d{1,18}\z/', $id) === 1 : Str::isUuid($id))) {
            throw new InvalidArgumentException('La cabeza va como '.($esEntera ? '<registro>' : '<uuid>').':<hash de 64 caracteres>, tal como la manda `chains:send-heads`.');
        }

        return new self($model, $id, $hash);
    }

    /** Qué pasó con esa fila, o null si sigue idéntica. */
    public function problem(): ?string
    {
        $filas = ($this->model)::query();
        $clave = $filas->getModel()->getKeyName();
        $hash = $filas->clone()->whereKey($this->id)->value('hash');

        return match (true) {
            is_string($hash) && hash_equals($hash, $this->hash) => null,
            $hash !== null => 'Está, con otro contenido. Puede ser que la cadena se reescribiera desde ahí o antes, que se restaurara un respaldo anterior y se siguiera escribiendo encima, que la cabeza sea de otra base o que esté mal copiada.',
            $filas->clone()->where($clave, '>', $this->id)->exists() => 'No está, y hay filas posteriores. Puede ser que se borrara y la cadena se volviera a armar sin ella, que la cabeza sea de otra base o que esté mal copiada.',
            default => 'La cadena termina antes de ella. Puede ser que se borrara la cola, que se restaurara un respaldo anterior a esa cabeza, que la cabeza sea de otra base o que esté mal copiada.',
        };
    }
}
