<?php

declare(strict_types=1);

namespace Zygma\Trace\Console;

use Zygma\Trace\ChainRegistry;
use Zygma\Trace\Notifications\CabezasDeLaCadenaNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Manda por correo la cabeza de cada cadena, para que haya una copia fuera del servidor.
 *
 * Corre después de las verificaciones: lo que manda es lo que ellas dieron por bueno.
 */
class SendChainHeads extends Command
{
    protected $signature = 'chains:send-heads';

    protected $description = 'Manda por correo la cabeza de cada cadena registrada';

    public function handle(): int
    {
        $destino = config('activity.chain.heads_to');

        if (! is_string($destino) || $destino === '') {
            $this->warn('Sin AUDIT_HEADS_TO: la cabeza de las cadenas no sale del servidor.');

            return self::SUCCESS;
        }

        $cabezas = array_map(fn (string $modelo): ?array => $modelo::lastHead(), ChainRegistry::all());

        Notification::route('mail', $destino)->notifyNow(new CabezasDeLaCadenaNotification($cabezas));

        $this->info("Cabezas enviadas a {$destino}.");

        return self::SUCCESS;
    }
}
