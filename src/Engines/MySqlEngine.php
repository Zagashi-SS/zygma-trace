<?php

declare(strict_types=1);

namespace Zygma\Trace\Engines;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Zygma\Trace\Diagnostics\Finding;
use Zygma\Trace\Diagnostics\Severity;
use Zygma\Trace\Diagnostics\TableShape;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use RuntimeException;

/**
 * MySQL 8.4. Cada decisión de esta pieza está medida contra un servidor de
 * verdad, con dos procesos y con cuentas restringidas: ver `docs/plan.md`,
 * sección 4.
 */
final class MySqlEngine implements Engine
{
    /** Una fila por cadena: tomarla con `FOR UPDATE` es el candado. */
    public const string LOCKS = 'activity_chain_locks';

    /** Los intentos que rechazó un disparador: quién, cuándo y sobre qué fila. */
    public const string REJECTIONS = 'activity_rejections';

    /** El tipo de las columnas que entran al hash: `json` reescribe lo que recibe, `text` lo corta y `timestamp` cambia con la zona de la sesión. */
    private const array TYPES = [
        'old_values' => 'longtext', 'new_values' => 'longtext', 'created_at' => 'datetime', 'updated_at' => 'datetime',
        'context' => 'longtext', 'occurred_at' => 'datetime',
    ];

    /**
     * Lo que la cuenta de la app no debe poder hacer sobre una tabla
     * encadenada. Es la regla vigente: solo lee e inserta. Si el usuario elige
     * que el disparador rechace y anote, de aquí salen `UPDATE` y `DELETE`.
     */
    private const array FORBIDDEN_TO_THE_APP = ['UPDATE', 'DELETE', 'DROP', 'ALTER', 'TRIGGER'];

    /**
     * Con GTID el disparador no puede anotar el intento que rechaza. El usuario
     * no ha decidido si eso es falla o aviso: mientras tanto, falla.
     */
    private const Severity GTID_ON = Severity::Failure;

    /** Lo ya migrado sigue protegido: lo que no podrá es crear sus disparadores la siguiente migración. */
    private const Severity BINLOG_WITHOUT_TRUST = Severity::Warning;

    /** Es la consecuencia de que la app solo lea e inserte, no un estado del servidor: se dice y no cuenta. */
    private const Severity UNLOGGED_BY_PERMISSION = Severity::Note;

    /** Una revisión que no se pudo hacer no cuenta como pasada. */
    private const Severity UNSEEN_WITHOUT_OWNER = Severity::Failure;

    private const string REPONER = 'Repónlo desde una migración, con la cuenta que migra: Engine::protect() crea los que falten.';

    /**
     * La fila de la cadena con `FOR UPDATE`, que se suelta al cerrar la
     * transacción, y el eslabón previo con `FOR SHARE`: con `REPEATABLE READ`,
     * una lectura normal devuelve la foto que la transacción de negocio tomó
     * al empezar, y no el último eslabón.
     */
    public function previousHash(Model $fila): ?string
    {
        $tabla = $fila->getTable();

        // Sin la fila no hay bifurcación, pero una de cada cuatro o cinco altas muere por interbloqueo.
        if ($fila->getConnection()->select('select chain from '.self::LOCKS.' where chain = ? for update', [$tabla]) === []) {
            throw new RuntimeException("Falta la fila de candado de la cadena «{$tabla}»: la da de alta Engine::registerChain(), desde una migración.");
        }

        return $fila::query()->orderByDesc($fila->getKeyName())->sharedLock()->value('hash');
    }

    public function registerChain(Connection $conexion, string $tabla): void
    {
        $conexion->unprepared('CREATE TABLE IF NOT EXISTS '.self::LOCKS.' (chain varchar(64) NOT NULL PRIMARY KEY)');

        // La app recibe UPDATE sobre esta tabla, porque sin él no puede tomar
        // la fila con `FOR UPDATE`. Esto impide que además la cambie.
        if ($this->triggers($conexion, self::LOCKS) === []) {
            $conexion->unprepared('CREATE TRIGGER '.self::LOCKS.'_no_update BEFORE UPDATE ON '.self::LOCKS." FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La fila de candado de una cadena no se modifica.'");
        }

        $conexion->insert('insert ignore into '.self::LOCKS.' (chain) values (?)', [$tabla]);
    }

