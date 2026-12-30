<?php

declare(strict_types=1);

namespace Zygma\Trace\Console;

use Zygma\Trace\Diagnostics\Finding;
use Zygma\Trace\Diagnostics\Severity;
use Zygma\Trace\Diagnostics\TableShape;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\AuditTagsResolver;
use Zygma\Trace\Support\DatabaseServer;
use Zygma\Trace\Support\HostModels;
use Zygma\Trace\Support\RolePackage;
use Illuminate\Console\Command;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Reconoce el sistema antes de instalar: qué historial tiene, qué modelos se
 * registran y qué impide seguir. Solo lee.
 *
 * Corre recién agregado el paquete, con la cuenta de siempre. Lo que revisa una
 * instalación ya hecha es `activity:doctor`. Un bloqueo da código de salida
 * distinto de cero en cualquier entorno: seguir la guía con uno pierde
 * historia o deja el registro a medias.
 */
class Survey extends Command
{
    /** Tablas de Laravel: no tienen modelo y no dicen nada del sistema. */
    private const array FRAMEWORK_TABLES = [
        'migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions', 'password_reset_tokens',
    ];

    /** Las del paquete, y la que deja su receta. */
    private const array PACKAGE_TABLES = ['activity_log', 'activity_chain_locks', 'activity_rejections', 'audits_historicos'];

    /** Cómo se suele llamar una bitácora hecha en casa. */
    private const string LOG_NAME = '/(^|_)(audits?|auditorias?|logs?|history|histories|historial|historicos?|bitacoras?|activities|events?)$/';

    private const array AUTHOR_COLUMNS = ['created_by', 'updated_by', 'deleted_by', 'modified_by'];

    private const string INSTALLED = 'el paquete ya creó sus tablas';

    protected $signature = 'activity:survey';

    protected $description = 'Dice, sin tocar nada, qué historial tiene el sistema, qué modelos se registran y qué impide instalar';

