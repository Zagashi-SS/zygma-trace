<?php

declare(strict_types=1);

namespace Zygma\Trace\Engines;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Zygma\Trace\Diagnostics\Finding;
use Zygma\Trace\Diagnostics\Severity;
use Zygma\Trace\Diagnostics\TableShape;
use Zygma\Trace\Support\CreatedTables;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use RuntimeException;

/**
 * MySQL 8.4 y MariaDB 10.11, 11.4 y 11.8, con el mismo SQL. Cada decisión de
 * esta pieza está medida contra un servidor MySQL de verdad, con dos procesos y con
 * cuentas restringidas: ver `docs/plan.md`, sección 4. En MariaDB la mide la
 * misma suite con base de datos.
 *
 * El sabor no sale del driver de Laravel: con el driver `mysql` un servidor
 * MariaDB solo se reconoce al conectar. Lo que cambia de uno a otro se
 * decide por lo que el servidor contesta, como su versión o las variables
 * que tiene.
 */
final class MySqlEngine implements Engine
{
    /** Una fila por cadena: tomarla con `FOR UPDATE` es el candado. */
    public const string LOCKS = 'activity_chain_locks';

    /** Los intentos que rechazó un disparador: quién, cuándo y sobre qué fila. */
    public const string REJECTIONS = 'activity_rejections';

    /**
     * El tipo de las columnas que entran al hash, en la auditoría y en la
     * actividad: `json` reescribe lo que recibe, `text` lo corta, `timestamp`
     * cambia con la zona de la sesión y el `uuid` de MariaDB no es el `char`
     * con el que se migra.
     */
    private const array TYPES = [
        'audits' => ['old_values' => 'longtext', 'new_values' => 'longtext', 'created_at' => 'datetime', 'updated_at' => 'datetime'],
        'activity' => ['id' => 'char', 'context' => 'longtext', 'occurred_at' => 'datetime', 'trace_id' => 'char'],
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

    /** En MariaDB, leer el último eslabón con candado dentro de una transacción de negocio falla si otra sesión encadenó después. */
    private const Severity SNAPSHOT_ISOLATION_ON = Severity::Failure;

    /** Una tabla de rechazos transaccional pierde lo que anota con la reversión del rechazo. */
    private const Severity REJECTIONS_NOT_MYISAM = Severity::Failure;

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
        $conexion->unprepared('CREATE TABLE IF NOT EXISTS '.self::LOCKS.' (chain varchar(64) NOT NULL PRIMARY KEY) COMMENT = '.self::mark($conexion));

        // La app recibe UPDATE sobre esta tabla, porque en MySQL sin él no
        // puede tomar la fila con `FOR UPDATE`. Esto impide que además la cambie.
        if ($this->triggers($conexion, self::LOCKS) === []) {
            $conexion->unprepared('CREATE TRIGGER '.self::LOCKS.'_no_update BEFORE UPDATE ON '.self::LOCKS." FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La fila de candado de una cadena no se modifica.'");
        }

        $conexion->insert('insert ignore into '.self::LOCKS.' (chain) values (?)', [$tabla]);
    }

    /**
     * Quita la fila de candado de la cadena. Sin ninguna otra, borra la tabla
     * de candados, y con ella su disparador; y sin un disparador que anote en
     * ella, la de rechazos. Las dos, solo si llevan la marca de
     * `CreatedTables`: una que creó una versión anterior del paquete, sin
     * ella, se queda.
     */
    public function unregisterChain(Connection $conexion, string $tabla): void
    {
        $esquema = $conexion->getSchemaBuilder();

        if (! $esquema->hasTable(self::LOCKS)) {
            return;
        }

        $conexion->delete('delete from '.self::LOCKS.' where chain = ?', [$tabla]);

        if ($conexion->table(self::LOCKS)->exists()) {
            return;
        }

        if (CreatedTables::has($esquema, self::LOCKS)) {
            $esquema->drop(self::LOCKS);
        }

        $anotan = $conexion->scalar(
            'select count(*) from information_schema.triggers where trigger_schema = database() and action_statement like ?',
            ['%'.self::REJECTIONS.'%'],
        );

        if ((int) $anotan === 0 && CreatedTables::has($esquema, self::REJECTIONS)) {
            $esquema->drop(self::REJECTIONS);
        }
    }

