<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/** Un registro cuya clave es un texto: `aB3` y `Ab3` son dos en Postgres y uno en MySQL. */
class ClaveDeTexto extends Model implements AuditableContract
{
    use Auditable;

    protected $table = 'claves';

    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;
}
