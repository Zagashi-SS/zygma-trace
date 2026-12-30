<?php

declare(strict_types=1);

namespace Zygma\Trace\Listeners;

use Zygma\Trace\Support\RoleChange;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use OwenIt\Auditing\Facades\Auditor;
use Spatie\Permission\Contracts\Permission;
use Spatie\Permission\Contracts\Role;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;
use Spatie\Permission\PermissionRegistrar;
use Throwable;
use WeakMap;

/**
 * Escribe en la auditoría qué rol o qué permiso entró o salió, y de quién.
 *
 * Va ahí y no en la actividad, que puede estar apagada: alguien se volvería
 * administrador sin dejar rastro. Escribe en el momento, así que si quien llama
 * abrió una transacción, el cambio y su registro se guardan juntos.
 *
 * Los eventos de Spatie dicen lo que se pidió, no lo que cambió: dar un rol que
 * ya se tenía avisa igual, y un `sync` avisa que quitó todos y que puso todos.
 * Lo que entró se saca de las filas que la conexión insertó, no de lo ya
 * registrado: una baja que Spatie no avisa taparía el alta siguiente.
 */
class RecordRoleChange
{
    /** @var WeakMap<Model, array<string, array<int|string, string>>> Lo que tenía cada quien al empezar su `sync`. */
    private WeakMap $antesDelSync;

    /** @var array<int, array{string, non-empty-list<array<string, mixed>>}> La tabla y las filas de cada alta, hasta que llega su aviso. */
    private array $altas = [];

    public function __construct()
    {
        $this->antesDelSync = new WeakMap;
    }

    /** El alta llega aquí antes que su aviso, que no dice si la fila ya estaba. */
    public function handleQueryExecuted(QueryExecuted $event): void
    {
        if (! str_starts_with($event->sql, 'insert into ')
            || preg_match('/^insert into (\S+) \(([^)]+)\) values /', $event->sql, $partes) !== 1
            || ! Str::contains($partes[1], Arr::only(config('permission.table_names', []), ['model_has_roles', 'model_has_permissions', 'role_has_permissions']))
            || ! config('permission.events_enabled')) {
            return;
        }

        $columnas = array_map(fn (string $columna): string => trim($columna, ' "`'), explode(',', $partes[2]));

        // Con una expresión entre los valores no cuadran, y Spatie no las usa: es un alta a mano.
        if ($event->bindings === [] || count($event->bindings) % count($columnas) !== 0) {
            return;
        }

        $this->altas[] = [$partes[1], array_map(fn (array $valores): array => array_combine($columnas, $valores), array_chunk($event->bindings, count($columnas)))];

        // ponytail: las que nadie avisa se quedan; con mil de tope, una importación a mano no se come la memoria.
        if (count($this->altas) > 1000) {
            array_shift($this->altas);
        }
    }

    public function handleRoleAttached(RoleAttachedEvent $event): void
    {
        $this->entraron($event->model, 'roles', $event->rolesOrIds);
    }

    public function handleRoleDetached(RoleDetachedEvent $event): void
    {
        $this->salieron($event->model, 'roles', $event->rolesOrIds);
    }

    public function handlePermissionAttached(PermissionAttachedEvent $event): void
    {
        $this->entraron($event->model, 'permissions', $event->permissionsOrIds);
    }

    public function handlePermissionDetached(PermissionDetachedEvent $event): void
    {
        $this->salieron($event->model, 'permissions', $event->permissionsOrIds);
    }