    /**
     * Lo comprueba creando un disparador de verdad sobre una tabla de usar y
     * tirar. Con el binlog encendido y `log_bin_trust_function_creators` en 0,
     * una cuenta sin `SUPER` recibe el error 1419.
     */
    public function assertCanProtect(Connection $conexion): void
    {
        $sonda = 'activity_trigger_probe';
        $conexion->unprepared("CREATE TABLE {$sonda} (id int NOT NULL PRIMARY KEY)");

        try {
            $conexion->unprepared("CREATE TRIGGER {$sonda}_no_update BEFORE UPDATE ON {$sonda} FOR EACH ROW SET NEW.id = OLD.id");
        } catch (QueryException $error) {
            throw new RuntimeException(
                'La cuenta que migra no puede crear disparadores, y sin ellos las tablas de la trazabilidad quedarían sin protección. '
                .'Si el servidor tiene el binlog encendido, quien lo administra debe poner log_bin_trust_function_creators en 1. '
                .'Si no, a la cuenta le falta el permiso TRIGGER.',
                previous: $error,
            );
        } finally {
            $conexion->unprepared("DROP TABLE IF EXISTS {$sonda}");
        }
    }

    /**
     * Dos disparadores con `SIGNAL`. Antes de rechazar anotan el intento en una
     * tabla `MyISAM`, que no entra en la transacción y por eso sobrevive a su
     * reversión. Con `enforce_gtid_consistency` encendido esa escritura haría
     * fallar al disparador entero, así que van sin anotar.
     *
     * No hay disparador para `TRUNCATE`: lo frena que la app no tenga `DROP`.
     */
    public function protect(Connection $conexion, string $tabla, string $mensaje): void
    {
        if (mb_strlen($mensaje) > 128) {
            throw new InvalidArgumentException('MySQL no admite un mensaje de rechazo de más de 128 caracteres.');
        }

        $anota = '';

        if ($this->canLogRejections($conexion)) {
            $conexion->unprepared('CREATE TABLE IF NOT EXISTS '.self::REJECTIONS.' (
                id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
                occurred_at datetime(6) NOT NULL,
                operation varchar(8) NOT NULL,
                table_name varchar(64) NOT NULL,
                row_id varchar(36) NULL,
                account varchar(288) NOT NULL,
                connection_id bigint unsigned NOT NULL
            ) ENGINE = MyISAM');

            $anota = 'INSERT INTO '.self::REJECTIONS." (occurred_at, operation, table_name, row_id, account, connection_id)
                VALUES (UTC_TIMESTAMP(6), '%s', '{$tabla}', OLD.id, USER(), CONNECTION_ID());";
        }

        $existentes = $this->triggers($conexion, $tabla);
        $literal = $conexion->getPdo()->quote($mensaje);

        foreach (['UPDATE' => "{$tabla}_no_update", 'DELETE' => "{$tabla}_no_delete"] as $operacion => $nombre) {
            if (! in_array($nombre, $existentes, true)) {
                $conexion->unprepared("CREATE TRIGGER {$nombre} BEFORE {$operacion} ON {$tabla} FOR EACH ROW
                    BEGIN
                        ".sprintf($anota, $operacion)."
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = {$literal};
                    END");
            }
        }
    }

    public function unprotect(Connection $conexion, string $tabla): void
    {
        $conexion->unprepared("DROP TRIGGER IF EXISTS {$tabla}_no_update");
        $conexion->unprepared("DROP TRIGGER IF EXISTS {$tabla}_no_delete");
    }

    /** @return list<string> los disparadores que ya tiene una tabla */
    private function triggers(Connection $conexion, string $tabla): array
    {
        return array_column($conexion->select(
            'select trigger_name as nombre from information_schema.triggers where trigger_schema = database() and event_object_table = ?',
            [$tabla],
        ), 'nombre');
    }

    /** Si el servidor deja que un disparador escriba en una tabla que no es transaccional. */
    private function canLogRejections(Connection $conexion): bool
    {
        $gtid = $conexion->selectOne('select @@global.enforce_gtid_consistency as valor')->valor;

        return ! in_array(strtoupper((string) $gtid), ['ON', '1'], true);
    }

    /** `DATETIME` guarda lo que recibe, sin zona: va en UTC y sin desfase. */
    public function instantToStorage(DateTimeInterface $fecha): string
    {
        return CarbonImmutable::instance($fecha)->utc()->format('Y-m-d H:i:s.u');
    }

    public function instantFromStorage(string $valor): CarbonImmutable
    {
        return CarbonImmutable::parse($valor, 'UTC');
    }

    public function diagnose(Connection $app, ?Connection $dueno, array $cadenas): array
    {
        $version = (string) $app->selectOne('select version() as version')->version;

        // Con una versión que no sirve no se revisa más: puede no entender las consultas que siguen.
        if (! self::accepts($version)) {
            return [Finding::failure("El servidor es {$version} y el paquete solo está medido en MySQL 8.4. Usa un servidor MySQL 8.4.")];
        }

        $hallazgos = [Finding::ok("El servidor es MySQL {$version}.")];

        [$cuenta, $permisos] = $this->privileges($app);
        $delDueno = $dueno === null ? [] : $this->privileges($dueno)[1];
        $sinVer = false;

        // Ver un disparador pide el permiso `TRIGGER` sobre su tabla, que la app no debe tener.
        // La conexión de quien migra tampoco sirve si su cuenta no lo tiene: no vería ninguno.
        $quienVe = fn (string $tabla): ?Connection => match (true) {
            isset($delDueno[$tabla]['TRIGGER']) => $dueno,
            isset($permisos[$tabla]['TRIGGER']) => $app,
            default => null,
        };

        // Lo que da un rol no aparece entre los permisos de la cuenta: con uno, lo de abajo no dice nada.
        if (($roles = array_column($app->select('select role_name as rol from information_schema.applicable_roles'), 'rol')) !== []) {
            $hallazgos[] = Finding::failure(
                "La cuenta de la app ({$cuenta}) tiene roles (".implode(', ', $roles).'): lo que le dé un rol no aparece entre sus permisos, y el doctor no lo puede revisar. '
                .'Quítaselos con REVOKE y dale sus permisos directo, tabla por tabla.',
            );
        }

        foreach ($cadenas as $tabla => $modelo) {
            if (($falta = TableShape::absent($app, $tabla)) !== null) {
                $hallazgos[] = $falta;

                continue;
            }

            array_push($hallazgos, ...TableShape::mismatches($app, $tabla, $modelo, self::TYPES));

            $suyos = array_intersect_key($permisos[$tabla] ?? [], array_flip(self::FORBIDDEN_TO_THE_APP));
            $hallazgos[] = $suyos === []
                ? Finding::ok("La cuenta de la app ({$cuenta}) no puede alterar «{$tabla}».")
                : Finding::failure(
                    "La cuenta de la app ({$cuenta}) puede alterar «{$tabla}»: tiene ".implode(', ', array_map(
                        fn (string $permiso, array $niveles): string => $permiso.' ('.implode(', ', $niveles).')',
                        array_keys($suyos),
                        $suyos,
                    )).'. Quítaselos con REVOKE en ese nivel: sus permisos van tabla por tabla, solo SELECT e INSERT, y no con ALL sobre la base.',
                );

            if (($ve = $quienVe($tabla)) === null) {
                $sinVer = true;

                continue;
            }

            $existentes = $this->triggers($ve, $tabla);

            foreach (["{$tabla}_no_update", "{$tabla}_no_delete"] as $nombre) {
                $hallazgos[] = in_array($nombre, $existentes, true)
                    ? Finding::ok("«{$tabla}» tiene su disparador {$nombre}.")
                    : Finding::failure("A «{$tabla}» le falta el disparador {$nombre}: quien tenga el permiso puede tocar sus filas. ".self::REPONER);
            }
        }

        array_push($hallazgos, ...$this->lockFindings($app, array_keys($cadenas), isset($permisos[self::LOCKS]['UPDATE'])), ...$this->serverFindings($app));

        // Lo que es del paquete y no de una cadena: el disparador de la tabla de candados y la tabla de rechazos.
        if (($ve = $quienVe(self::LOCKS)) === null) {
            $sinVer = true;
        } else {
            $hallazgos[] = in_array(self::LOCKS.'_no_update', $this->triggers($ve, self::LOCKS), true)
                ? Finding::ok('La tabla de candados tiene su disparador.')
                : Finding::failure('A '.self::LOCKS.' le falta el disparador '.self::LOCKS.'_no_update: la app podría cambiar la fila de candado de una cadena. Lo repone Engine::registerChain(), desde una migración y con la cuenta que migra.');

            // Con GTID el paquete no crea la tabla de rechazos: ahí no falta.
            if ($this->canLogRejections($app)) {
                $hallazgos[] = $ve->getSchemaBuilder()->hasTable(self::REJECTIONS)
                    ? Finding::ok('Los intentos que rechaza un disparador se anotan en '.self::REJECTIONS.'.')
                    : Finding::failure('Falta la tabla '.self::REJECTIONS.': los disparadores no tienen dónde anotar los intentos que rechazan. La crea Engine::protect(), desde una migración y con la cuenta que migra.');
            }
        }

        if ($sinVer) {
            $hallazgos[] = new Finding(
                self::UNSEEN_WITHOUT_OWNER,
                'La cuenta de la app no puede ver los disparadores de sus tablas ni la tabla de rechazos: verlos pide el permiso TRIGGER, que no debe tener. '
                .'Repite con --owner=<conexión>: el nombre de una conexión de config/database.php que entre a esta misma base, en este mismo servidor, con la cuenta que migra.',
            );
        }

        return $hallazgos;
    }

    /** Si el paquete corre en un servidor con esa versión, como la da `select version()`. */
    public static function accepts(string $version): bool
    {
        return preg_match('/^8\.4\.\d+/', $version) === 1 && ! str_contains(strtolower($version), 'mariadb');
    }

    /**
     * Cada cadena con su fila de candado: sin ella, toda alta en esa cadena se
     * detiene.
     *
     * @param  list<string>  $tablas
     * @return list<Finding>
     */
    private function lockFindings(Connection $app, array $tablas, bool $puedeTomarla): array
    {
        // Tomar la fila con `FOR UPDATE` pide `UPDATE` sobre la tabla, aunque su disparador impida cambiarla.
        if (! $puedeTomarla && $app->getSchemaBuilder()->hasTable(self::LOCKS)) {
            return [Finding::failure('La cuenta de la app no tiene UPDATE sobre '.self::LOCKS.': sin él no puede tomar el candado de su cadena y cada alta se detiene con el error 1142. Dale SELECT y UPDATE sobre esa tabla.')];
        }

        try {
            $filas = array_column($app->select('select chain from '.self::LOCKS), 'chain');
        } catch (QueryException) {
            return [Finding::failure('La cuenta de la app no puede leer '.self::LOCKS.': falta la tabla, o le falta SELECT sobre ella. La crea la migración del paquete, y la app recibe SELECT y UPDATE: sin ellos no puede tomar el candado de su cadena.')];
        }

        return array_map(fn (string $tabla): Finding => in_array($tabla, $filas, true)
            ? Finding::ok("La cadena «{$tabla}» tiene su fila de candado.")
            : Finding::failure("Falta la fila de candado de la cadena «{$tabla}» en ".self::LOCKS.': toda alta en esa cadena se detiene. La da de alta Engine::registerChain(), desde una migración y con la cuenta que migra.'), $tablas);
    }

    /**
     * Lo que el servidor deja hacer, y lo que MySQL no iguala de Postgres.
     *
     * @return list<Finding>
     */
    private function serverFindings(Connection $app): array
    {
        $servidor = $app->selectOne('select @@global.log_bin as binlog, @@global.log_bin_trust_function_creators as confia');

        return [
            (int) $servidor->binlog === 1 && (int) $servidor->confia === 0
                ? new Finding(self::BINLOG_WITHOUT_TRUST, 'El binlog está encendido con log_bin_trust_function_creators en 0: la siguiente migración del paquete no podrá crear sus disparadores (error 1419). Quien administra el servidor debe ponerlo en 1 antes de migrar. Lo ya migrado sigue protegido.')
                : Finding::ok('El servidor deja que quien migra cree disparadores.'),
            $this->canLogRejections($app)
                ? Finding::ok('El servidor deja que un disparador anote el intento que rechaza.')
                : new Finding(self::GTID_ON, 'enforce_gtid_consistency está encendido: los disparadores rechazan, pero no pueden anotar el intento en '.self::REJECTIONS.', y de cada uno queda solo un contador que nadie de la app puede leer. Para tener esa anotación el servidor tiene que correr sin GTID.'),
            new Finding(self::UNLOGGED_BY_PERMISSION, 'Lo que MySQL rechaza por permiso no queda anotado: TRUNCATE, DROP y ALTER siempre, y con los permisos de la app también su UPDATE y su DELETE. Solo sube un contador de performance_schema que ni la app ni quien migra pueden leer.'),
        ];
    }

    /**
     * Lo que la cuenta de esa conexión puede hacer sobre cada tabla, y en qué
     * nivel lo tiene. En MySQL los permisos se suman: uno dado sobre todo el
     * servidor o sobre la base vale para cada tabla, diga lo que diga el de la
     * tabla.
     *
     * @return array{string, array<string, array<string, list<string>>>} la cuenta, y por tabla, cada permiso con sus niveles
     */
    private function privileges(Connection $conexion): array
    {
        $cuenta = (string) $conexion->selectOne('select current_user() as cuenta')->cuenta;
        $arroba = (int) strrpos($cuenta, '@');
        $titular = "'".substr($cuenta, 0, $arroba)."'@'".substr($cuenta, $arroba + 1)."'";

        // Un permiso sobre la base puede estar dado con comodines: por eso `like`.
        $filas = $conexion->select(
            "select 'global' as nivel, privilege_type as permiso, null as tabla from information_schema.user_privileges where grantee = ?
                union all select 'base', privilege_type, null from information_schema.schema_privileges where grantee = ? and database() like table_schema
                union all select 'tabla', privilege_type, table_name from information_schema.table_privileges where grantee = ? and table_schema = database()",
            [$titular, $titular, $titular],
        );

        $tablas = array_column($conexion->select('select table_name as tabla from information_schema.tables where table_schema = database()'), 'tabla');
        $permisos = [];

        foreach ($filas as $fila) {
            foreach ($fila->tabla === null ? $tablas : [$fila->tabla] as $tabla) {
                $permisos[$tabla][$fila->permiso][] = $fila->nivel;
            }
        }

        return [$cuenta, $permisos];
    }
}
