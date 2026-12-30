<?php

declare(strict_types=1);

namespace Zygma\Trace\Console;

use Zygma\Trace\Chain\ChainFailure;
use Zygma\Trace\Console\Concerns\ChecksChainHeads;
use Zygma\Trace\Models\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Comprueba que la auditoría sigue como se selló.
 *
 * Recorre la cadena, exige que la cabeza que guardó la pasada anterior siga
 * idéntica (así se detecta también que se borró la cola) y guarda la nueva
 * fuera de la base. Si se pierden las dos, la base y ese archivo, solo la delata
 * una cabeza guardada en otro lado: es la de `--head`.
 */
class VerifyAuditChain extends Command
{
    use ChecksChainHeads;

    protected $signature = 'audits:verify
        {--head= : Una cabeza guardada fuera, como <registro>:<hash>, que tiene que seguir en la cadena}
        {--strict : Falla si hay filas y ninguna verificación anterior dejó su cabeza}';

    protected $description = 'Verifica la cadena de hashes de la auditoría y guarda su cabeza';

    public function handle(): int
    {
        return $this->announcingErrors(Audit::class, $this->verify(...));
    }

    private function verify(): int
    {
        $fuera = $this->externalHead(Audit::class);

        if ($fuera === false) {
            return self::INVALID;
        }

        ['checked' => $revisados, 'broken' => $roto, 'head' => $cabeza] = Audit::verifyChain();

        if ($roto !== null) {
            $this->error("Cadena rota en el registro de auditoría {$roto->getKey()}.");
            $this->line($this->plain("  evento   : {$roto->event} · {$roto->auditable_type} {$roto->auditable_id}"));
            $this->line("  eslabones íntegros antes de la ruptura: {$revisados}");
            $this->newLine();
            $this->line('Significa que lo guardado difiere de lo que se selló, en esa fila o antes de ella.');

            Log::critical('[audits] cadena rota', ['audit_id' => $roto->getKey(), 'ok_hasta' => $revisados]);
            $this->chainFailed(Audit::class, ChainFailure::BrokenLink, $roto->getKey());

            return self::FAILURE;
        }

        if (($perdida = Audit::lostHead()) !== null) {
            $this->error($this->plain("Falta o cambió el registro {$perdida['id']}, cabeza de la cadena el {$perdida['at']}."));
            $this->line('Significa que el final de la auditoría difiere del que dejó la verificación anterior.');

            Log::critical('[audits] cabeza de la cadena perdida', $perdida);
            $this->chainFailed(Audit::class, ChainFailure::LostHead, $perdida['id']);

            return self::FAILURE;
        }

        if ($this->headsFail(Audit::class, $fuera, $revisados, $cabeza)) {
            return self::FAILURE;
        }

        Audit::recordHead($revisados);
        Log::info('[audits] cadena íntegra', ['registros' => $revisados, 'cabeza' => $cabeza]);

        $this->info("Cadena íntegra · {$revisados} registros.");
        $this->line('Cabeza de la cadena: '.($cabeza ?? '— sin registros todavía'));

        return self::SUCCESS;
    }
}