    /** La marca de `CreatedTables`, como literal de SQL. */
    private static function mark(Connection $conexion): string
    {
        return $conexion->getPdo()->quote(CreatedTables::MARK);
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
     * reversión. Con `enforce_gtid_consistency` encendido, que solo existe en
     * MySQL, esa escritura haría fallar al disparador entero, así que van sin
     * anotar.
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
            ) ENGINE = MyISAM COMMENT = '.self::mark($conexion));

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

    /**
     * Si el servidor deja que un disparador escriba en una tabla que no es
     * transaccional. MariaDB no tiene `enforce_gtid_consistency`, ni el GTID de
     * MySQL que lo impide: sin la variable, sí deja.
     */
    private function canLogRejections(Connection $conexion): bool
    {
        $gtid = $this->variable($conexion, 'enforce_gtid_consistency', global: true);

        return ! in_array(strtoupper((string) $gtid), ['ON', '1'], true);
    }

    /**
     * El valor de una variable del servidor, o null si el servidor no la
     * tiene. Por `SHOW VARIABLES` y no por `@@`: una variable que no existe
     * no da error, solo ninguna fila. El nombre lo escribe esta clase: nunca
     * sale de un dato.
     */
    private function variable(Connection $conexion, string $nombre, bool $global = false): ?string
    {
        $fila = $conexion->selectOne('show '.($global ? 'global ' : '')."variables like '{$nombre}'");

        return $fila === null ? null : (string) $fila->Value;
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
            return [Finding::failure("El servidor es {$version} y el paquete solo está medido en MySQL 8.4 y en MariaDB 10.11, 11.4 y 11.8. Usa una de esas versiones.")];
        }

        $mariaDb = self::isMariaDb($version);
        $hallazgos = [Finding::ok('El servidor es '.($mariaDb ? 'MariaDB' : 'MySQL')." {$version}.")];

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

        // Lo mismo con lo que se da a PUBLIC, que existe en MariaDB y vale para toda cuenta: no sale en information_schema, solo en SHOW GRANTS (medido).
        if (($publicos = $this->publicGrants($app)) !== []) {
            $hallazgos[] = Finding::failure(
                "La cuenta de la app ({$cuenta}) recibe permisos de PUBLIC (".implode('; ', $publicos).'): lo que se da a PUBLIC vale para toda cuenta y no aparece entre sus permisos, y el doctor no lo puede revisar. '
                .'Quítaselos a PUBLIC con REVOKE y da los permisos a cada cuenta, tabla por tabla.',
            );
        }

        // Con GTID el disparador no puede anotar: ahí no se le exige.
        $anota = $this->canLogRejections($app);

        foreach ($cadenas as $tabla => $modelo) {
            if (($falta = TableShape::absent($app, $tabla) ?? TableShape::foreign($app, $tabla)) !== null) {
                $hallazgos[] = $falta;

                continue;
            }

            array_push($hallazgos, ...TableShape::mismatches($app, $tabla, $modelo, self::TYPES), ...array_filter([$this->innoDbFinding($app, $tabla)]));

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

            // Las llaves foráneas, con la misma cuenta: MariaDB 10.11.20 no se las muestra a la app (medido).
            array_push($hallazgos, ...$this->cascadeFindings($ve, $tabla));

            $definiciones = $this->triggerDefinitions($ve, $tabla);

            foreach (['UPDATE' => "{$tabla}_no_update", 'DELETE' => "{$tabla}_no_delete"] as $operacion => $nombre) {
                $hallazgos[] = $this->triggerFinding($definiciones[$nombre] ?? null, $tabla, $nombre, $operacion, $anota, 'Engine::protect()')
                    ?? Finding::failure("A «{$tabla}» le falta el disparador {$nombre}: quien tenga el permiso puede tocar sus filas. ".self::REPONER);
            }
        }

