<?php

declare(strict_types=1);

namespace Zygma\Trace;

use Zygma\Trace\Models\Concerns\ChainsItsHash;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Las cadenas de hashes del sistema. El paquete registra las dos suyas, la
 * auditoría y la actividad, y el anfitrión suma las que son suyas desde su
 * provider. `chains:send-heads` manda la cabeza de todas sin conocerlas.
 */
final class ChainRegistry
{
    /** @param  class-string<Model>  ...$models  Modelos que usan `ChainsItsHash`. */
    public static function register(string ...$models): void
    {
        // Aquí y no al mandar las cabezas: ahí fallaría de madrugada, y sin
        // correo para ninguna cadena.
        foreach ($models as $modelo) {
            if (! in_array(ChainsItsHash::class, class_uses_recursive($modelo), true)) {
                throw new InvalidArgumentException("{$modelo} no usa ChainsItsHash: no es una cadena.");
            }
        }

        config(['activity.chains' => [...config('activity.chains', []), ...$models]]);
    }

    /**
     * Cada cadena por el nombre de su tabla, que es también el del archivo
     * donde se guarda su cabeza.
     *
     * @return array<string, class-string<Model>>
     */
    public static function all(): array
    {
        $cadenas = [];

        foreach (config('activity.chains', []) as $modelo) {
            $cadenas[(new $modelo)->getTable()] = $modelo;
        }

        return $cadenas;
    }
}
