<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support;

use Zygma\Trace\Models\Concerns\SoftDeletesWithItsAudit;
use Zygma\Trace\Support\SecretRedactor;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * El modelo auditado de un anfitrión, como la guía pide declararlo: con la
 * papelera dentro de la transacción de su auditoría y su secreto oculto.
 *
 * @property string $id
 * @property string $nombre
 * @property string|null $token
 */
class Cliente extends Model implements AuditableContract
{
    use Auditable, HasUuids, SoftDeletesWithItsAudit;

    protected $table = 'clientes';

    protected $guarded = [];

    /** @var array<string, class-string<SecretRedactor>> A `audits` llega sin su valor. */
    protected array $attributeModifiers = ['token' => SecretRedactor::class];
}