        // En MySQL, tomar la fila con `FOR UPDATE` pide `UPDATE` sobre la tabla, aunque su disparador impida cambiarla.
        // En MariaDB basta `SELECT`: medido.
        $puedeTomarla = $mariaDb || isset($permisos[self::LOCKS]['UPDATE']);

        array_push(
            $hallazgos,
            // La tabla de otro paquete no es una cadena: pedir su fila de candado contradice que no se toca.
            ...$this->lockFindings($app, array_values(array_filter(array_keys($cadenas), fn (string $tabla): bool => TableShape::foreign($app, $tabla) === null)), $puedeTomarla),
            ...array_filter([$this->innoDbFinding($app, self::LOCKS)]),
            ...$this->serverFindings($app, $mariaDb),
        );

        // Lo que es del paquete y no de una cadena: el disparador de la tabla de candados y la tabla de rechazos.
        if (($ve = $quienVe(self::LOCKS)) === null) {
            $sinVer = true;
        } else {
            $nombre = self::LOCKS.'_no_update';
            $hallazgos[] = $this->triggerFinding($this->triggerDefinitions($ve, self::LOCKS)[$nombre] ?? null, self::LOCKS, $nombre, 'UPDATE', false, 'Engine::registerChain()')
                ?? Finding::failure('A '.self::LOCKS.' le falta el disparador '.$nombre.': la app podría cambiar la fila de candado de una cadena. Lo repone Engine::registerChain(), desde una migración y con la cuenta que migra.');

            // Con GTID el paquete no crea la tabla de rechazos: ahí no falta.
            if ($anota) {
                $hallazgos[] = $this->rejectionsFinding($ve);
            }
        }

        // Según su versión, MariaDB le muestra a la app los disparadores de sus tablas aun sin TRIGGER (medido: la 10.11.14 no, la 10.11.20 sí),
        // pero nunca la tabla de rechazos. El doctor no se fía de esa vista: decide por el permiso, como en MySQL.
        if ($sinVer) {
            $hallazgos[] = new Finding(
                self::UNSEEN_WITHOUT_OWNER,
                ($mariaDb
                    ? 'La cuenta de la app no puede ver la tabla de rechazos, y el doctor solo revisa los disparadores con una cuenta que tenga el permiso TRIGGER, que la app no debe tener. '
                    : 'La cuenta de la app no puede ver los disparadores de sus tablas ni la tabla de rechazos: verlos pide el permiso TRIGGER, que no debe tener. ')
                .'Repite con --owner=<conexión>: el nombre de una conexión de config/database.php que entre a esta misma base, en este mismo servidor, con la cuenta que migra.',
            );
        }

