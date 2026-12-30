<?php

declare(strict_types=1);

namespace Zygma\Trace\Console;

use Carbon\Exceptions\InvalidFormatException;
use Zygma\Trace\Console\Concerns\TellsHistory;
use Zygma\Trace\History\Certainty;
use Zygma\Trace\History\Existence;
use Zygma\Trace\History\HistoryEntry;
use Zygma\Trace\History\RecordHistory;
use Zygma\Trace\History\StateAt;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * La historia de un registro, o cómo estaba en una fecha.
 *
 * Solo lee. Lo que no se enseña en `RecordHistory` tampoco sale aquí: consta que
 * cambió, y no su valor. Sale con 0 si pudo contestar, aunque no haya historia, y
 * con 2 si lo que se pide no existe.
 */
class ShowHistory extends Command
{
    use TellsHistory;

    protected $signature = 'audits:history
        {model : La clase del modelo o su alias}
        {id : La clave del registro, aunque ya no exista}
        {--at= : Una fecha: en vez de lo que le pasó, dice cómo estaba}
        {--json : La misma respuesta en JSON}';

    protected $description = 'Cuenta lo que le pasó a un registro, o cómo estaba en una fecha';

    public function handle(): int
    {
        $modelo = $this->auditedModel((string) $this->argument('model'));

        if ($modelo === null) {
            return self::INVALID;
        }

        $historial = RecordHistory::for($modelo, (string) $this->argument('id'));
        $fecha = $this->option('at');

        return $fecha === null ? $this->tell($modelo, $historial) : $this->tellStateAt($modelo, $historial, (string) $fecha);
    }

    /** @param  class-string  $modelo */
    private function tell(string $modelo, RecordHistory $historial): int
    {
        $entradas = $historial->entries();
        $saltos = $historial->gaps()->all();

        if ($this->option('json')) {
            $this->json([...$this->subject($modelo), 'entries' => array_values($entradas->all()), 'gaps' => array_map($this->gapAsArray(...), array_values($saltos))]);

            return self::SUCCESS;
        }

        $hubo = false;

        foreach ($entradas as $entrada) {
            $hubo = true;
            $this->tellEntry($entrada);
        }

        if (! $hubo) {
            $this->line($this->plain("Ninguna fila habla de {$modelo} {$this->argument('id')}."));
        }

        foreach ($saltos as $salto) {
            $this->warn($this->gapInWords($salto));
        }

        return self::SUCCESS;
    }

    private function tellEntry(HistoryEntry $entrada): void
    {
        $quien = $entrada->actor === null ? 'no consta quién' : ($entrada->actor->name ?? "{$entrada->actor->type} {$entrada->actor->id}");

        $this->info($this->plain(implode(' · ', array_filter([
            "{$entrada->id}",
            $entrada->at?->toDateTimeString() ?? 'sin fecha',
            $entrada->event.($entrada->permanent ? ' definitivo' : ''),
            $quien,
            $entrada->agent === null ? null : "agente {$entrada->agent}",
            $entrada->channel ?? 'sin canal',
            $entrada->sealMatches ? null : 'NO COINCIDE CON SU SELLO',
        ]))));

        if ($entrada->reason !== null) {
            $this->line($this->plain("  motivo: {$entrada->reason}"));
        }

        foreach ($entrada->changes as $cambio) {
            $antes = $cambio->beforeIsKnown ? $this->value($cambio->before) : 'no consta';
            $this->line($this->plain("  {$cambio->field}: ".match (true) {
                $cambio->redacted => 'cambió, y no se enseña su valor',
                $entrada->event === 'deleted' => $antes,
                in_array($entrada->event, ['created', 'restored'], true) => $this->value($cambio->after),
                default => $antes.' → '.$this->value($cambio->after),
            }));
        }
    }

    /** @param  class-string  $modelo */
    private function tellStateAt(string $modelo, RecordHistory $historial, string $fecha): int
    {
        try {
            $estado = $historial->at($fecha);
        } catch (InvalidFormatException) {
            $this->error($this->plain("«{$fecha}» no es una fecha que se entienda. Por ejemplo: --at=\"2026-12-22 18:00\"."));

            return self::INVALID;
        } catch (InvalidArgumentException $error) {
            $this->error($this->plain($error->getMessage()));

            return self::INVALID;
        }

        if ($this->option('json')) {
            $this->json([...$this->subject($modelo), 'at' => $fecha, ...get_object_vars($estado)]);

            return self::SUCCESS;
        }

        $this->tellExistence($estado);

        foreach ($estado->fields as $campo) {
            $this->line($this->plain("  {$campo->name}: ".($campo->certainty === Certainty::Unknown
                ? "no se sabe, {$campo->reason?->label()}"
                : $this->value($campo->value).' · '.$campo->certainty->label())));
        }

        return self::SUCCESS;
    }

    private function tellExistence(StateAt $estado): void
    {
        $desde = $estado->recordedSince === null ? 'ninguna fila habla de él' : 'su primera fila es del '.$estado->recordedSince->toDateTimeString();
        $ultima = $estado->lastEntry === null ? $desde : 'la última hasta entonces es '.$this->row($estado->lastEntry).", {$estado->lastEntry->event}";

        $this->info($this->plain(ucfirst($estado->existed->label()).' · '.($estado->existed === Existence::Unknown ? "{$desde} · {$ultima}" : $ultima)));
    }

    /**
     * @param  class-string  $modelo
     * @return array{type: string, id: string}
     */
    private function subject(string $modelo): array
    {
        return ['type' => $modelo, 'id' => (string) $this->argument('id')];
    }
}
