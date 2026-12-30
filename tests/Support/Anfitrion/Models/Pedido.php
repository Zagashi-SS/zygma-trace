<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support\Anfitrion\Models;

use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/** Un modelo que se registra. */
final class Pedido extends Base implements AuditableContract
{
    use Auditable;

    protected $table = 'pedidos';
}
