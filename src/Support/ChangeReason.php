<?php

declare(strict_types=1);

namespace Zygma\Trace\Support;

use Closure;
use Illuminate\Log\Context\Repository;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use WeakMap;

/**
 * El motivo de un cambio y el agente que lo hizo, sellados con él en `tags`.
 *
 *     ChangeReason::during('Folio 4821: corrige el RFC', fn () => $contact->update([...]), agent: 'asistente-mcp');
 *
 * Lo declara quien llama: el paquete lo guarda y lo sella, no comprueba que sea
 * cierto. Va en el `Context` oculto, así que no sale en los logs.
 *
 * Un job que se despache dentro hereda el agente y no el motivo, que habla de lo
 * que hizo una persona y firmaría reintentos y consecuencias de días después. El
 * que lo necesite declara el suyo.
 */
final class ChangeReason
{
    public const string KEY = 'motivo';

    public const string AGENT = 'agente';

    /** Lo que cabe en `audits.tags`. */
    private const int LIMIT = 255;

    private const string CONTEXT = 'zygma_trace.';

    /** @var array{string, string|null}|null lo que declaró el `during()` que está corriendo en este proceso */
    private static ?array $running = null;

    /** @var WeakMap<object, true>|null los despachadores de eventos que ya avisan */
    private static ?WeakMap $watched = null;

    /**
     * Hace los cambios de `$changes` con este motivo. Al terminar, también con
     * una excepción, vuelve el que hubiera. Uno dentro de otro lo reemplaza, y
     * conserva su agente si no nombra otro.
     *
     * El motivo vale mientras corre `$changes`. Un cambio que se guarda después de
     * cerrarlo (con `defer()` o `DB::afterCommit()`) sale sin motivo, y también uno
     * hecho dentro si los eventos del modelo se emiten después, como con
     * `Event::defer()` por fuera. En esos casos, `during()` va adentro.
     *
     * @template T
     *
     * @param  Closure(): T  $changes
     * @return T
     *
     * @throws InvalidArgumentException si está vacío, no es UTF-8 o no cabe. Es aquí, antes de guardar nada: nunca se recorta.
     */
    public static function during(string $reason, Closure $changes, ?string $agent = null): mixed
    {
        $declarado = self::declared($reason, $agent);

        if (($problema = self::problem(...$declarado)) !== null) {
            throw new InvalidArgumentException($problema);
        }

        self::watchJobs();
        $anterior = [Context::getHidden(self::CONTEXT.self::KEY), Context::getHidden(self::CONTEXT.self::AGENT)];
        $corria = self::$running;
        self::$running = $declarado;
        self::put(...$declarado);

        try {
            return $changes();
        } finally {
            self::$running = $corria;
            self::put(...$anterior);
        }
    }

    /**
     * Si `during()` aceptaría este motivo ahora, con el mismo agente. Para que un
     * formulario lo diga en su campo en vez de toparse con la excepción:
     *
     *     'motivo' => ['bail', 'required', 'string', function (string $campo, string $valor, Closure $falla): void {
     *         if (! ChangeReason::fits($valor)) {
     *             $falla('El motivo es demasiado largo: acórtalo.');
     *         }
     *     }],
     */
    public static function fits(string $reason, ?string $agent = null): bool
    {
        return self::problem(...self::declared($reason, $agent)) === null;
    }

    /**
     * Las etiquetas de una fila, con el motivo y el agente si se declararon.
     *
     * Las que pone el modelo con `generateTags()` no se conocen al declarar. Si
     * por ellas no cabe, se guarda el cambio sin él y se reporta: que falte un
     * motivo no puede tumbar un guardado de negocio.
     *
     * @internal
     *
     * @param  list<string>  $delModelo
     * @param  list<string>  $delPaquete
     * @return list<string>
     */
    public static function addTo(array $delModelo, array $delPaquete): array
    {
        $motivo = Context::getHidden(self::CONTEXT.self::KEY);
        $agente = Context::getHidden(self::CONTEXT.self::AGENT);
        $suyas = self::tags(is_string($agente) ? $agente : null, is_string($motivo) ? $motivo : null);

        if ($suyas === []) {
            return [...$delModelo, ...$delPaquete];
        }

        $todas = [...$delModelo, ...(is_string($agente) ? self::withoutAgent($delPaquete) : $delPaquete), ...$suyas];

        if (mb_strlen(implode(',', $todas)) <= self::LIMIT) {
            return $todas;
        }

        report(new RuntimeException('El motivo o el agente declarado no cupo en `audits.tags` junto con las etiquetas del modelo: el cambio se guardó sin él.'));

        return [...$delModelo, ...$delPaquete];
    }