    public function handle(HostModels $codigo): int
    {
        $modelos = $codigo->all();
        [$casos, $hallazgos] = $this->deLaBase($modelos);

        array_push(
            $hallazgos,
            ...$this->deLosModelos($modelos, $codigo->unreadable),
            ...$this->deLosUsuarios(),
            ...$this->delPaquete(in_array(self::INSTALLED, $casos ?? [], true)),
        );

        if ($casos !== null) {
            $this->line('Caso: '.($casos === [] ? 'no guarda historial' : implode('; ', $casos)).'.');
            $this->newLine();
        }

        foreach ($hallazgos as $hallazgo) {
            $this->line(match ($hallazgo->severity) {
                Severity::Failure => '<error>BLOQUEO</error> ',
                Severity::Warning => '<comment>DECIDE </comment> ',
                Severity::Note => 'DATO    ',
                Severity::Ok => '<info>BIEN   </info> ',
            }.$hallazgo->message);
        }

        $bloqueos = count(array_filter($hallazgos, fn (Finding $hallazgo): bool => $hallazgo->severity === Severity::Failure));

        $this->newLine();
        $bloqueos > 0 ? $this->error("Bloqueos: {$bloqueos}.") : $this->info('Bloqueos: 0.');

        return $bloqueos > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Lo que solo se sabe entrando a la base: el servidor, el historial que ya
     * existe y las tablas que nadie registra.
     *
     * @param  list<Model>  $modelos
     * @return array{?list<string>, list<Finding>} los casos que es el sistema, o null si no se pudo entrar
     */
    private function deLaBase(array $modelos): array
    {
        $servidor = DatabaseServer::current();

        if ($servidor === null) {
            return [null, [Finding::failure('No se pudo entrar a la base con la conexión de la actividad. Revisa los datos de DB_ en tu .env.')]];
        }

        try {
            $principal = DB::connection();

            // Los disparadores y el candado nombran las tablas sin él (DTR-24).
            if (($prefijo = $principal->getTablePrefix()) !== '') {
                return [null, [Finding::failure("La conexión le pone el prefijo «{$prefijo}» a sus tablas, y el paquete todavía no lo respeta.")]];
            }

            $hallazgos = [$this->delServidor($servidor)];
            $casos = [];

            foreach ([
                $this->deAudits(...),
                $this->deActivityLog(...),
                fn (): array => $this->deLaPrincipal($principal, self::tablaDeAudits(), config('audit.drivers.database.connection'), 'ya guarda cambios, sin protección'),
                fn (): array => $this->deLaPrincipal($principal, 'activity_log', config('activity.connection'), 'usa otro paquete de registro'),
                fn (): array => $this->deLoHechoEnCasa($principal),
            ] as $revisa) {
                [$caso, $suyos] = $revisa();
                array_push($hallazgos, ...$suyos);
                $casos[] = $caso;
            }

            $sueltas = array_values(array_diff(
                (array) preg_grep(self::LOG_NAME, $this->tablas($principal), PREG_GREP_INVERT),
                array_map(fn (Model $modelo): string => $modelo->getTable(), $modelos),
                self::FRAMEWORK_TABLES,
                self::PACKAGE_TABLES,
                [self::tablaDeAudits()],
            ));

            if ($sueltas !== []) {
                $hallazgos[] = new Finding(Severity::Note, 'Tablas sin un modelo en tu código, donde suelen vivir las relaciones: '.implode(', ', $sueltas).'. Lo que cambia ahí no deja registro.');
            }

            return [array_values(array_unique(array_filter($casos))), $hallazgos];
        } catch (QueryException $error) {
            return [null, [Finding::failure("No se pudo leer la base: {$error->getMessage()}")]];
        }
    }

    private function delServidor(DatabaseServer $servidor): Finding
    {
        if ($servidor->verdict !== 'aceptado') {
            return Finding::failure("El servidor de la actividad es {$servidor->name} y el paquete no corre ahí: usa Postgres 16 o posterior, MySQL 8.4 o MariaDB 10.11, 11.4 u 11.8.");
        }

        // Galera confirma en varios servidores a la vez, y el candado de la cadena vive en uno (decisión 31). No está medido.
        if (DatabaseServer::driver() !== 'pgsql' && (DB::connection(config('activity.connection') ?: null)->selectOne("show variables like 'wsrep_on'")->Value ?? 'OFF') === 'ON') {
            return Finding::failure("El servidor es {$servidor->name} en un clúster de Galera, y el paquete no está medido ahí.");
        }

        return Finding::ok("El servidor es {$servidor->name}.");
    }

    /** @return array{?string, list<Finding>} */
    private function deAudits(): array
    {
        $conexion = DB::connection(config('audit.drivers.database.connection'));
        $tabla = self::tablaDeAudits();

        if (! $conexion->getSchemaBuilder()->hasTable($tabla)) {
            return [null, []];
        }

        if ($conexion->getSchemaBuilder()->hasColumn($tabla, 'hash')) {
            return [self::INSTALLED, [new Finding(Severity::Note, "«{$tabla}» ya es la del paquete, con {$this->filas($conexion, $tabla)}.")]];
        }

        if (! $conexion->getSchemaBuilder()->hasColumns($tabla, ['auditable_type', 'created_at'])) {
            return ['lleva una bitácora propia', [Finding::failure("«{$tabla}» ya existe y no es de owen-it ni del paquete. Cámbiale el nombre, o dile a owen-it otra tabla en audit.drivers.database.table.")]];
        }

        $resumen = $conexion->table($tabla)->selectRaw('count(*) as filas, min(created_at) as desde, max(created_at) as hasta')->first();

        return (int) $resumen->filas === 0
            ? [null, [Finding::ok("«{$tabla}» está vacía: el paso 4 de la guía la quita sin perder nada.")]]
            : ['ya guarda cambios, sin protección', [new Finding(Severity::Warning, "«{$tabla}» tiene {$this->filas($conexion, $tabla)}, del ".substr((string) $resumen->desde, 0, 10).' al '.substr((string) $resumen->hasta, 0, 10).'. '
                .'Si importan, no corras el paso 4: sigue «Si `audits` ya tiene filas», al final de INSTALL.md, que las copia a la cadena. La copia prueba que nada cambió desde ese día, no que antes fuera cierto.')]];
    }

    /** @return array{?string, list<Finding>} */
    private function deActivityLog(): array
    {
        $conexion = DB::connection(config('activity.connection') ?: null);

        return match (true) {
            ! $conexion->getSchemaBuilder()->hasTable('activity_log') => [null, []],
            ($ajena = TableShape::foreign($conexion, 'activity_log')) !== null => ['usa otro paquete de registro', [Finding::failure("{$ajena->message} Tiene {$this->filas($conexion, 'activity_log')}.")]],
            default => [self::INSTALLED, [new Finding(Severity::Note, "«activity_log» ya es la del paquete, con {$this->filas($conexion, 'activity_log')}.")]],
        };
    }

    /**
     * Con la auditoría o la actividad en otra base, la tabla del mismo nombre
     * que se queda en la principal no estorba. Por eso es fácil olvidarla.
     *
     * @return array{?string, list<Finding>}
     */
    private function deLaPrincipal(Connection $principal, string $tabla, ?string $suya, string $caso): array
    {
        $donde = fn (Connection $conexion): array => Arr::only($conexion->getConfig(), ['host', 'port', 'unix_socket', 'database', 'search_path']);
        $esquema = $principal->getSchemaBuilder();

        // Dos conexiones con otro nombre pueden ser la misma base: ahí la tabla ya se revisó.
        if ($donde(DB::connection($suya ?: null)) == $donde($principal) || ! $esquema->hasTable($tabla) || ! $principal->table($tabla)->exists()) {
            return [null, []];
        }

        return [$esquema->hasColumn($tabla, 'hash') ? self::INSTALLED : $caso, [new Finding(Severity::Warning, "«{$tabla}» se queda en la conexión principal, con {$this->filas($principal, $tabla)}, y el paquete escribe en otra base. Nada la toca y nada la va a leer: decide si esa historia se conserva ahí.")]];
    }

    /**
     * Lo que por su nombre parece una bitácora. Se lista y no se importa:
     * solo el sistema sabe si es rastro de personas, dato del negocio o ruido
     * técnico.
     *
     * @return array{?string, list<Finding>}
     */
    private function deLoHechoEnCasa(Connection $conexion): array
    {
        $tablas = array_diff($this->tablas($conexion), self::PACKAGE_TABLES, self::FRAMEWORK_TABLES, [self::tablaDeAudits()]);
        $bitacoras = array_map(fn (string $tabla): string => "{$tabla} ({$this->filas($conexion, $tabla)})", array_values((array) preg_grep(self::LOG_NAME, $tablas)));
        $columnas = [];

        foreach ($tablas as $tabla) {
            foreach (array_intersect($conexion->getSchemaBuilder()->getColumnListing($tabla), self::AUTHOR_COLUMNS) as $columna) {
                $columnas[] = "{$tabla}.{$columna}";
            }
        }

        $hallazgos = array_filter([
            $bitacoras === [] ? null : new Finding(Severity::Warning, 'Por su nombre parecen bitácoras: '.implode(', ', $bitacoras).'. El paquete no las toca ni las importa: decide cuáles se quedan y cuáles se retiran.'),
            $columnas === [] ? null : new Finding(Severity::Note, 'Columnas que guardan quién hizo el último cambio: '.implode(', ', $columnas).'. Solo recuerdan a la última persona.'),
        ]);

        return [$hallazgos === [] ? null : 'lleva una bitácora propia', array_values($hallazgos)];
    }

    /**
     * @param  list<Model>  $modelos
     * @param  list<string>  $ilegibles
     * @return list<Finding>
     */
    private function deLosModelos(array $modelos, array $ilegibles): array
    {
        $nombres = fn (array $cuales): string => implode(', ', array_map(class_basename(...), $cuales));
        [$registrados, $sinRegistro] = Arr::partition($modelos, fn (Model $modelo): bool => $modelo instanceof Auditable);
        $sinAlias = array_filter($modelos, $this->sinAlias(...));
        $conLimite = array_filter($registrados, fn (Auditable $modelo): bool => $modelo->getAuditThreshold() > 0);

        return array_values(array_filter([
            $modelos === [] ? new Finding(Severity::Note, 'No hay modelos en las carpetas que carga tu composer.json.') : null,
            $registrados === [] ? null : new Finding(Severity::Note, 'Se '.(count($registrados) === 1 ? 'registra' : 'registran').' '.count($registrados).' de '.count($modelos)." modelos: {$nombres($registrados)}."),
            $sinRegistro === [] ? null : new Finding(Severity::Warning, "No se registran, y nada dice si es a propósito: {$nombres($sinRegistro)}."),
            $sinAlias === [] ? null : new Finding(Severity::Warning, "Sin alias: {$nombres($sinAlias)}. Cada registro guarda el nombre completo de la clase y después no se puede corregir: si la clase cambia de carpeta, su historia se queda atrás. "
                .'Dales un alias con Relation::morphMap() antes de migrar. Los que ya tienen historia se dejan así, y si un día se mudan, su alias es el nombre viejo de la clase.'),
            $conLimite === [] ? null : Finding::failure("owen-it guarda solo los últimos registros de {$nombres($conLimite)} y borra los demás. La base rechaza ese borrado, y el modelo deja de poder guardarse. Pon audit.threshold en 0 y quita \$auditThreshold de esos modelos."),
            $ilegibles === [] ? null : new Finding(Severity::Note, 'No se pudieron cargar, así que no se sabe si son modelos: '.implode(', ', $ilegibles).'.'),
        ]));
    }

    private function sinAlias(Model $modelo): bool
    {
        try {
            return $modelo->getMorphClass() === $modelo::class;
        } catch (ClassMorphViolationException) {
            // Con enforceMorphMap, Laravel no contesta: lanza.
            return true;
        }
    }

    /** @return list<Finding> */
    private function deLosUsuarios(): array
    {
        $proveedores = array_unique(array_filter(array_column((array) config('auth.guards'), 'provider')));
        $usuarios = array_values(array_unique(array_filter(
            array_map(fn (string $proveedor): string => (string) config("auth.providers.{$proveedor}.model"), $proveedores),
            fn (string $clase): bool => is_subclass_of($clase, Model::class),
        )));
        $conTexto = array_filter($usuarios, fn (string $clase): bool => (new $clase)->getKeyType() !== 'int');
        $porCliente = in_array('Stancl\\Tenancy\\Bootstrappers\\DatabaseTenancyBootstrapper', (array) config('tenancy.bootstrappers'), true)
            || filled(config('multitenancy.tenant_database_connection_name'));

        return array_values(array_filter([
            count($usuarios) > 1 ? Finding::failure('Entra más de un tipo de usuario ('.implode(', ', $usuarios).'). La actividad guarda el id del usuario sin decir de qué tipo es, y el 7 de uno se confundiría con el 7 del otro.') : null,
            $conTexto === [] ? null : Finding::failure('El id de '.implode(', ', $conTexto).' no es un número entero, y la actividad lo guarda como número: cada hecho con usuario fallaría.'),
            $porCliente ? Finding::failure('El sistema usa una base de datos por cliente. El paquete espera una sola cadena por instalación, y no está medido así.') : null,
            ! RolePackage::isUsed() ? null : (($falta = RolePackage::missing()) === null
                ? Finding::ok('Hay roles y permisos, y cada cambio quedará en la auditoría.')
                : new Finding(Severity::Warning, "Hay roles y permisos, y cambiarlos puede no dejar registro: {$falta}")),
        ]));
    }

    /**
     * Hasta dónde llegó la guía. Recién agregado el paquete no hay nada que decir.
     *
     * @return list<Finding>
     */
    private function delPaquete(bool $migrado): array
    {
        $usa = fn (string $clave, string $clase): bool => is_string(config($clave)) && is_a(config($clave), $clase, true);
        $pasos = [
            2 => is_file(config_path('activity.php')),
            3 => $usa('audit.implementation', Audit::class) && $usa('audit.resolvers.tags', AuditTagsResolver::class) && config('audit.console') === true,
            5 => filled(config('activity.chain.key')),
            6 => $migrado,
        ];
        $hechos = array_keys(array_filter($pasos));
        $faltan = array_keys(array_diff_key($pasos, array_flip($hechos)));

        return match (true) {
            $faltan === [] || $migrado => [new Finding(Severity::Note, 'Lo que le falte a la instalación lo dice php artisan activity:doctor.')],
            $hechos === [] => [],
            default => [new Finding(Severity::Note, 'De la guía ya '.(count($hechos) === 1 ? 'está hecho' : 'están hechos').' '.$this->enumera($hechos).'. '.(count($faltan) === 1 ? 'Falta ' : 'Faltan ').$this->enumera($faltan, '').'.')],
        };
    }

    /** @param  list<int>  $pasos */
    private function enumera(array $pasos, string $antes = 'paso '): string
    {
        return Arr::join(array_map(fn (int $paso, int $orden): string => 'el '.($orden === 0 ? $antes : '').$paso, $pasos, array_keys($pasos)), ', ', ' y ');
    }

    private function filas(Connection $conexion, string $tabla): string
    {
        $filas = $conexion->table($tabla)->count();

        return number_format($filas).' '.Str::plural('fila', $filas);
    }

    /** @return list<string> las tablas de la base, o del esquema, de esa conexión */
    private function tablas(Connection $conexion): array
    {
        $esquema = $conexion->getSchemaBuilder();

        return array_column($esquema->getTables($esquema->getCurrentSchemaName()), 'name');
    }

    private static function tablaDeAudits(): string
    {
        return config('audit.drivers.database.table', 'audits');
    }
}
