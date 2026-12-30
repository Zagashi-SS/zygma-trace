<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support;

use Spatie\Permission\Traits\HasRoles;

/** Un usuario con roles de Spatie. No se audita: el registro de su rol no depende de eso. */
class Colaborador extends Usuario
{
    use HasRoles;

    protected string $guard_name = 'web';
}
