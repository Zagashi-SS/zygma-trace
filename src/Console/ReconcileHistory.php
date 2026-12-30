<?php

declare(strict_types=1);

namespace Zygma\Trace\Console;

use Zygma\Trace\Console\Concerns\TellsHistory;
use Zygma\Trace\History\Reconciler;
use Illuminate\Console\Command;

/**
 * Busca, en todos los registros de un modelo, lo que cambió sin dejar fila.
 *
 * Sale con 0 si todo cuadra, con 1 si algo difiere y con 2 si el modelo no
 * sirve, para que una tarea programada avise. Un registro que nunca tuvo una fila
 * no se revisa: no hay con qué compararlo.
 */
class ReconcileHistory extends Command
{
    use TellsHistory;

    protected $signature = 'audits:reconcile
        {model : La clase del modelo o su alias}
        {--json : La misma respuesta en JSON}';

    protected $description = 'Compara cada registro de un modelo con su historia y dice qué cambió sin dejar fila';

    public function handle(): int
    {
        $modelo = $this->auditedModel((string) $this->argument('model'));

        if ($modelo === null) {
            return self::INVALID;
        }

        $revisados = $conSaltos = 0;
        $encontrados = [];

        foreach ((new Reconciler(new $modelo))->records() as [$id, $saltos]) {
            $revisados++;
            $conSaltos += $saltos === [] ? 0 : 1;

            foreach ($saltos as $salto) {
                if ($this->option('json')) {
                    $encontrados[] = ['id' => $id, ...$this->gapAsArray($salto)];
                } else {
                    $this->warn($this->plain("{$id} · ").$this->gapInWords($salto));
                }
            }
        }

        if ($this->option('json')) {
            $this->json(['type' => $modelo, 'checked' => $revisados, 'differ' => $conSaltos, 'gaps' => $encontrados]);
        } else {
            $resumen = $this->plain("{$modelo} · {$revisados} registros con historia · ").($conSaltos === 0 ? 'ninguno difiere.' : "{$conSaltos} difieren.");
            $conSaltos === 0 ? $this->info($resumen) : $this->error($resumen);
        }

        return $conSaltos === 0 ? self::SUCCESS : self::FAILURE;
    }
}
