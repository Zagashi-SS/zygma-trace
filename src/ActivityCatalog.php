<?php

declare(strict_types=1);

namespace Zygma\Trace;

use Zygma\Trace\Contracts\ActivityKind;
use Zygma\Trace\Contracts\DescribesAuditedState;
use Zygma\Trace\Models\Audit;
use ValueError;

/**
 * Lo que cada módulo le da a la actividad desde su provider: sus tipos de hecho,
 * cómo se nombran sus registros auditados, cómo quedaron tras un cambio y qué
 * componentes anotan intenciones. El paquete lo lee de aquí sin conocerlos.
 */
final class ActivityCatalog
{
    /** @param  class-string<ActivityKind>  ...$enums */
    public static function kinds(string ...$enums): void
    {
        config(['activity.kinds' => array_values(array_unique([...config('activity.kinds', []), ...$enums]))]);
    }

    /** @param  array<class-string, string>  $sujetos  la clase del modelo => cómo se nombra en una frase («el contacto») */
    public static function subjects(array $sujetos): void
    {
        config(['activity.subjects' => [...config('activity.subjects', []), ...$sujetos]]);
    }

    /** @param  class-string<DescribesAuditedState>  $clase */
    public static function snapshot(string $clase): void
    {
        config(['activity.snapshots' => array_values(array_unique([...config('activity.snapshots', []), $clase]))]);
    }

    /** Los componentes de Livewire cuyas llamadas y cambios se anotan, por el inicio de su namespace. */
    public static function intents(string $namespace): void
    {
        config(['activity.intents.modulos' => array_values(array_unique([...config('activity.intents.modulos', []), $namespace]))]);
    }

    /** @return list<ActivityKind> todos los tipos de hecho registrados */
    public static function all(): array
    {
        return array_merge(...array_map(fn (string $enum): array => $enum::cases(), config('activity.kinds', [])));
    }

    /** El tipo de un valor guardado; falla como el cast de un enum si ningún módulo lo trae. */
    public static function find(string $valor): ActivityKind
    {
        foreach (config('activity.kinds', []) as $enum) {
            if (($tipo = $enum::tryFrom($valor)) !== null) {
                return $tipo;
            }
        }

        throw new ValueError("Ningún módulo registra el hecho {$valor}.");
    }

    /** @return array<class-string, string> */
    public static function sujetos(): array
    {
        return config('activity.subjects', []);
    }

    /** @return list<array<string, mixed>>|null cómo quedó el registro, si algún módulo lo describe */
    public static function comoQuedo(Audit $fila): ?array
    {
        foreach (config('activity.snapshots', []) as $clase) {
            if (($filas = app($clase)->filas($fila)) !== null) {
                return $filas;
            }
        }

        return null;
    }
}
