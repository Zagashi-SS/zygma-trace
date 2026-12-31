<?php

declare(strict_types=1);

namespace Zygma\Trace\Support;

use Zygma\Trace\ActivityCatalog;
use Zygma\Trace\ChainRegistry;
use Zygma\Trace\Diagnostics\Finding;
use Zygma\Trace\Diagnostics\Severity;
use Zygma\Trace\Models\Activity;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use OwenIt\Auditing\Contracts\Audit;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Qué se decidió de cada modelo del anfitrión: owen-it lo registra, su módulo
 * lo excluyó con un motivo, o nadie ha dicho nada. Obliga a decidir, no a
 * registrarlo todo: lo que se registra ya no se puede borrar.
 *
 * Un modelo con la auditoría apagada no se registra, aunque herede el contrato.
 *
 * Las tablas del propio registro no cuentan: son la historia, no algo que
 * registrar.
 */
final readonly class ModelDecisions
{
    /**
     * @param  list<class-string<Model>>  $recorded
     * @param  array<class-string<Model>, string>  $excluded  la clase => su motivo
     * @param  list<class-string<Model>>  $pending
     * @param  list<class-string<Model>>  $contradicted  excluidos que owen-it registra igual; están también en `recorded`
     * @param  list<string>  $unreadable  las clases que no cargan, así que nadie sabe si son modelos
     * @param  list<class-string<Model>>  $withoutAlias  sin alias y con su nombre en alguna fila, aunque estén excluidos
     * @param  list<class-string<Model>>  $pendingWithoutAlias  sin alias, y todavía sin ninguna fila que los nombre
     */
    private function __construct(
        public array $recorded,
        public array $excluded,
        public array $pending,
        public array $contradicted,
        public array $unreadable,
        public array $withoutAlias,
        public array $pendingWithoutAlias,
    ) {}

    /**
     * @param  list<Model>  $modelos
     * @param  list<string>  $ilegibles
     */
    public static function of(array $modelos, array $ilegibles = []): self
    {
        $motivos = ActivityCatalog::excluidos();
        $registrados = $excluidos = $pendientes = $sinAlias = $pendientesSinAlias = [];

        foreach ($modelos as $modelo) {
            if ($modelo instanceof Audit || $modelo instanceof Activity || in_array($modelo::class, ChainRegistry::all(), true)) {
                continue;
            }

            match (true) {
                self::seRegistra($modelo) => $registrados[] = $modelo::class,
                isset($motivos[$modelo::class]) => $excluidos[$modelo::class] = $motivos[$modelo::class],
                default => $pendientes[] = $modelo::class,
            };

            match (true) {
                self::tieneAlias($modelo) => null,
                self::dejaSuNombre($modelo) => $sinAlias[] = $modelo::class,
                ! isset($motivos[$modelo::class]) => $pendientesSinAlias[] = $modelo::class,
                default => null,
            };
        }

        return new self(
            $registrados,
            $excluidos,
            $pendientes,
            array_values(array_intersect($registrados, array_keys($motivos))),
            array_values(array_diff($ilegibles, array_keys($motivos))),
            $sinAlias,
            $pendientesSinAlias,
        );
    }

    /** owen-it deja apagarlo con `$auditingDisabled` o sin un solo evento. El primero no está en su contrato. */
    private static function seRegistra(Model $modelo): bool
    {
        return $modelo instanceof Auditable
            && $modelo->getAuditEvents() !== []
            && ! (method_exists($modelo, 'isAuditingDisabled') && $modelo::isAuditingDisabled());
    }

    /**
     * Si alguna fila lleva su nombre: las de sus propios cambios, las que dicen quién
     * hizo cada uno, y las de roles y permisos, que van a nombre de quien los recibe.
     */
    private static function dejaSuNombre(Model $modelo): bool
    {
        return self::seRegistra($modelo)
            || $modelo instanceof Authenticatable
            || in_array('Spatie\\Permission\\Traits\\HasPermissions', class_uses_recursive($modelo), true);
    }

    /** El nombre de la clase, puesto como alias, también cuenta: es el que sirve cuando ya hay filas. */
    private static function tieneAlias(Model $modelo): bool
    {
        try {
            return in_array($modelo::class, Relation::morphMap(), true) || $modelo->getMorphClass() !== $modelo::class;
        } catch (ClassMorphViolationException) {
            // Con enforceMorphMap, Laravel no contesta: lanza.
            return false;
        }
    }

    /**
     * El aviso de los modelos que perderían su historia al cambiar de carpeta.
     *
     * @param  bool  $conPendientes  también los que nadie ha decidido: antes de instalar, cualquiera puede acabar registrado
     */
    public function aliasWarning(bool $conPendientes = false): ?Finding
    {
        $clases = $conPendientes ? [...$this->withoutAlias, ...$this->pendingWithoutAlias] : $this->withoutAlias;

        if ($clases === []) {
            return null;
        }

        [$primera, $nombres] = [$clases[0], array_map(class_basename(...), $clases)];

        return new Finding(Severity::Warning, 'Sin alias: '.implode(', ', $nombres).'. Cada registro sella el nombre completo de la clase y después no se puede corregir: si la clase cambia de carpeta, su historia se queda atrás. '
            ."Declara en un provider, como alias, el nombre que la clase tiene hoy: Relation::morphMap(['{$primera}' => {$nombres[0]}::class]). Al mudarla solo cambia el lado derecho. "
            .'Uno corto es para un sistema sin datos: las filas que ya guardan el nombre completo se quedarían sin su modelo.');
    }

    /** Cuántos modelos hay, decididos o no. */
    public function count(): int
    {
        return count($this->recorded) + count($this->excluded) + count($this->pending);
    }
}
