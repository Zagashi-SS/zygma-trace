<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * El usuario de un anfitrión que no se llama `App\Models\User`: el paquete lo
 * trata por lo que Laravel sabe de él, no por su clase.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 */
class Usuario extends Authenticatable
{
    use SoftDeletes;

    protected $table = 'usuarios';

    protected $guarded = [];

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['password' => 'hashed'];
    }
}
