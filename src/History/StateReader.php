<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

use Carbon\CarbonImmutable;
use Zygma\Trace\Models\Audit;

/**
 * Arma cómo estaba un registro en una fecha. Recibe sus filas de la más vieja a la
 * más nueva con `read()`, y al final lo que hay hoy con `state()`.
 *
 * Las filas hasta la fecha dicen cómo quedó. Las de después, qué encontraron: eso
 * confirma lo dicho, lo contradice o deja deducir lo que nadie dijo.
 *
 * @internal
 */
final class StateReader
{
    private ?CarbonImmutable $recordedSince = null;

    /** Si su primera fila es un alta que coincide con su sello: antes de ella no existía. */
    private ?bool $startsWithCreation = null;

    private bool $isPastDate = false;

    private ?Audit $lastRow = null;

    /** Lo que dicen las filas hasta la fecha; null si todas fueron cambios. */
    private ?bool $wasAlive = null;

    /** Si solo dice que existía, o que no, una fila que no coincide con su sello. */
    private bool $existenceIsUnsealed = false;

    /** Si una fila de ese mismo segundo prueba que existía. */
    private bool $wasSeenThatSecond = false;

    /** @var array<string, mixed> lo que dejaron las filas hasta la fecha */
    private array $values = [];

    /** @var array<string, bool> si la fila que dice el valor no coincide con su sello */
    private array $valueIsUnsealed = [];

    /** @var array<string, mixed> lo que dejaron las filas de ese mismo segundo: ellas son la prueba, y lo que vino después no las desmiente */
    private array $settled = [];

    /** El alta, el borrado o la restauración que siguió. */
    private ?string $nextStay = null;

    /** Si después hubo algún cambio, que prueba que seguía ahí. */
    private bool $changedLater = false;

    /** Si después se dio de alta otro con la misma clave: lo que sigue no habla de este. */
    private bool $wasReplaced = false;

    /** @var array<string, mixed> lo que encontró el primer cambio posterior de cada campo */
    private array $found = [];

    /** @var array<string, bool> si la fila que lo encontró no coincide con su sello */
    private array $foundIsUnsealed = [];

    /** @var array<string, mixed> los campos que ya menciona una fila posterior: ni la siguiente ni lo de hoy dicen nada de ellos */
    private array $closed = [];

    public function __construct(
        private readonly CarbonImmutable $date,
        private readonly AuditedFields $fields,
        private readonly EntryReader $reader,
    ) {}

    /** @return bool si las que siguen todavía hablan de este registro */
    public function read(Audit $fila): bool
    {
        if ($fila->created_at === null) {
            return true;
        }

        $this->recordedSince ??= CarbonImmutable::instance($fila->created_at);
        $this->startsWithCreation ??= $fila->event === 'created' && HistoryEntry::isSealed($fila);
        // Desde la primera posterior, todas lo son: si el reloj se atrasó, manda el orden de la cadena.
        $this->isPastDate = $this->isPastDate || $fila->created_at->greaterThan($this->date);

        if (! $this->isPastDate) {
            $this->lastRow = $fila;
        }
        if (in_array($fila->event, EntryReader::LIFECYCLE, true)) {
            $this->isPastDate ? $this->readLater($fila) : $this->readEarlier($fila);
        }

        return ! $this->wasReplaced;
    }

    /** @param  array<string, mixed>|null  $actual  la fila de negocio en crudo, o null si no está */
    public function state(?array $actual): StateAt
    {
        $actual = $this->wasReplaced ? null : $actual;
        $existia = $this->existence($actual);

        return new StateAt(
            existed: $existia,
            recordedSince: $this->recordedSince,
            lastEntry: $this->lastRow === null ? null : $this->reader->entry($this->lastRow),
            fields: $existia === Existence::No ? [] : $this->fieldStates($actual ?? []),
        );
    }

    private function readEarlier(Audit $fila): void
    {
        $quedo = (array) $fila->new_values;
        $rota = ! HistoryEntry::isSealed($fila);

        $this->existenceIsUnsealed = match (true) {
            $fila->event !== 'updated', $this->wasAlive === null => $rota,
            // Un cambio con su sello prueba que estaba, aunque el alta no coincida con el suyo.
            default => $this->existenceIsUnsealed && ($rota || ! $this->wasAlive),
        };

        if ($fila->event !== 'updated') {
            $this->wasAlive = $fila->event !== 'deleted';
        }
        if ($fila->event === 'created') {
            $this->values = $this->valueIsUnsealed = [];
        }

        $this->values = [...$this->values, ...$quedo];
        $this->valueIsUnsealed = [...$this->valueIsUnsealed, ...array_map(fn (): bool => $rota, $quedo)];

        if ($fila->created_at?->getTimestamp() === $this->date->getTimestamp()) {
            $this->settled += $quedo;
            $this->wasSeenThatSecond = $fila->event !== 'deleted' && ! $rota;
        }
    }