        return $hallazgos;
    }

    /**
     * Cómo está hecho cada disparador de una tabla, por su nombre.
     *
     * @return array<string, object{momento: string, evento: string, cuerpo: string}>
     */
    private function triggerDefinitions(Connection $conexion, string $tabla): array
    {
        $definiciones = [];

        foreach ($conexion->select(
            'select trigger_name as nombre, action_timing as momento, event_manipulation as evento, action_statement as cuerpo
                from information_schema.triggers where trigger_schema = database() and event_object_table = ?',
            [$tabla],
        ) as $fila) {
            $definiciones[(string) $fila->nombre] = $fila;
        }

        return $definiciones;
    }

    /**
     * Si un disparador que se llama como el del paquete protege como él: corre
     * antes de la operación que rechaza, en cada fila, rechaza con `SIGNAL` y,
     * si el servidor lo deja, anota antes el intento. Null si no existe.
     *
     * @param  object{momento: string, evento: string, cuerpo: string}|null  $definicion
     */
    private function triggerFinding(?object $definicion, string $tabla, string $nombre, string $operacion, bool $anota, string $quienLoRepone): ?Finding
    {
        if ($definicion === null) {
            return null;
        }

        $reponer = "Bórralo con DROP TRIGGER {$nombre} y repónlo desde una migración, con la cuenta que migra: {$quienLoRepone} crea los que falten.";
        $momento = strtoupper((string) $definicion->momento).' '.strtoupper((string) $definicion->evento);

        return match (true) {
            $momento !== "BEFORE {$operacion}" => Finding::failure("El disparador {$nombre} de «{$tabla}» no es el del paquete: corre {$momento} y tiene que correr BEFORE {$operacion}. {$reponer}"),
            preg_match('/\bSIGNAL\s+SQLSTATE\b/i', (string) $definicion->cuerpo) !== 1 => Finding::failure("El disparador {$nombre} de «{$tabla}» no rechaza: su cuerpo no lleva SIGNAL. {$reponer}"),
            $anota && preg_match('/\bINSERT\s+INTO\s+`?'.self::REJECTIONS.'`?/i', (string) $definicion->cuerpo) !== 1 => Finding::failure("El disparador {$nombre} de «{$tabla}» rechaza sin anotar el intento en ".self::REJECTIONS.": el servidor lo deja anotar y el paquete lo anota. {$reponer}"),
            default => Finding::ok("«{$tabla}» tiene su disparador {$nombre}."),
        };
    }

    /**
     * Una tabla que no es InnoDB no entra en la transacción ni toma candados
     * de fila: sin eso, el candado de la cadena no detiene a nadie y la
     * auditoría no se revierte con el cambio que acredita. Null si la cuenta
     * de la app no ve la tabla: eso ya lo dice otra revisión.
     */
    private function innoDbFinding(Connection $app, string $tabla): ?Finding
    {
        $motor = $app->selectOne('select engine as motor from information_schema.tables where table_schema = database() and table_name = ?', [$tabla])?->motor;

        return match (true) {
            $motor === null => null,
            strcasecmp((string) $motor, 'InnoDB') !== 0 => Finding::failure(
                "«{$tabla}» es {$motor} y no InnoDB: no entra en la transacción ni toma candados de fila, así que dos altas pueden encadenarse al mismo eslabón y una auditoría no se revierte con su cambio. "
                ."Pásala a InnoDB con ALTER TABLE {$tabla} ENGINE = InnoDB, desde una migración y con la cuenta que migra.",
            ),
            default => Finding::ok("«{$tabla}» es InnoDB."),
        };
    }

    /**
     * Las llaves foráneas de una cadena que borran o cambian sus filas en
     * cascada. MySQL y MariaDB no disparan los disparadores en lo que hace una
     * llave foránea (medido): borrar la fila padre borra la de la cadena sin
     * rechazo, y nada lo anota. Se leen con la cuenta que ve los disparadores:
     * según la versión, MariaDB no le muestra a la app las llaves de sus
     * tablas (medido: la 10.11.14 sí, la 10.11.20 no).
     *
     * @return list<Finding>
     */
    private function cascadeFindings(Connection $ve, string $tabla): array
    {
        $hallazgos = [];

        foreach ($ve->select(
            'select constraint_name as nombre, referenced_table_name as padre, delete_rule as al_borrar, update_rule as al_cambiar
                from information_schema.referential_constraints where constraint_schema = database() and table_name = ?',
            [$tabla],
        ) as $llave) {
            $reglas = array_filter([
                'ON DELETE' => (string) $llave->al_borrar,
                'ON UPDATE' => (string) $llave->al_cambiar,
            ], fn (string $regla): bool => ! in_array(strtoupper($regla), ['RESTRICT', 'NO ACTION'], true));

            if ($reglas !== []) {
                $hallazgos[] = Finding::failure(
                    "«{$tabla}» tiene la llave foránea {$llave->nombre} hacia «{$llave->padre}» con ".implode(' y ', array_map(fn (string $clausula, string $regla): string => "{$clausula} {$regla}", array_keys($reglas), $reglas)).': '
                    .'lo que hace una llave foránea no pasa por los disparadores, así que borrar o cambiar esa fila de «'.$llave->padre.'» borra o cambia la de la cadena sin rechazo. '
                    .'Cámbiala a RESTRICT, o quítala, desde una migración y con la cuenta que migra.',
                );
            }
        }

        return $hallazgos === [] ? [Finding::ok("«{$tabla}» no tiene llaves foráneas que borren o cambien sus filas en cascada.")] : $hallazgos;
    }

    /**
     * Si el paquete corre en un servidor con esa versión, como la da
     * `select version()`: MySQL 8.4, o MariaDB 10.11, 11.4 y 11.8, que lo dicen
     * en la versión.
     */
    public static function accepts(string $version): bool
    {
        return preg_match(self::isMariaDb($version) ? '/^(10\.11|11\.4|11\.8)\.\d+/' : '/^8\.4\.\d+/', $version) === 1;
    }

    /**
     * Lo que se da a PUBLIC y alcanza a la base de esa conexión, como lo
     * escribe SHOW GRANTS: un permiso sobre todo el servidor, sobre esta base o
     * sobre una de sus tablas, por ejemplo «UPDATE ON `base`.*», o un rol, que
     * vale para toda cuenta sin `SET ROLE` (medido). Lo que se da sobre otra
     * base no cuenta, ni lo que se da sobre una rutina.
     *
     * Sale de lo que la cuenta ve en sus propios permisos y de
     * `SHOW GRANTS FOR PUBLIC`. Lo decide lo que el servidor contesta y no su
     * versión: MySQL no tiene PUBLIC, y ahí esa consulta falla (error 1141) y
     * no hay nada que revisar.
     *
     * @return list<string>
     */
    private function publicGrants(Connection $conexion): array
    {
        $lineas = fn (array $filas): array => array_map(fn (object $fila): string => (string) array_values((array) $fila)[0], $filas);
        $permisos = $lineas($conexion->select('show grants'));

        try {
            array_push($permisos, ...$lineas($conexion->select('show grants for public')));
        } catch (QueryException) {
            // Sin PUBLIC en el servidor.
        }

        $publicos = [];

        foreach ($permisos as $linea) {
            if (preg_match('/^GRANT (.+?) ON (.+) TO PUBLIC\b/', $linea, $partes) === 1) {
                if ($this->reachesTheDatabase($conexion, $partes[2])) {
                    $publicos[] = "{$partes[1]} ON {$partes[2]}";
                }
            } elseif (preg_match('/^GRANT (`.+`) TO PUBLIC\b/', $linea, $partes) === 1) {
                $publicos[] = "el rol {$partes[1]}";
            }
        }

        return array_values(array_unique($publicos));
    }

    /**
     * Si un permiso dado sobre ese objeto, como lo escribe SHOW GRANTS, vale
     * en la base de esa conexión: `*.*`, la base, con los comodines que admite
     * un permiso de base, o una de sus tablas.
     */
    private function reachesTheDatabase(Connection $conexion, string $objeto): bool
    {
        if ($objeto === '*.*') {
            return true;
        }

        if (preg_match('/^`((?:[^`]|``)*)`\.(\*|`(?:[^`]|``)*`)$/', $objeto, $partes) !== 1) {
            return false;
        }

        $base = str_replace('``', '`', $partes[1]);

        return $partes[2] === '*'
            ? (bool) $conexion->scalar('select database() like ?', [$base])
            : $base === (string) $conexion->scalar('select database()');
    }

    /** Si la versión, como la da `select version()`, es de un servidor MariaDB. */
    private static function isMariaDb(string $version): bool
    {
        return str_contains(strtolower($version), 'mariadb');
    }

    /**
     * La tabla de rechazos tiene que estar y ser `MyISAM`. Si el servidor
     * cambió el motor al crearla, como hace MariaDB con `enforce_storage_engine`
     * y sin `NO_ENGINE_SUBSTITUTION`, lo que anota el disparador se revierte
     * con el rechazo.
     */
    private function rejectionsFinding(Connection $ve): Finding
    {
        $motor = $ve->selectOne('select engine as motor from information_schema.tables where table_schema = database() and table_name = ?', [self::REJECTIONS])?->motor;

        return match (true) {
            $motor === null => Finding::failure('Falta la tabla '.self::REJECTIONS.': los disparadores no tienen dónde anotar los intentos que rechazan. La crea Engine::protect(), desde una migración y con la cuenta que migra.'),
            strcasecmp((string) $motor, 'MyISAM') !== 0 => new Finding(
                self::REJECTIONS_NOT_MYISAM,
                'La tabla '.self::REJECTIONS." es {$motor} y no MyISAM: lo que anota un disparador se revierte junto con el rechazo, así que no queda ningún intento. "
                .'Pásala a MyISAM con ALTER TABLE '.self::REJECTIONS.' ENGINE = MyISAM, desde una migración y con la cuenta que migra. Si el servidor no lo permite, quien lo administra tiene que dejar MyISAM (enforce_storage_engine en MariaDB, disabled_storage_engines en MySQL).',
            ),
            default => Finding::ok('Los intentos que rechaza un disparador se anotan en '.self::REJECTIONS.', que es MyISAM.'),
        };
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
     * Lo que el servidor deja hacer, y lo que MySQL y MariaDB no igualan de
     * Postgres.
     *
     * @return list<Finding>
     */
    private function serverFindings(Connection $app, bool $mariaDb): array
    {
        $servidor = $app->selectOne('select @@global.log_bin as binlog, @@global.log_bin_trust_function_creators as confia');
        $hallazgos = [
            (int) $servidor->binlog === 1 && (int) $servidor->confia === 0
                ? new Finding(self::BINLOG_WITHOUT_TRUST, 'El binlog está encendido con log_bin_trust_function_creators en 0: la siguiente migración del paquete no podrá crear sus disparadores (error 1419). Quien administra el servidor debe ponerlo en 1 antes de migrar. Lo ya migrado sigue protegido.')
                : Finding::ok('El servidor deja que quien migra cree disparadores.'),
            $this->canLogRejections($app)
                ? Finding::ok('El servidor deja que un disparador anote el intento que rechaza.')
                : new Finding(self::GTID_ON, 'enforce_gtid_consistency está encendido: los disparadores rechazan, pero no pueden anotar el intento en '.self::REJECTIONS.', y de cada uno queda solo un contador que nadie de la app puede leer. Para tener esa anotación el servidor tiene que correr sin GTID.'),
        ];

        // Solo existe en MariaDB, y no en todas las 10.11: sin la variable no hay nada que revisar. La 11.8 la trae encendida.
        // La de la sesión, que es la que usa la app: nace de la global, pero una conexión puede cambiarla.
        $instantanea = $this->variable($app, 'innodb_snapshot_isolation');

        if ($instantanea !== null) {
            $hallazgos[] = in_array(strtoupper($instantanea), ['ON', '1'], true)
                ? new Finding(self::SNAPSHOT_ISOLATION_ON, 'innodb_snapshot_isolation está encendido: dentro de una transacción de negocio, el alta lee con candado el último eslabón, y si otra sesión encadenó después de que esa transacción empezó, el servidor rechaza la lectura (error 1020) y el alta falla. Quien administra el servidor debe apagarlo, en su configuración y con SET GLOBAL innodb_snapshot_isolation = OFF, y la conexión de la app no debe encenderlo.')
                : Finding::ok('innodb_snapshot_isolation está apagado: el alta encadena también dentro de una transacción de negocio.');
        }

        $hallazgos[] = new Finding(
            self::UNLOGGED_BY_PERMISSION,
            'Lo que '.($mariaDb ? 'MariaDB' : 'MySQL').' rechaza por permiso no queda anotado: TRUNCATE, DROP y ALTER siempre, y con los permisos de la app también su UPDATE y su DELETE.'
            .($mariaDb ? '' : ' Solo sube un contador de performance_schema que ni la app ni quien migra pueden leer.'),
        );

        return $hallazgos;
    }

    /**
     * Lo que la cuenta de esa conexión puede hacer sobre cada tabla, y en qué
     * nivel lo tiene. En MySQL y en MariaDB los permisos se suman: uno dado
     * sobre todo el servidor o sobre la base vale para cada tabla, diga lo que
     * diga el de la tabla.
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
