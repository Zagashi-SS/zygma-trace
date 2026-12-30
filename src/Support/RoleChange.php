<?php

declare(strict_types=1);

namespace Zygma\Trace\Support;

use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Se presenta ante owen-it como quien cambió de rol, que no siempre es un
 * modelo auditado: el `Role` de Spatie no lo es, y sus permisos también
 * cambian. Así el registro lleva el usuario, la IP y los tags de cualquier otro.
 *
 * No tiene tabla y nunca se guarda.
 */
final class RoleChange extends Model implements AuditableContract
{
    use Auditable;

    private Model $subject;

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public static function of(Model $subject, string $event, array $old, array $new): self
    {
        $cambio = new self;
        $cambio->setConnection($subject->getConnectionName());
        $cambio->subject = $subject;
        $cambio->auditEvent = $event;
        $cambio->isCustomEvent = true;
        $cambio->auditCustomOld = $old;
        $cambio->auditCustomNew = $new;

        return $cambio;
    }

    public function getKey(): mixed
    {
        return $this->subject->getKey();
    }

    public function getMorphClass(): string
    {
        return self::typeOf($this->subject);
    }

    /** Con `enforceMorphMap`, un modelo fuera del mapa lanza: no por eso se le niega el permiso. */
    public static function typeOf(Model $subject): string
    {
        try {
            return $subject->getMorphClass();
        } catch (ClassMorphViolationException) {
            return $subject::class;
        }
    }
}
