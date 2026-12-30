<?php

declare(strict_types=1);

namespace Zygma\Trace\Console;

use Zygma\Trace\Chain\ChainFailure;
use Zygma\Trace\Console\Concerns\ChecksChainHeads;
use Zygma\Trace\Models\Activity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Comprueba que los hechos de la actividad siguen como se sellaron.
 *
 * Recorre la cadena en orden, exige la cabeza que guardó la pasada anterior y
 * guarda la nueva fuera de la base. Las visitas a páginas no están en la cadena.
 * `--head` exige además una cabeza guardada en otro lado.
 */
class VerifyActivityChain extends Command
{
    use ChecksChainHeads;

    protected $signature = 'activity:verify
        {--head= : Una cabeza guardada fuera, como <uuid>:<hash>, que tiene que seguir en la cadena}
        {--strict : Falla si hay filas y ninguna verificación anterior dejó su cabeza}';

    protected $description = 'Verifica la cadena de hashes de la actividad y guarda su cabeza';

    public function handle(): int
    {
        return $this->announcingErrors(Activity::class, $this->verify(...));
    }

    private function verify(): int
    {
        $fuera = $this->externalHead(Activity::class);

        if ($fuera === false) {
            return self::INVALID;
        }

        ['checked' => $revisados, 'broken' => $roto, 'head' => $cabeza] = Activity::verifyChain();

        if ($roto !== null) {
            $this->error($this->plain("Cadena rota en la actividad {$roto->id}."));
            $this->line("  usuario  : {$roto->user_id}");
            // En crudo: si lo alterado es el tipo, ningún módulo lo registra.
            $this->line($this->plain("  evento   : {$roto->getRawOriginal('event')} · {$roto->occurred_at->toDateTimeString()}"));
            $this->line("  eslabones íntegros antes de la ruptura: {$revisados}");
            $this->newLine();
            $this->line('Significa que lo guardado difiere de lo que se selló, en esa fila o antes de ella.');

            Log::critical('[activity] cadena rota', ['activity_id' => $roto->id, 'ok_hasta' => $revisados]);
            $this->chainFailed(Activity::class, ChainFailure::BrokenLink, $roto->id);

            return self::FAILURE;
        }

        if (($perdida = Activity::lostHead()) !== null) {
            $this->error($this->plain("Falta o cambió la actividad {$perdida['id']}, cabeza de la cadena el {$perdida['at']}."));
            $this->line('Significa que el final de la actividad difiere del que dejó la verificación anterior.');

            Log::critical('[activity] cabeza de la cadena perdida', $perdida);
            $this->chainFailed(Activity::class, ChainFailure::LostHead, $perdida['id']);

            return self::FAILURE;
        }

        if ($this->headsFail(Activity::class, $fuera, $revisados, $cabeza)) {
            return self::FAILURE;
        }

        Activity::recordHead($revisados);
        Log::info('[activity] cadena íntegra', ['hechos' => $revisados, 'cabeza' => $cabeza]);

        $this->info("Cadena íntegra · {$revisados} hechos.");
        $this->line('Cabeza de la cadena: '.($cabeza ?? '— sin hechos todavía'));

        return self::SUCCESS;
    }
}
