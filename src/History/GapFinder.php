<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\SecretRedactor;

/**
 * Busca los saltos de un registro. Recibe sus filas de la más vieja a la más
 * nueva con `read()`, y al final lo que hay hoy con `today()`.
 *
 * @internal
 */
final class GapFinder
{
    /** @var array<string, array{mixed, Audit}> lo último registrado de cada campo y la fila que lo dice */
    private array $expected = [];

    private ?Audit $lastRow = null;

    /** La última alta, borrado o restauración: la que dijo si el registro existía. */
    private ?Audit $lastStay = null;

    public function __construct(private readonly AuditedFields $fields, private readonly EntryReader $reader) {}

    /** @return list<Gap> los campos que esta fila encontró distintos de como los dejaron las anteriores */
    public function read(Audit $fila): array
    {
        if (! in_array($fila->event, EntryReader::LIFECYCLE, true)) {
            return [];
        }

        $this->lastRow = $fila;

        if ($fila->event !== 'updated') {
            $this->lastStay = $fila;
        }
        if ($fila->event === 'created') {
            $this->expected = [];
        }

        $comparables = $this->fields->comparable();
        $saltos = [];

        foreach (array_intersect_key((array) $fila->old_values, $comparables) as $campo => $antes) {
            if ($antes === null) {
                // No consta: owen-it también lo escribe cuando el atributo no estaba cargado.
                continue;
            }

            [$esperado, $dicha] = $this->expected[$campo] ?? [null, null];

            if ($dicha !== null && $this->differs($campo, $esperado, $antes)) {
                $saltos[] = $this->gap(GapKind::BetweenEntries, $campo, $esperado, $antes, $dicha, $fila);
                // Ya se dijo: contra lo de hoy sería contar dos veces el mismo cambio.
                unset($this->expected[$campo]);
            } elseif ($fila->event === 'deleted') {
                $this->expected[$campo] ??= [$antes, $fila];
            }
        }

        foreach (array_intersect_key((array) $fila->new_values, $comparables) as $campo => $despues) {
            $this->expected[$campo] = [$despues, $fila];
        }

        return $saltos;
    }

    /**
     * Lo que difiere hoy de lo último registrado.
     *
     * @param  array<string, mixed>|null  $actual  la fila de negocio en crudo, o null si no está
     * @return list<Gap>
     */
    public function today(?array $actual): array
    {
        if ($this->lastRow === null) {
            return [];
        }

        $borrado = $this->lastStay?->event === 'deleted';
        $etiquetas = $this->lastStay === null ? [] : EntryReader::tags($this->lastStay);
        $deVerdad = $borrado && ($this->fields->trashColumn() === null || ($etiquetas['borrado'] ?? null) === 'definitivo');

        if ($actual === null) {
            // Un borrado sin canal es anterior al paquete y no anotaba si fue de verdad.
            $explicado = $deVerdad || ($borrado && ! isset($etiquetas['canal']));

            return $explicado ? [] : [$this->gap(GapKind::MissingRow, null, null, null, $this->lastRow)];
        }
        if ($deVerdad) {
            // Volvió, o es otro con la misma clave: sus valores no se comparan.
            return [$this->gap(GapKind::CurrentRow, null, null, null, $this->lastRow)];
        }

        return [...$this->trashGap($actual, $borrado), ...$this->fieldGaps($actual)];
    }

    /**
     * Si entró o salió de la papelera sin una fila que lo diga.
     *
     * @param  array<string, mixed>  $actual
     * @return list<Gap>
     */
    private function trashGap(array $actual, bool $borrado): array
    {
        $papelera = $this->fields->trashColumn();

        if ($papelera === null || $this->lastStay === null || ($actual[$papelera] !== null) === $borrado) {
            return [];
        }

        return [$this->gap(GapKind::CurrentRow, $papelera, $borrado ? $this->lastStay->created_at?->toDateTimeString() : null, $actual[$papelera], $this->lastStay)];
    }

    /**
     * @param  array<string, mixed>  $actual
     * @return list<Gap>
     */
    private function fieldGaps(array $actual): array
    {
        $saltos = [];

        foreach ($this->expected as $campo => [$valor, $fila]) {
            if (array_key_exists($campo, $actual) && $this->differs($campo, $valor, $actual[$campo])) {
                $saltos[] = $this->gap(GapKind::CurrentRow, $campo, $valor, $actual[$campo], $fila);
            }
        }

        return $saltos;
    }

    /** Con la marca del redactor en un lado no hay con qué comparar. */
    private function differs(string $campo, mixed $esperado, mixed $hallado): bool
    {
        return ! in_array(SecretRedactor::MARCA, [$esperado, $hallado], true) && ! $this->fields->same($campo, $esperado, $hallado);
    }

    private function gap(GapKind $clase, ?string $campo, mixed $esperado, mixed $hallado, Audit $despuesDe, ?Audit $antesDe = null): Gap
    {
        $oculto = $campo !== null && $this->fields->withholds($campo);

        return new Gap(
            kind: $clase,
            field: $campo,
            expected: $oculto ? null : $esperado,
            found: $oculto ? null : $hallado,
            since: $this->reader->entry($despuesDe),
            until: $antesDe === null ? null : $this->reader->entry($antesDe),
            redacted: $oculto,
        );
    }
}