    private function readLater(Audit $fila): void
    {
        if ($fila->event === 'updated') {
            $this->changedLater = true;
        } else {
            $this->nextStay ??= $fila->event;
        }
        if ($fila->event === 'created') {
            $this->wasReplaced = true;

            return;
        }

        $rota = ! HistoryEntry::isSealed($fila);
        $nuevos = array_diff_key((array) $fila->old_values, $this->closed);
        $this->found += $nuevos;
        $this->foundIsUnsealed += array_map(fn (): bool => $rota, $nuevos);
        $this->closed += $this->found + (array) $fila->new_values;
    }

    /**
     * Si existía, con lo que dejaron las filas hasta la fecha y sin que lo que vino
     * después lo contradiga.
     *
     * @param  array<string, mixed>|null  $actual
     */
    private function existence(?array $actual): Existence
    {
        if ($this->lastRow === null) {
            return $this->startsWithCreation === true ? Existence::No : Existence::Unknown;
        }
        if ($this->existenceIsUnsealed) {
            return Existence::Unknown;
        }

        // Con puros cambios, que sí: algo había que cambiar.
        $existia = $this->wasAlive ?? true;

        if ($existia && $this->wasSeenThatSecond) {
            return Existence::Yes;
        }

        $existeHoy = $this->isAlive($actual);
        $contradicho = match ($this->nextStay) {
            // Uno de la papelera también se borra: al borrarlo de verdad.
            'deleted' => false,
            'created', 'restored' => $existia,
            default => $existia ? ! $this->changedLater && ! $existeHoy : $existeHoy,
        };

        return match (true) {
            $contradicho => Existence::Unknown,
            $existia => Existence::Yes,
            default => Existence::No,
        };
    }

    /** @param  array<string, mixed>|null  $actual */
    private function isAlive(?array $actual): bool
    {
        $papelera = $this->fields->trashColumn();

        return $actual !== null && ($papelera === null || $actual[$papelera] === null);
    }

    /**
     * @param  array<string, mixed>  $actual
     * @return list<FieldState>
     */
    private function fieldStates(array $actual): array
    {
        $auditados = array_fill_keys($this->fields->audited(), true);
        $encontrados = array_diff_key($this->found, $this->settled);
        // Lo de hoy solo dice algo de un campo que se audita y que ninguna fila posterior menciona.
        $actuales = array_diff_key(array_intersect_key($actual, $auditados), $this->closed, $this->settled);

        return array_map(
            fn (int|string $campo): FieldState => $this->fieldState((string) $campo, $encontrados[$campo] ?? null, $actuales),
            array_keys($auditados + $this->values + $encontrados),
        );
    }

    /**
     * @param  mixed  $hallado  null si no consta: owen-it también lo escribe cuando el atributo no estaba cargado
     * @param  array<string, mixed>  $actuales
     */
    private function fieldState(string $campo, mixed $hallado, array $actuales): FieldState
    {
        $dicho = array_key_exists($campo, $this->values);
        $valor = $this->values[$campo] ?? null;
        $rota = $dicho ? $this->valueIsUnsealed[$campo] : $hallado !== null && $this->foundIsUnsealed[$campo];
        $difiere = $dicho && (
            ($hallado !== null && ! $this->fields->same($campo, $valor, $hallado))
            || (array_key_exists($campo, $actuales) && ! $this->fields->same($campo, $valor, $actuales[$campo]))
        );
        $motivo = match (true) {
            $this->fields->withholds($campo, $valor, $hallado) => UnknownReason::Withheld,
            $rota => UnknownReason::BrokenSeal,
            $difiere => UnknownReason::Differs,
            ! $dicho && $hallado === null => UnknownReason::Unrecorded,
            default => null,
        };

        return match (true) {
            $motivo !== null => new FieldState($campo, null, Certainty::Unknown, $motivo),
            $dicho => new FieldState($campo, $valor, Certainty::Recorded),
            default => new FieldState($campo, $hallado, Certainty::Inferred),
        };
    }
}
