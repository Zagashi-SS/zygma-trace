<?php

declare(strict_types=1);

namespace Zygma\Trace\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * La cabeza de cada cadena del día, para guardarla fuera del servidor.
 *
 * Si un día `audits:verify` dice que la cadena está íntegra pero su cabeza no
 * desciende de la de este correo, alguien la reescribió entera con la llave.
 */
class CabezasDeLaCadenaNotification extends Notification
{
    /** @param  array<string, array{at: string, id: int|string, hash: string, filas?: int}|null>  $cabezas */
    public function __construct(public readonly array $cabezas) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $correo = (new MailMessage)
            ->subject('Cabeza de las cadenas · '.now()->toDateString())
            ->line('La cabeza que guardó la última verificación de cada cadena. Guarda este correo: es la copia que no vive en el servidor.');

        foreach ($this->cabezas as $tabla => $cabeza) {
            $correo->line($cabeza === null
                ? "{$tabla} · sin verificar todavía"
                : "{$tabla} · {$cabeza['at']} · ".($cabeza['filas'] ?? '?')." filas · registro {$cabeza['id']} · {$cabeza['hash']}");
        }

        return $correo;
    }
}
