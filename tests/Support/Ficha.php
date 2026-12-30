<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support;

use Zygma\Trace\Models\Concerns\SoftDeletesWithItsAudit;
use Zygma\Trace\Support\SecretRedactor;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Un modelo auditado con una columna de cada tipo que la base devuelve distinta
 * de como se guardó, y con las cuatro formas de tener un secreto: redactado,
 * escondido, con hash y cifrado. `suelto` y `marcado` van sin cast a propósito.
 *
 * @property int $id
 */
class Ficha extends Model implements AuditableContract
{
    use Auditable, SoftDeletesWithItsAudit;

    protected $table = 'fichas';

    protected $guarded = [];

    protected $hidden = ['interno'];

    /** @var list<string> */
    protected array $auditExclude = ['visitas'];

    /** @var array<string, class-string<SecretRedactor>> */
    protected array $attributeModifiers = ['token' => SecretRedactor::class];

    protected function casts(): array
    {
        return [
            'precio' => 'decimal:2',
            'activo' => 'boolean',
            'nacimiento' => 'date',
            'publicado' => 'datetime',
            'datos' => 'array',
            'medida' => 'float',
            'clave' => 'hashed',
            'cifrado' => 'encrypted',
        ];
    }
}
