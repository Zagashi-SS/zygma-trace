<?php

declare(strict_types=1);

namespace Zygma\Trace\Listeners;

use Zygma\Trace\ActivityRecorder;
use Zygma\Trace\Contracts\Trazable;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Auth;
use RuntimeException;

/** Graba en la actividad todo evento trazable · Laravel lo despacha por la interfaz, venga del módulo que venga. */
class RecordTrazableFact
{
    public function __construct(private ActivityRecorder $actividad) {}

    public function handle(Trazable $hecho): void
    {
        $this->actividad->record($hecho->activityKind(), $this->actor($hecho->actorId()), $hecho->activityContext(), sujeto: $hecho->activitySubject());
    }

    /**
     * Quien lo hizo, también si después se dio de baja. Se busca en el
     * proveedor de usuarios de `activity.actor.provider` y no en el del guard
     * de la petición: una API con tokens lo cambia por uno que no tiene.
     *
     * Si ese proveedor no existe, falla: un hecho sin actor se leería como
     * «lo hizo el sistema», en una tabla que no se corrige.
     */
    private function actor(?int $id): ?Authenticatable
    {
        if ($id === null) {
            return null;
        }

        $nombre = (string) config('activity.actor.provider', 'users');
        $proveedor = Auth::createUserProvider($nombre)
            ?? throw new RuntimeException("`activity.actor.provider` apunta a «{$nombre}», que no está en `auth.providers`.");

        if (! $proveedor instanceof EloquentUserProvider) {
            return $proveedor->retrieveById($id);
        }

        $actor = $proveedor->createModel()->newQueryWithoutScope(SoftDeletingScope::class)->find($id);

        return $actor instanceof Authenticatable ? $actor : null;
    }
}
