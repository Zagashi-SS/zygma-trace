<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Zygma\Trace\Models\Audit;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

/**
 * La historia de un registro, leída de `audits`.
 *
 * Solo lee, y no autoriza: quién puede verla lo decide el anfitrión. El orden es
 * el de la cadena (`id`), no el de las fechas, que dependen del reloj del
 * servidor.
 *
 * `at()` y `gaps()` contestan las dos sobre un mismo presente, el de la primera
 * pregunta: para ver lo que se guardó después, se pide otro historial.
 */
final class RecordHistory
{
    /** Cuántas filas se traen cada vez: una historia larga no cabe entera en memoria. */
    private const int PAGE = 500;

    private readonly AuditedFields $fields;

    private readonly EntryReader $reader;

    /** @var array{int, array<string, mixed>|null}|null */
    private ?array $present = null;

    /** @param  Model  $model  uno vacío del mismo tipo, en su conexión y su tabla */
    private function __construct(private readonly Model $model, private readonly string $id)
    {
        $this->fields = new AuditedFields($model);
        $this->reader = new EntryReader($this->fields, new ActorNames);
    }

    public static function of(Model $record): self
    {
        return new self($record->newInstance(), (string) $record->getKey());
    }

    /**
     * La historia de un registro por su clave, aunque ya no exista.
     *
     * @param  string  $type  la clase del modelo o su alias
     */
    public static function for(string $type, int|string $id): self
    {
        $clase = Relation::getMorphedModel($type) ?? $type;

        if (! is_subclass_of($clase, Model::class)) {
            throw new InvalidArgumentException("«{$type}» no es un modelo ni el alias de uno: sin él no se sabe qué campos ocultar.");
        }

        return new self(new $clase, (string) $id);
    }

    /**
     * Filas sueltas de `audits`, de uno o de varios registros, leídas igual que
     * en la historia de cada uno. Para una pantalla que las lista por su cuenta.
     *
     * @param  iterable<Audit>  $audits
     * @return array<int|string, HistoryEntry> por la clave de la fila y en el mismo orden. Falta la de un tipo que ya no
     *                                         es un modelo: no se sabría qué campos ocultar.
     */
    public static function read(iterable $audits): array
    {
        $audits = [...$audits];
        $nombres = new ActorNames;
        $nombres->load($audits);
        $lectores = $entradas = [];

        foreach ($audits as $fila) {
            $tipo = (string) $fila->auditable_type;
            $clase = Relation::getMorphedModel($tipo) ?? $tipo;

            if (is_subclass_of($clase, Model::class)) {
                $lectores[$tipo] ??= new EntryReader(new AuditedFields(new $clase), $nombres);
                $entradas[$fila->getKey()] = $lectores[$tipo]->entry($fila);
            }
        }

        return $entradas;
    }

    /**
     * Lo que le pasó, de lo más nuevo a lo más viejo. Se lee por partes.
     *
     * @return LazyCollection<int, HistoryEntry>
     */
    public function entries(): LazyCollection
    {
        return LazyCollection::make(function (): Generator {
            foreach ($this->own($this->rows()->lazyByIdDesc(self::PAGE))->chunk(self::PAGE, false) as $parte) {
                yield from $this->reader->entries($parte);
            }
        })->values();
    }

    /**
     * Cómo estaba en una fecha.
     *
     * Solo afirma lo que dice una fila. Lo guardado tiene precisión de un
     * segundo, así que lo escrito en ese mismo segundo cuenta como ya pasado.
     *
     * @param  DateTimeInterface|string  $date  un texto sin zona se lee en la de la app
     */
    public function at(DateTimeInterface|string $date): StateAt
    {
        $fecha = is_string($date) ? CarbonImmutable::parse($date) : CarbonImmutable::instance($date);

        if ($fecha->isFuture()) {
            throw new InvalidArgumentException("El {$fecha->format('Y-m-d H:i:s P')} todavía no pasa: ninguna fila puede decir cómo estará.");
        }

        [$cabeza, $actual] = $this->present();
        $lector = new StateReader($fecha, $this->fields, $this->reader);

        foreach ($this->upTo($cabeza) as $fila) {
            if (! $lector->read($fila)) {
                break;
            }
        }

        return $lector->state($actual);
    }

