<?php

declare(strict_types=1);

namespace Zygma\Trace\Engines;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Zygma\Trace\Diagnostics\Finding;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;

/**
 * Lo que cambia de un motor de base de datos a otro.
 *
 * Hay una pieza para Postgres y otra para MySQL, que sirve también a MariaDB.
 * Se elige por el driver de la conexión de `activity.connection`, y se pide al
 * contenedor: `app(Engine::class)`.
 */
interface Engine
{
    /**
     * Toma el candado de la cadena de esta fila y devuelve el hash de su último
     * eslabón, o null si la cadena está vacía.
     *
     * Lo llama `ChainsItsHash` al crear la fila, dentro de la transacción del
     * alta: el candado dura hasta que esa transacción cierra, así que la
     * siguiente alta espera a que esta fila exista.
     */
    public function previousHash(Model $fila): ?string;

    /**
     * Da de alta una cadena para que `previousHash()` pueda tomar su candado.
     *
     * Solo desde una migración, con la cuenta dueña de las tablas: la del
     * paquete para las suyas, y la del sistema para cada cadena propia que
     * sume. Repetirlo no hace daño.
     */
    public function registerChain(Connection $conexion, string $tabla): void;

    /**
     * Da de baja una cadena: lo contrario de `registerChain()`, para revertir
     * una migración, con la cuenta dueña. Lo que el motor creó para las
     * cadenas se va con la última, y solo si lo creó el paquete: mientras otra
     * cadena o una tabla protegida lo use, se queda.
     */
    public function unregisterChain(Connection $conexion, string $tabla): void;

    /**
     * Se detiene, diciendo qué falta, si la cuenta que migra no puede proteger
     * una tabla en este servidor. Las migraciones lo llaman antes de crear la
     * suya: una tabla encadenada sin protección es peor que no tenerla.
     */
    public function assertCanProtect(Connection $conexion): void;

    /**
     * Hace que la base rechace, con ese mensaje, editar o borrar una fila de la
     * tabla, y anota el intento donde el motor lo permite. Vaciarla también
     * queda rechazado: en Postgres por un disparador, en MySQL y MariaDB
     * porque la cuenta de la app no tiene el permiso.
     *
     * Desde una migración, con la cuenta dueña. Repetirlo crea lo que falte.
     * La tabla tiene una columna `id`, que es lo que se anota de la fila.
     */
    public function protect(Connection $conexion, string $tabla, string $mensaje): void;

    /** Quita la protección de `protect()`: para revertir una migración. */
    public function unprotect(Connection $conexion, string $tabla): void;

    /** Un instante como lo guarda la columna `occurred_at` de este motor. */
    public function instantToStorage(DateTimeInterface $fecha): string;

    /** El instante que guarda un valor de `occurred_at` leído de este motor. */
    public function instantFromStorage(string $valor): CarbonImmutable;

    /**
     * Lo que solo este motor sabe revisar de una instalación: la versión del
     * servidor, el esquema real de cada tabla encadenada, sus disparadores y
     * si la cuenta de la app puede alterarlas. Lo llama `activity:doctor`, una
     * vez por conexión.
     *
     * @param  Connection  $app  la conexión de esas cadenas, con la cuenta de la app
     * @param  Connection|null  $dueno  la misma base con la cuenta que migra, para lo que la app no puede ver
     * @param  array<string, class-string<Model>>  $cadenas  cada tabla encadenada de la conexión, con su modelo
     * @return list<Finding>
     */
    public function diagnose(Connection $app, ?Connection $dueno, array $cadenas): array;
}