    private function entraron(Model $quien, string $relacion, mixed $pedidos): void
    {
        if (! $quien->exists) {
            $this->alGuardarse($quien, fn () => $this->entraron($quien, $relacion, $pedidos));

            return;
        }

        $insertados = $this->insertados($quien, $relacion, $this->ids($pedidos));

        if (! $this->seRegistra()) {
            return;
        }

        $pendientes = $this->antesDelSync[$quien] ?? [];
        $antes = $pendientes[$relacion] ?? null;

        if ($antes === null) {
            $this->registrar($quien, $relacion, [], $this->nombres($quien, $relacion, $insertados));

            return;
        }

        unset($pendientes[$relacion]);
        $this->antesDelSync[$quien] = $pendientes;
        // Un `sync` inserta también lo que acaba de quitar: aquí manda lo que tenía al empezar.
        $tiene = $this->losDe($quien, $relacion);

        $this->registrar($quien, $relacion, array_diff_key($antes, $tiene), array_diff_key($tiene, $antes), true);
    }

    private function salieron(Model $quien, string $relacion, mixed $pedidos): void
    {
        if (! $this->seRegistra()) {
            return;
        }

        $salieron = $this->nombres($quien, $relacion, $this->ids($pedidos));

        // Un `sync` quita todo y en la misma llamada pone lo nuevo: el registro lo cierra esa segunda mitad.
        if ($this->dentroDeUnSync($quien, $relacion)) {
            $this->antesDelSync[$quien] = ($this->antesDelSync[$quien] ?? []) + [$relacion => $this->losDe($quien, $relacion) + $salieron];

            return;
        }

        // Quitar uno que no tenía también llega aquí, y se registra: callarlo
        // taparía que alguien se lo dio sin pasar por Spatie.
        $this->registrar($quien, $relacion, $salieron, []);
    }

    /**
     * @param  array<int|string, string>  $salieron
     * @param  array<int|string, string>  $entraron
     * @param  bool  $losTenia  si consta que tenía lo que salió, y no solo que se pidió quitarlo
     */
    private function registrar(Model $quien, string $relacion, array $salieron, array $entraron, bool $losTenia = false): void
    {
        if ($salieron === [] && $entraron === []) {
            return;
        }

        $equipo = $this->equipo($quien);
        $valores = fn (array $cuales): array => $equipo + ($cuales === [] ? [] : [$relacion => $cuales]);

        try {
            Auditor::execute(RoleChange::of($quien, $this->evento($relacion), $valores($salieron), $valores($entraron)));
        } catch (Throwable $e) {
            rescue(fn () => $this->deshacer($quien, $relacion, $losTenia ? array_keys($salieron) : [], array_keys($entraron)));

            if ($salieron !== [] && ! $losTenia) {
                rescue(fn () => Log::critical('Se quitó un rol o un permiso y no quedó en la auditoría. Si quien llamó no abrió una transacción, el cambio se queda.', [
                    'type' => RoleChange::typeOf($quien),
                    'id' => $quien->getKey(),
                    'old' => $valores($salieron),
                ]));
            }

            throw $e;
        }
    }

