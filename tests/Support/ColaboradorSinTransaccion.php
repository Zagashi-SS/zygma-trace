<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support;

/**
 * Cambia el conjunto como lo hace Spatie 8.2 a 8.5, sin abrir una transacción:
 * con la 8.6 es ella, y no el paquete, la que devuelve lo que había.
 */
class ColaboradorSinTransaccion extends Colaborador
{
    public function syncRoles(mixed ...$roles): static
    {
        $this->removeRole($this->roles()->get());

        return $this->assignRole($roles);
    }

    public function syncPermissions(mixed ...$permissions): static
    {
        $this->revokePermissionTo($this->permissions()->get());

        return $this->givePermissionTo($permissions);
    }
}
