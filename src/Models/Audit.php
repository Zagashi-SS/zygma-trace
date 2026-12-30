<?php

declare(strict_types=1);

namespace Zygma\Trace\Models;

use Zygma\Trace\Models\Concerns\ChainsItsHash;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use OwenIt\Auditing\Models\Audit as OwenItAudit;
use RuntimeException;

/**
 * Un registro de auditoría, encadenado.
 *
 * Tres capas, de la más débil a la más fuerte: estas guardas atajan el
 * accidente, los disparadores de la base atajan la consulta suelta, y la cadena
 * hace detectable lo que las dos anteriores no impidieron (`audits:verify`).
 *
 * @property string|null $hash
 * @property string|null $previous_hash
 * @property string $event
 * @property string $auditable_type
 * @property int|string $auditable_id
 * @property array<string, mixed>|null $old_values
 * @property array<string, mixed>|null $new_values
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property string|null $url
 * @property string|null $tags
 * @property string|null $user_type
 * @property int|string|null $user_id
 */
class Audit extends OwenItAudit
{
    use ChainsItsHash;

    /** Con lo que la base rechaza editar o borrar una fila: lo pone la migración y lo repone la batería. */
    public const string PROTECTION_MESSAGE = 'La auditoría no se modifica ni se borra: rompería la cadena que la acredita.';

    /** @return MorphTo<Model, $this> */
    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return MorphTo<Model, $this> */
    public function user(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Lo manda el navegador, y owen-it lo pasa tal cual: más largo que su
     * columna, o con algo que no es UTF-8, la base rechaza la fila entera.
     */
    public function setUserAgentAttribute(?string $valor): void
    {
        $this->attributes['user_agent'] = $valor === null ? null : mb_substr(mb_scrub($valor, 'UTF-8'), 0, 1023, 'UTF-8');
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException('Un registro de auditoría no se modifica: rompería la cadena que lo acredita.');
        });

        static::deleting(function (): never {
            throw new RuntimeException('Un registro de auditoría no se borra desde la aplicación.');
        });
    }

    /**
     * Sobre lo que acredita el registro: quién, qué, sobre qué, los valores,
     * desde dónde y cuándo, más el eslabón previo.
     *
     * Los valores van en crudo, tal como se guardaron, y la IP en su forma
     * canónica: en Postgres la columna es `inet`, que la normaliza al guardarla.
     * Es un HMAC, no un hash simple: sin la llave no se puede rehacer.
     */
    public function computeHash(?string $previous): string
    {
        $crudo = $this->getAttributes();
        $ip = $crudo['ip_address'] ?? null;

        return hash_hmac('sha256', implode('|', [
            (string) ($crudo['user_type'] ?? ''),
            (string) ($crudo['user_id'] ?? ''),
            (string) ($crudo['event'] ?? ''),
            (string) ($crudo['auditable_type'] ?? ''),
            (string) ($crudo['auditable_id'] ?? ''),
            (string) ($crudo['old_values'] ?? ''),
            (string) ($crudo['new_values'] ?? ''),
            (string) ($crudo['url'] ?? ''),
            $ip === null || @inet_pton($ip) === false ? (string) $ip : (string) inet_ntop(inet_pton($ip)),
            (string) ($crudo['user_agent'] ?? ''),
            (string) ($crudo['tags'] ?? ''),
            (string) ($this->created_at?->toIso8601String() ?? ''),
            (string) $previous,
        ]), static::chainKey());
    }
}
