<?php

declare(strict_types=1);

namespace Zygma\Trace\Engines;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Zygma\Trace\Diagnostics\Finding;
use Zygma\Trace\Diagnostics\TableShape;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;

/**
 * Postgres 16. El SQL es el que la app de origen ya corre en producción: no se
 * cambia, para que una base que ya existe y una recién migrada sean iguales.
 */
final class PostgresEngine implements Engine
{
    /** La versión más vieja contra la que corren las pruebas del paquete. */
    private const int OLDEST = 16;

    private const string REPONER = 'Repónlo desde una migración, con la cuenta que migra: Engine::protect() crea los tres de nuevo.';

    /**
     * El `tgtype` de cada disparador del paquete: la suma de sus bits en
     * `pg_trigger`. 1 es por fila, 2 antes, 8 `DELETE`, 16 `UPDATE` y 32
     * `TRUNCATE`.
     */
    private const array TRIGGER_TYPES = ['UPDATE' => 1 | 2 | 16, 'DELETE' => 1 | 2 | 8, 'TRUNCATE' => 2 | 32];

    /** El tipo de las columnas que entran al hash, en la auditoría y en la actividad: con otro, lo leído no es lo sellado. */
    private const array TYPES = [
        'audits' => ['old_values' => 'text', 'new_values' => 'text', 'created_at' => 'timestamp', 'updated_at' => 'timestamp'],
        'activity' => ['id' => 'uuid', 'context' => 'jsonb', 'occurred_at' => 'timestamptz', 'trace_id' => 'uuid'],
    ];

    /**
     * Un candado consultivo por tabla, que se suelta al cerrar la transacción.
     * Con `READ COMMITTED` la lectura normal ya ve lo último confirmado.
     */
    public function previousHash(Model $fila): ?string
    {
        $fila->getConnection()->select('select pg_advisory_xact_lock(hashtext(?))', [$fila->getTable()]);

        return $fila::query()->orderByDesc($fila->getKeyName())->value('hash');
    }

    /** Nada que dar de alta: el candado consultivo no necesita una fila. */
    public function registerChain(Connection $conexion, string $tabla): void {}

    /** Ni de baja. */
    public function unregisterChain(Connection $conexion, string $tabla): void {}

    /** Al dueño de una tabla nada le impide ponerle disparadores. */
    public function assertCanProtect(Connection $conexion): void {}

