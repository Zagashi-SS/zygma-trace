<?php

declare(strict_types=1);

namespace Zygma\Trace\Console\Concerns;

use Zygma\Trace\History\Gap;
use Zygma\Trace\History\GapKind;
use Zygma\Trace\History\HistoryEntry;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use OwenIt\Auditing\Contracts\Auditable;
use ReflectionClass;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Lo que comparten los comandos que leen la historia: qué modelo se pide y cómo
 * se escribe un valor. Lo redactado llega ya sin valor desde `RecordHistory`.
 *
 * @phpstan-require-extends Command
 */
trait TellsHistory
{
    use WritesPlainText;

    /**
     * El modelo que se pide, por su clase o por su alias. Si no sirve, dice por qué.
     *
     * @return class-string<Model>|null
     */
    private function auditedModel(string $tipo): ?string
    {
        $clase = ltrim(Relation::getMorphedModel($tipo) ?? $tipo, '\\');

        $problema = match (true) {
            ! class_exists($clase) => "No hay una clase ni un alias «{$tipo}».",
            ! is_subclass_of($clase, Model::class) || ! (new ReflectionClass($clase))->isInstantiable() => "«{$clase}» no es un modelo de Eloquent que se pueda leer.",
            ! is_subclass_of($clase, Auditable::class) => "«{$clase}» no se audita: no implementa ".Auditable::class.'.',
            default => null,
        };

        if ($problema !== null) {
            $this->error($this->plain($problema));

            return null;
        }

        return $clase;
    }

    /** Un valor como texto de una línea: con comillas, `null` sin ellas, y sin que un carácter de control llegue a la terminal. */
    private function value(mixed $valor): string
    {
        return (string) json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function gapInWords(Gap $salto): string
    {
        $donde = $salto->field ?? 'el registro';
        $valores = match (true) {
            $salto->redacted => 'no se enseña su valor',
            $salto->field === null => $salto->kind === GapKind::MissingRow ? 'ya no está, y ninguna fila de borrado lo explica' : 'está, y lo último registrado es que se borró de verdad',
            default => 'registrado '.$this->value($salto->expected).' · encontrado '.$this->value($salto->found),
        };
        $cuando = 'después de '.$this->row($salto->since).($salto->until === null ? '' : ' y antes de '.$this->row($salto->until));

        return $this->plain("{$donde} difiere · {$valores} · {$cuando}");
    }

    private function row(?HistoryEntry $entrada): string
    {
        return $entrada === null ? 'no consta' : "la fila {$entrada->id} ({$entrada->at?->toDateTimeString()})";
    }

    /** @return array<string, mixed> las filas por su clave y su fecha: enteras están en la historia */
    private function gapAsArray(Gap $salto): array
    {
        $fila = fn (?HistoryEntry $entrada): ?array => $entrada === null ? null : ['id' => $entrada->id, 'at' => $entrada->at];

        return [...get_object_vars($salto), 'since' => $fila($salto->since), 'until' => $fila($salto->until)];
    }

    /** @param  array<string, mixed>  $datos */
    private function json(array $datos): void
    {
        $texto = (string) json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        // `json_encode()` escapa los caracteres de control solo hasta U+001F, y de U+007F a U+009F también mandan en una terminal.
        $texto = (string) preg_replace_callback('/\x7F|\xC2[\x80-\x9F]/', fn (array $control): string => sprintf('\u%04x', mb_ord($control[0])), $texto);

        // En crudo: la consola tomaría por color un valor como `<info>`.
        $this->output->writeln($texto, OutputInterface::OUTPUT_RAW);
    }
}