    /** @return array{string, string|null} el motivo y el agente como se guardan: sin espacios en las orillas, y con el agente de fuera si no se nombra otro */
    private static function declared(string $motivo, ?string $agente): array
    {
        $deFuera = Context::getHidden(self::CONTEXT.self::AGENT);

        return [Str::trim($motivo), $agente === null ? (is_string($deFuera) ? $deFuera : null) : Str::trim($agente)];
    }

    /** Por qué no se puede declarar, o null si sí. */
    private static function problem(string $motivo, ?string $agente): ?string
    {
        if (! mb_check_encoding($motivo, 'UTF-8') || ! mb_check_encoding((string) $agente, 'UTF-8')) {
            return 'El motivo o el agente no es texto UTF-8 válido.';
        }
        if ($motivo === '' || $agente === '') {
            return 'Un motivo o un agente vacío no dice nada: escríbelo o no lo declares.';
        }

        $ocupa = strlen(self::encode($motivo));
        $cabe = self::room($agente);

        return $ocupa <= $cabe ? null : "El motivo ocupa {$ocupa} y caben {$cabe}: acórtalo. Una letra con acento o una ñ cuenta por 6, y la coma, los dos puntos y el % por 3.";
    }

    /** Cuánto le queda al motivo, ya codificado, en la peor fila de este proceso: la de un borrado definitivo con traza. */
    private static function room(?string $agente): int
    {
        $operador = Channel::operator();
        $operador = array_map(fn (string $clave, string $valor): string => "{$clave}:{$valor}", array_keys($operador), $operador);

        return self::LIMIT - mb_strlen(implode(',', [
            'canal:'.Channel::current(),
            'borrado:definitivo',
            Trace::KEY.':'.str_repeat('0', 36),
            ...($agente === null ? $operador : self::withoutAgent($operador)),
            ...self::tags($agente, ''),
        ]));
    }

    /** @return list<string> */
    private static function tags(?string $agente, ?string $motivo): array
    {
        return [
            ...($agente === null ? [] : [self::AGENT.':'.self::encode($agente)]),
            ...($motivo === null ? [] : [self::KEY.':'.self::encode($motivo)]),
        ];
    }

    /**
     * El texto en ASCII, para que el sello no dependa del juego de caracteres de la
     * base. Lo imprimible va tal cual, salvo lo que parte las etiquetas (`,` y `:`)
     * y el `%`. Se lee con `rawurldecode()`, que también lee lo que se selló cuando
     * los espacios iban codificados. Cambiarlo no recodifica lo ya sellado.
     */
    private static function encode(string $texto): string
    {
        return (string) preg_replace_callback('/[^\x20-\x7E]|[%,:]/', fn (array $byte): string => rawurlencode($byte[0]), $texto);
    }

    /**
     * @param  list<string>  $etiquetas
     * @return list<string>
     */
    private static function withoutAgent(array $etiquetas): array
    {
        return array_values(array_filter($etiquetas, fn (string $etiqueta): bool => ! str_starts_with($etiqueta, self::AGENT.':')));
    }

    private static function put(?string $motivo, ?string $agente): void
    {
        foreach ([self::KEY => $motivo, self::AGENT => $agente] as $clave => $valor) {
            $valor === null ? Context::forgetHidden(self::CONTEXT.$clave) : Context::addHidden(self::CONTEXT.$clave, $valor);
        }
    }

    /**
     * El motivo no viaja en el payload de un job. Y uno de la cola `sync`, que
     * corre aquí mismo y deja puesto su propio contexto, no se lo quita a lo que
     * falta guardar.
     */
    private static function watchJobs(): void
    {
        self::$watched ??= new WeakMap;
        $eventos = Event::getFacadeRoot();

        if (isset(self::$watched[$eventos])) {
            return;
        }

        self::$watched[$eventos] = true;
        Context::dehydrating(fn (Repository $copia) => $copia->forgetHidden(self::CONTEXT.self::KEY));
        Event::listen(function (JobAttempted $_): void {
            if (self::$running !== null) {
                self::put(...self::$running);
            }
        });
    }
}
