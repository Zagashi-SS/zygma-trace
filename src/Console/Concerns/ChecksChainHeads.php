<?php

declare(strict_types=1);

namespace Zygma\Trace\Console\Concerns;

use Carbon\CarbonImmutable;
use Closure;
use Zygma\Trace\Chain\ChainFailure;
use Zygma\Trace\Chain\ExternalHead;
use Zygma\Trace\Events\ChainVerificationFailed;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Lo que `audits:verify` y `activity:verify` comprueban además de sus eslabones:
 * la cabeza que se guardó fuera y que haya una anterior con que comparar.
 *
 * @phpstan-require-extends Command
 */
trait ChecksChainHeads
{
    use WritesPlainText;

    /**
     * Corre la verificación y avisa si un error la detiene: sin eso, una que se
     * cae todas las noches no se distingue de una que sale bien.
     *
     * @param  class-string<Model>  $modelo
     * @param  Closure(): int  $verificacion
     */
    private function announcingErrors(string $modelo, Closure $verificacion): int
    {
        try {
            return $verificacion();
        } catch (Throwable $error) {
            $this->chainFailed($modelo, ChainFailure::Interrupted);

            throw $error;
        }
    }

    /**
     * La cabeza de `--head`, null si no se pidió o false si no se entiende. Se lee
     * antes de recorrer nada: una mal escrita no puede acabar en un «íntegra». Y
     * avisa, que en una tarea programada nadie lee la salida.
     *
     * @param  class-string<Model>  $modelo
     */
    private function externalHead(string $modelo): ExternalHead|false|null
    {
        $texto = $this->option('head');

        try {
            return $texto === null ? null : ExternalHead::parse($modelo, (string) $texto);
        } catch (InvalidArgumentException $error) {
            $this->error($error->getMessage());
            $this->chainFailed($modelo, ChainFailure::UnreadableExternalHead);

            return false;
        }
    }

    /**
     * Si las cabezas no permiten dar la cadena por buena. Dice por qué y avisa.
     *
     * @param  class-string<Model>  $modelo
     * @param  string|null  $ultima  el hash de la última fila
     */
    private function headsFail(string $modelo, ?ExternalHead $fuera, int $filas, ?string $ultima): bool
    {
        if ($fuera !== null && ($problema = $fuera->problem()) !== null) {
            $this->error("Falta o cambió el registro {$fuera->id}, la cabeza que se guardó fuera.");
            $this->line($problema);
            $this->chainFailed($modelo, ChainFailure::LostExternalHead, $fuera->id);

            return true;
        }

        if ($fuera !== null) {
            $this->line($fuera->hash === $ultima
                ? 'La cabeza de fuera es la última fila: respalda la cadena entera.'
                : "La cabeza de fuera respalda hasta el registro {$fuera->id}, que no es el último: de lo que sigue no dice nada.");
        }

        if ($this->option('strict') && $filas > 0 && $modelo::lastHead() === null) {
            $this->error("La cadena tiene {$filas} filas y no hay ninguna cabeza guardada con que compararla.");
            $this->line('Los eslabones cuadran, pero si se borró la cola no se notaría: el archivo de cabezas falta o se borró.');
            // Correrla sin --strict guardaría como buena la cabeza de una cadena ya cortada.
            if ($fuera === null) {
                $this->line("Antes de darla por buena, comprueba la última que guardaste fuera: {$this->getName()} --head=<registro>:<hash>");
            }
            $this->chainFailed($modelo, ChainFailure::NoPreviousHead);

            return true;
        }

        return false;
    }

    /** @param  class-string<Model>  $modelo */
    private function chainFailed(string $modelo, ChainFailure $motivo, int|string|null $fila = null): void
    {
        $tabla = (new $modelo)->getTable();

        $mensaje = match ($motivo) {
            // Esas dos ya las dejó escritas la verificación, con su detalle.
            ChainFailure::BrokenLink, ChainFailure::LostHead => null,
            ChainFailure::Interrupted => 'la verificación se detuvo por un error',
            default => 'cadena sin una cabeza que la respalde',
        };

        if ($mensaje !== null) {
            Log::critical("[{$tabla}] {$mensaje}", ['motivo' => $motivo->value, 'fila' => $fila]);
        }

        // Si falla quien escucha, se reporta aparte: lo que hay que ver es la cadena.
        rescue(fn () => event(new ChainVerificationFailed($tabla, $motivo, CarbonImmutable::now(), $fila)));
    }
}
