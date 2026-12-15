<?php

declare(strict_types=1);

namespace Zygma\Trace\Console;

use Zygma\Trace\Models\Activity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Comprueba que nadie tocó los hechos de la actividad.
 *
 * Recorre la cadena en orden, exige la cabeza que guardó la pasada anterior y
 * guarda la nueva fuera de la base. Las visitas a páginas no están en la cadena.
 */
class VerifyActivityChain extends Command
{
    protected $signature = 'activity:verify';

    protected $description = 'Verifica la cadena de hashes de la actividad y guarda su cabeza';

    public function handle(): int
    {
        ['checked' => $revisados, 'broken' => $roto, 'head' => $cabeza] = Activity::verifyChain();

        if ($roto !== null) {
            $this->error("Cadena rota en la actividad {$roto->id}.");
            $this->line("  usuario  : {$roto->user_id}");
            $this->line("  evento   : {$roto->event->value} · {$roto->occurred_at->toDateTimeString()}");
            $this->line("  eslabones íntegros antes de la ruptura: {$revisados}");
            $this->newLine();
            $this->line('Significa que una fila se alteró o que se borró alguna anterior.');

            Log::critical('[activity] cadena rota', ['activity_id' => $roto->id, 'ok_hasta' => $revisados]);

            return self::FAILURE;
        }

        if (($perdida = Activity::lostHead()) !== null) {
            $this->error("Falta o cambió la actividad {$perdida['id']}, cabeza de la cadena el {$perdida['at']}.");
            $this->line('Significa que se borró o reescribió la cola de la actividad.');

            Log::critical('[activity] cabeza de la cadena perdida', $perdida);

            return self::FAILURE;
        }

        Activity::recordHead($revisados);
        Log::info('[activity] cadena íntegra', ['hechos' => $revisados, 'cabeza' => $cabeza]);

        $this->info("Cadena íntegra · {$revisados} hechos.");
        $this->line('Cabeza de la cadena: '.($cabeza ?? '— sin hechos todavía'));

        return self::SUCCESS;
    }
}