    /**
     * Una función y sus tres disparadores. `RAISE LOG` llega al log del
     * servidor aunque la transacción se revierta; quién y desde dónde los pone
     * el prefijo de cada línea de ese log.
     */
    public function protect(Connection $conexion, string $tabla, string $mensaje): void
    {
        $funcion = self::funcion($tabla);
        // En `RAISE`, un `%` es un hueco y una comilla cierra el texto.
        $literal = str_replace(['%', "'"], ['%%', "''"], $mensaje);

        $conexion->unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION {$funcion}() RETURNS TRIGGER AS \$\$
            BEGIN
                RAISE LOG 'Intento rechazado de % sobre %: %', TG_OP, TG_TABLE_NAME, current_query();
                RAISE EXCEPTION '{$literal}';
            END;
            \$\$ LANGUAGE plpgsql;

            CREATE OR REPLACE TRIGGER {$tabla}_no_update BEFORE UPDATE ON {$tabla}
                FOR EACH ROW EXECUTE FUNCTION {$funcion}();
            CREATE OR REPLACE TRIGGER {$tabla}_no_delete BEFORE DELETE ON {$tabla}
                FOR EACH ROW EXECUTE FUNCTION {$funcion}();
            CREATE OR REPLACE TRIGGER {$tabla}_no_truncate BEFORE TRUNCATE ON {$tabla}
                FOR EACH STATEMENT EXECUTE FUNCTION {$funcion}();
            SQL);
    }

    public function unprotect(Connection $conexion, string $tabla): void
    {
        $funcion = self::funcion($tabla);

        $conexion->unprepared(<<<SQL
            DROP TRIGGER IF EXISTS {$tabla}_no_update ON {$tabla};
            DROP TRIGGER IF EXISTS {$tabla}_no_delete ON {$tabla};
            DROP TRIGGER IF EXISTS {$tabla}_no_truncate ON {$tabla};
            DROP FUNCTION IF EXISTS {$funcion}();
            SQL);
    }

    /** La de `audits` conserva el nombre con el que nació en la app de origen. */
    private static function funcion(string $tabla): string
    {
        return $tabla === 'audits' ? 'audits_son_inalterables' : "{$tabla}_es_inalterable";
    }

    /** `timestamptz` guarda el instante: la fecha va con su desfase. */
    public function instantToStorage(DateTimeInterface $fecha): string
    {
        return $fecha->format('Y-m-d H:i:s.uP');
    }

    /** La conexión devuelve la fecha con el desfase de su sesión. */
    public function instantFromStorage(string $valor): CarbonImmutable
    {
        return CarbonImmutable::parse($valor);
    }

    public function diagnose(Connection $app, ?Connection $dueno, array $cadenas): array
    {
        $version = (string) $app->selectOne('show server_version')->server_version;

        // Con una versión que no sirve no se revisa más: puede no entender las consultas que siguen.
        if (! self::accepts($version)) {
            return [Finding::failure("El servidor es Postgres {$version} y el paquete pide la ".self::OLDEST.' o una posterior. Actualiza el servidor.')];
        }

        $hallazgos = [Finding::ok("El servidor es Postgres {$version}.")];

        foreach ($cadenas as $tabla => $modelo) {
            if (($falta = TableShape::absent($app, $tabla) ?? TableShape::foreign($app, $tabla)) !== null) {
                $hallazgos[] = $falta;

                continue;
            }

            array_push(
                $hallazgos,
                ...TableShape::mismatches($app, $tabla, $modelo, self::TYPES),
                ...$this->triggerFindings($app, $tabla),
                ...[$this->ownerFinding($app, $tabla)],
            );
        }

        return $hallazgos;
    }

    /** Si el paquete corre en un servidor con esa versión, como la da `show server_version`. */
    public static function accepts(string $version): bool
    {
        return (int) $version >= self::OLDEST;
    }

    /**
     * Los tres disparadores, encendidos y como los crea el paquete: el dueño
     * de la tabla puede apagar uno sin borrarlo, o poner otro con su nombre.
     * Cada uno corre antes de su operación, en cada fila salvo el de
     * `TRUNCATE`, sin condición `WHEN` ni lista de columnas (`UPDATE OF`), y
     * su función rechaza con `RAISE EXCEPTION`. En Postgres lo que borra o
     * cambia una llave foránea sí pasa por ellos (medido).
     *
     * @return list<Finding>
     */
    private function triggerFindings(Connection $conexion, string $tabla): array
    {
        $disparadores = [];

        foreach ($conexion->select(
            'select t.tgname as nombre, t.tgenabled as estado, t.tgtype as tipo, p.proname as funcion, p.prosrc as cuerpo,
                t.tgqual is not null as condicionado, cardinality(t.tgattr::int2[]) > 0 as por_columnas from pg_trigger t
                join pg_class c on c.oid = t.tgrelid join pg_namespace n on n.oid = c.relnamespace join pg_proc p on p.oid = t.tgfoid
                where n.nspname = current_schema() and c.relname = ? and not t.tgisinternal',
            [$tabla],
        ) as $fila) {
            $disparadores[(string) $fila->nombre] = $fila;
        }

        $hallazgos = [];

        foreach (["{$tabla}_no_update" => 'UPDATE', "{$tabla}_no_delete" => 'DELETE', "{$tabla}_no_truncate" => 'TRUNCATE'] as $nombre => $operacion) {
            $disparador = $disparadores[$nombre] ?? null;
            $cuando = $operacion === 'TRUNCATE' ? 'BEFORE TRUNCATE, por sentencia' : "BEFORE {$operacion}, por fila";

            $hallazgos[] = match (true) {
                $disparador === null => Finding::failure("A «{$tabla}» le falta el disparador {$nombre}: nada impide tocar sus filas. ".self::REPONER),
                (int) $disparador->tipo !== self::TRIGGER_TYPES[$operacion] => Finding::failure("El disparador {$nombre} de «{$tabla}» no es el del paquete: tiene que correr {$cuando}. ".self::REPONER),
                (bool) $disparador->por_columnas => Finding::failure("El disparador {$nombre} de «{$tabla}» no es el del paquete: corre solo si cambian algunas columnas, y tiene que correr con cualquiera. ".self::REPONER),
                (bool) $disparador->condicionado => Finding::failure("El disparador {$nombre} de «{$tabla}» no es el del paquete: lleva una condición WHEN, y tiene que correr siempre. ".self::REPONER),
                preg_match('/\bRAISE\s+EXCEPTION\b/i', (string) $disparador->cuerpo) !== 1 => Finding::failure("El disparador {$nombre} de «{$tabla}» no rechaza: su función, {$disparador->funcion}, no lleva RAISE EXCEPTION. ".self::REPONER),
                // `O` es encendido y `A` siempre encendido; `D` apagado y `R` solo en una réplica.
                in_array($disparador->estado, ['O', 'A'], true) => Finding::ok("«{$tabla}» tiene su disparador {$nombre}."),
                default => Finding::failure("El disparador {$nombre} de «{$tabla}» está apagado: nada impide tocar sus filas. Enciéndelo con ALTER TABLE {$tabla} ENABLE TRIGGER {$nombre}, con la cuenta dueña."),
            };
        }

        return $hallazgos;
    }

    /**
     * El dueño de una tabla puede apagar sus disparadores. Cuenta también un
     * superusuario, quien hereda el rol dueño (`USAGE`) y quien no lo hereda
     * pero lo puede tomar con `SET ROLE` (`SET`).
     */
    private function ownerFinding(Connection $app, string $tabla): Finding
    {
        $fila = $app->selectOne(
            "select current_user as cuenta, (pg_has_role(current_user, c.relowner, 'USAGE') or pg_has_role(current_user, c.relowner, 'SET')) as puede from pg_class c
                join pg_namespace n on n.oid = c.relnamespace where n.nspname = current_schema() and c.relname = ?",
            [$tabla],
        );

        return $fila->puede
            ? Finding::failure("La cuenta de la app ({$fila->cuenta}) es dueña de «{$tabla}», o puede actuar como su dueña: puede apagar sus disparadores. Usa dos roles: el que migra, dueño de la tabla, y el de la app, que solo recibe SELECT e INSERT.")
            : Finding::ok("La cuenta de la app ({$fila->cuenta}) no es dueña de «{$tabla}».");
    }
}