    /**
     * El aviso llega con el cambio ya hecho: sin una transacción de quien llama,
     * o si la suya atrapa el error, se quedaría sin que nadie supiera quién fue.
     *
     * Lo que se dio se retira. Lo que se quitó vuelve solo si consta que lo
     * tenía: reponer lo que se pidió quitar le daría un rol que nunca tuvo.
     *
     * @param  list<int|string>  $salieron
     * @param  list<int|string>  $entraron
     */
    private function deshacer(Model $quien, string $relacion, array $salieron, array $entraron): void
    {
        /** @var BelongsToMany<Model, Model> $consulta */
        $consulta = $quien->{$relacion}();

        if ($entraron !== []) {
            $consulta->newPivotQuery()->whereIn($consulta->getQualifiedRelatedPivotKeyName(), $entraron)->delete();
        }

        $consulta->attach($salieron, $this->equipo($quien));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** @return array<int|string, string> el nombre de cada uno por su id, como está en la base ahora */
    private function losDe(Model $quien, string $relacion): array
    {
        $consulta = $quien->{$relacion}();
        $relacionado = $consulta->getRelated();

        return $consulta->pluck($relacionado->qualifyColumn('name'), $relacionado->getQualifiedKeyName())->all();
    }

    /**
     * @param  list<int|string>  $ids
     * @return array<int|string, string>
     */
    private function nombres(Model $quien, string $relacion, array $ids): array
    {
        $relacionado = $quien->{$relacion}()->getRelated();

        // Una réplica de lectura puede no tener todavía el rol recién creado.
        return $relacionado->newQuery()->useWritePdo()->whereKey($ids)->pluck('name', $relacionado->getKeyName())->all();
    }

    /**
     * De lo pedido, lo que se insertó de verdad. Lo que no, ya lo tenía.
     *
     * @param  list<int|string>  $pedidos
     * @return list<int|string>
     */
    private function insertados(Model $quien, string $relacion, array $pedidos): array
    {
        /** @var BelongsToMany<Model, Model> $consulta */
        $consulta = $quien->{$relacion}();
        $conexion = $consulta->getQuery()->getConnection();

        // Sin eventos en la conexión no se ve el alta: más vale un registro de más que uno perdido.
        if ($conexion->getEventDispatcher() === null) {
            return $pedidos;
        }

        $tabla = $conexion->getQueryGrammar()->wrapTable($consulta->getTable());
        $suya = [$consulta->getForeignPivotKeyName() => $quien->getKey()] + $this->equipo($quien)
            + ($consulta instanceof MorphToMany ? [$consulta->getMorphType() => $consulta->getMorphClass()] : []);
        $ids = [];

        foreach ($this->altas as $i => [$en, $filas]) {
            // Con `==`, un id que la base guarda como número y el modelo da como texto es el mismo.
            if ($en === $tabla && array_all($suya, fn (mixed $valor, string $columna): bool => ($filas[0][$columna] ?? null) == $valor)) {
                array_push($ids, ...array_column($filas, $consulta->getRelatedPivotKeyName()));
                unset($this->altas[$i]);
            }
        }

        return array_values(array_intersect($pedidos, $ids));
    }

    /**
     * El equipo en el que vale el rol, si el sistema usa los equipos de Spatie:
     * ser admin en uno no es serlo en otro. Los permisos de un rol no llevan.
     *
     * @return array<string, int|string|null>
     */
    private function equipo(Model $quien): array
    {
        $registro = app(PermissionRegistrar::class);

        return $registro->teams && ! $quien instanceof Role && ! $quien instanceof Permission
            ? [$registro->teamsKey => $registro->getPermissionsTeamId()]
            : [];
    }

    /** @return list<int|string> */
    private function ids(mixed $pedidos): array
    {
        return Collection::make([$pedidos])->flatten()
            ->map(fn (mixed $uno): mixed => $uno instanceof Model ? $uno->getKey() : $uno)
            ->filter()->values()->all();
    }

    /** Spatie llama a `removeRole` y a `assignRole` desde su `sync`, y el evento no dice desde dónde. */
    private function dentroDeUnSync(Model $quien, string $relacion): bool
    {
        return array_any(
            debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS),
            fn (array $paso): bool => $paso['function'] === 'sync'.ucfirst($relacion) && ($paso['object'] ?? null) === $quien,
        );
    }

    /**
     * A quien todavía no existe, Spatie le da el rol cuando se guarda, con una
     * escucha de `saved` que registró antes que esta.
     */
    private function alGuardarse(Model $quien, callable $hace): void
    {
        $hecho = false;

        $quien::saved(function (Model $guardado) use ($quien, $hace, &$hecho): void {
            if (! $hecho && $guardado === $quien) {
                $hecho = true;
                $hace();
            }
        });
    }

    /**
     * La misma llave que el resto de la auditoría. Y sin su tabla no hay dónde
     * escribir: una migración del sistema puede repartir permisos antes.
     */
    private function seRegistra(): bool
    {
        return RoleChange::isAuditingEnabled()
            && Schema::connection(config('audit.drivers.database.connection'))->hasTable(config('audit.drivers.database.table', 'audits'));
    }

    private function evento(string $relacion): string
    {
        return $relacion.'-changed';
    }
}