    /**
     * Lo que cambió sin dejar fila: donde lo encontrado difiere de lo último
     * registrado. Del más viejo al más nuevo; lo que difiere hoy, al final.
     *
     * Un «antes» nulo no cuenta como hallazgo: owen-it lo escribe igual si el
     * campo estaba vacío que si el modelo se cargó sin él. Por eso no se nota, entre
     * dos filas, un campo que alguien vació por fuera y que otro guardado llenó
     * después; si sigue vacío hoy, sí.
     *
     * No mira los campos redactados, cifrados o que hoy no se auditan. Una
     * restauración no anota qué encontró, así que un cambio hecho en la papelera
     * antes de restaurar no se distingue del que guardó la propia restauración.
     *
     * @return LazyCollection<int, Gap>
     */
    public function gaps(): LazyCollection
    {
        return LazyCollection::make(function (): Generator {
            [$cabeza, $actual] = $this->present();
            $buscador = new GapFinder($this->fields, $this->reader);

            foreach ($this->upTo($cabeza) as $fila) {
                yield from $buscador->read($fila);
            }

            yield from $buscador->today($actual);
        })->values(); // Cada lista numera desde 0, y `all()` conserva las claves: sin renumerar, una pisa a la otra.
    }

    /**
     * La última fila de su historia y la fila de negocio de ese mismo momento.
     *
     * Se vuelve a preguntar por la última: si alguien guardó en medio, la fila de
     * negocio y su historia serían de dos momentos distintos y diferirían sin que
     * nadie hubiera cambiado nada por fuera.
     *
     * @return array{int, array<string, mixed>|null} la fila, o null si no está o no hay historia que contrastar
     */
    private function present(): array
    {
        return $this->present ??= $this->readPresent();
    }

    /** @return array{int, array<string, mixed>|null} */
    private function readPresent(): array
    {
        for ($intento = 1; ; $intento++) {
            $cabeza = $this->lastRowId();
            $actual = $cabeza === 0 ? null : $this->fields->currentRows([$this->id])[$this->id] ?? null;

            if ($intento === 3 || $this->lastRowId() === $cabeza) {
                return [$cabeza, $actual];
            }
        }
    }

    /**
     * La última fila de su historia, o 0 si no tiene.
     *
     * Con `+ 0` se busca entre las del registro. Con `max(id)` a secas, Postgres
     * prefiere recorrer la tabla desde el final hasta dar con una suya, y si hace
     * mucho que no cambia la lee entera.
     */
    private function lastRowId(): int
    {
        return (int) $this->rows()->max(new Expression('id + 0'));
    }

    /** @return Builder<Audit> */
    private function rows(): Builder
    {
        return Audit::query()
            ->where('auditable_type', $this->model->getMorphClass())
            ->where('auditable_id', $this->id);
    }

    /**
     * Sus filas hasta una, de la más vieja a la más nueva.
     *
     * @return LazyCollection<int, Audit>
     */
    private function upTo(int $cabeza): LazyCollection
    {
        return $this->own($this->rows()->where('id', '<=', $cabeza)->lazyById(self::PAGE));
    }

    /**
     * MySQL compara sin distinguir mayúsculas y Postgres sí: sin esto, dos claves
     * como `aB3` y `Ab3` mezclarían su historia en un motor y en el otro no.
     *
     * @param  LazyCollection<int, Audit>  $filas
     * @return LazyCollection<int, Audit>
     */
    private function own(LazyCollection $filas): LazyCollection
    {
        return $filas->filter(fn (Audit $fila): bool => (string) $fila->auditable_id === $this->id);
    }
}
