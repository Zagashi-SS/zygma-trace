<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support;

use Zygma\Trace\Models\Concerns\SavesWithItsAudit;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Un modelo auditado sin papelera y sin secretos, sobre la tabla de `Cliente`:
 * lo que borra, lo borra de verdad.
 *
 * @property string $id
 * @property string $nombre
 */
class ClienteSinPapelera extends Model implements AuditableContract
{
    use Auditable, HasUuids, SavesWithItsAudit;

    protected $table = 'clientes';

    protected $guarded = [];
}
