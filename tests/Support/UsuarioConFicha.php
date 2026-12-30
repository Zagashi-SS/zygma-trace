<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support;

use Illuminate\Database\Eloquent\Relations\HasOne;

/** Un usuario cuyo nombre está en otra tabla: su `name` lee una relación que nadie cargó. */
class UsuarioConFicha extends Usuario
{
    /** @return HasOne<Ficha, $this> */
    public function ficha(): HasOne
    {
        return $this->hasOne(Ficha::class, 'id', 'id');
    }

    public function getNameAttribute(string $nombre): string
    {
        return $this->ficha->folio ?? $nombre;
    }
}
