<?php

declare(strict_types=1);

namespace Zygma\Trace\Notifications;

use Zygma\Trace\Models\Activity;
use Zygma\Trace\Models\Audit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * La cabeza de cada cadena del día, para guardarla fuera del servidor.
 *
 * Trae el comando que comprueba, contra esta copia, que la cadena sigue siendo la
 * misma: vale aunque se haya borrado el archivo de cabezas del servidor.
 *
 * Si un día `audits:verify` dice que la cadena está íntegra pero su cabeza no
 * desciende de la de este correo, no es la misma cadena: se reescribió con la
 * llave o se restauró otra base.
 */
class CabezasDeLaCadenaNotification extends Notification
{
    /** @param  array<string, array<string, mixed>|null>  $cabezas  lo que dio `lastHead()` de cada tabla */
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

        // La cadena de un anfitrión la verifica un comando suyo, que aquí no se conoce.
        $comandos = [(new Audit)->getTable() => 'audits:verify', (new Activity)->getTable() => 'activity:verify'];

        foreach ($this->cabezas as $tabla => $cabeza) {
            if ($cabeza === null || ! self::isHead($cabeza, isset($comandos[$tabla]) ? '/^[0-9a-f]{64}\z/' : '/^[\w+\/=-]+\z/')) {
                $correo->line($cabeza === null
                    ? "{$tabla} · sin verificar todavía"
                    : "{$tabla} · su última cabeza guardada no tiene la forma de una: el archivo del servidor se dañó o alguien lo cambió. Comprueba la cadena con la del último correo que sí la trajo.");

                continue;
            }

            $correo->line("{$tabla} · {$cabeza['at']} · ".($cabeza['filas'] ?? '?')." filas · registro {$cabeza['id']} · {$cabeza['hash']}");

            if (isset($comandos[$tabla])) {
                $correo->line("`php artisan {$comandos[$tabla]} --head={$cabeza['id']}:{$cabeza['hash']}`");
            }
        }

        return $correo;
    }

    /**
     * Si tiene la forma de lo que guarda `recordHead()`. Sale de un archivo que
     * puede escribir quien entre al servidor, y acaba en un comando para pegar.
     *
     * @param  array<string, mixed>  $cabeza
     * @param  string  $hash  la forma del suyo: en una cadena del anfitrión no se sabe cuál es, solo que no trae nada que un correo o una terminal interprete
     */
    private static function isHead(array $cabeza, string $hash): bool
    {
        foreach (['at' => '/^[\d:T+-]{25}\z/', 'id' => '/^[\w-]+\z/', 'hash' => $hash] as $campo => $forma) {
            $valor = $cabeza[$campo] ?? null;

            if (! is_scalar($valor) || preg_match($forma, (string) $valor) !== 1) {
                return false;
            }
        }

        return is_int($cabeza['filas'] ?? 0);
    }
}
