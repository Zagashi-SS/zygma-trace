<?php

declare(strict_types=1);

namespace Zygma\Trace\Console;

use Carbon\CarbonImmutable;
use Closure;
use Zygma\Trace\ChainRegistry;
use Zygma\Trace\Diagnostics\Finding;
use Zygma\Trace\Diagnostics\Severity;
use Zygma\Trace\Diagnostics\TableShape;
use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\AuditTagsResolver;
use Zygma\Trace\Support\HostModels;
use Zygma\Trace\Support\ModelDecisions;
use Zygma\Trace\Support\RolePackage;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use PDOException;
use RuntimeException;

/**
 * Revisa lo que una prueba no ve de una instalación: el servidor, el esquema
 * real, quién puede tocar las tablas y la config del anfitrión.
 *
 * Corre con la cuenta de la app, porque revisa lo que esa cuenta puede hacer.
 * En `production` cualquier falla da código de salida distinto de cero; fuera
 * de ahí las fallas se muestran como avisos.
 */
class Doctor extends Command
{
    /** Las formas de declarar que cualquiera es un proxy de confianza: el comodín, quien llame y las redes que abarcan todo. */
    private const array ANY_PROXY = ['*', '**', 'REMOTE_ADDR', '0.0.0.0/0', '::/0'];

    /** Con una verificación al día y su margen, una cabeza más vieja que esto dice que el schedule no corre. */
    private const int STALE_AFTER_HOURS = 48;

    protected $signature = 'activity:doctor
        {--owner= : Una conexión de config/database.php con la cuenta que migra, para revisar lo que la cuenta de la app no puede ver}';

    protected $description = 'Revisa que la trazabilidad quedó bien instalada y dice qué falta';

    public function handle(): int
    {
        $enProduccion = $this->laravel->environment('production');
        $fallas = 0;

        foreach ($this->hallazgos() as $hallazgo) {
            $esFalla = $hallazgo->severity === Severity::Failure;
            $fallas += $esFalla ? 1 : 0;

            $this->line(match (true) {
                $esFalla && $enProduccion => '<error>FALLA </error> ',
                $esFalla, $hallazgo->severity === Severity::Warning => '<comment>AVISO </comment> ',
                $hallazgo->severity === Severity::Note => 'LÍMITE ',
                default => '<info>BIEN  </info> ',
            }.$hallazgo->message);
        }

        $this->newLine();

        if ($fallas > 0 && $enProduccion) {
            $this->error("La trazabilidad no está bien instalada: {$fallas} ".($fallas === 1 ? 'falla' : 'fallas').'.');

            return self::FAILURE;
        }

        // Fuera de `production` nada detiene, pero un «sin fallas» a secas diría lo que no es.
        $fallas > 0
            ? $this->warn("Avisos que en production serían fallas: {$fallas}.")
            : $this->info('Sin fallas.');

        return self::SUCCESS;
    }

    /** @return list<Finding> */
    private function hallazgos(): array
    {
        return [
            ...$this->delMotor(),
            ...$this->deLaCadena(),
            ...$this->deOwenIt(),
            ...$this->deLosModelos(),
            ...$this->deLosRoles(),
            ...$this->delAnfitrion(),
        ];
    }

    /**
     * Lo que se revisa en la base: lo que solo el motor sabe, conexión por
     * conexión, y la última verificación de cada cadena. Con un motor que el
     * paquete no soporta, no hay más que decir de la base.
     *
     * @return list<Finding>
     */
    private function delMotor(): array
    {
        try {
            $motor = $this->laravel->make(Engine::class);
        } catch (RuntimeException $error) {
            return [Finding::failure($error->getMessage().' Apunta la conexión de la actividad (ACTIVITY_DB_CONNECTION, o la principal) a uno de esos tres motores.')];
        }

        $hallazgos = [];
        $dueno = null;

        if (filled($nombre = $this->option('owner'))) {
            if (is_array(config("database.connections.{$nombre}"))) {
                $dueno = DB::connection($nombre);
            } else {
                $hallazgos[] = Finding::failure("La conexión «{$nombre}» de --owner no está en config/database.php. Declárala ahí, con la cuenta que migra.");
            }
        }

        $donde = fn (Connection $conexion): array => [$conexion->getConfig('host'), $conexion->getConfig('port'), $conexion->getConfig('unix_socket'), $conexion->getDatabaseName()];
        $porConexion = [];

        foreach (ChainRegistry::all() as $tabla => $modelo) {
            $porConexion[(new $modelo)->getConnection()->getName()][$tabla] = $modelo;
        }

        foreach ($porConexion as $nombre => $cadenas) {
            try {
                $app = DB::connection($nombre);
                // La conexión de quien migra solo sirve si entra a esta misma base, en este mismo servidor.
                $suDueno = $dueno !== null && $donde($dueno) == $donde($app) ? $dueno : null;

                array_push($hallazgos, ...$motor->diagnose($app, $suDueno, $cadenas), ...$this->deLaUltimaVerificacion($cadenas));
            } catch (PDOException $error) {
                $hallazgos[] = Finding::failure("No se pudo revisar la conexión «{$nombre}»: {$error->getMessage()}");
            }
        }

        return $hallazgos;
    }

    /** @return list<Finding> */
    private function deLaCadena(): array
    {
        $publicada = ' Si publicaste config/activity.php, su `chain` tiene que traer `key` y `heads_to`: lo que no traiga queda sin valor.';

        return [
            filled(config('activity.chain.key'))
                ? Finding::ok('La cadena tiene su llave.')
                : Finding::failure('Falta la llave de la cadena: sin ella ningún eslabón se puede firmar. Genera una, guárdala fuera de la base y ponla en AUDIT_CHAIN_KEY.'.$publicada),
            filled(config('activity.chain.heads_to'))
                ? Finding::ok('El ancla tiene destino: '.config('activity.chain.heads_to').'.')
                : Finding::failure('Falta el destino del ancla: sin él nadie fuera del servidor guarda la cabeza de cada cadena. Pon un correo en AUDIT_HEADS_TO.'.$publicada),
        ];
    }

    /** @return list<Finding> */
    private function deOwenIt(): array
    {
        $usa = fn (string $clave, string $clase): bool => is_string(config($clave)) && is_a(config($clave), $clase, true);

        return [
            $usa('audit.implementation', Audit::class)
                ? Finding::ok('owen-it guarda con el Audit del paquete.')
                : Finding::failure('owen-it no guarda con el Audit del paquete: sus registros no se encadenan. En config/audit.php, pon `implementation` en '.Audit::class.'.'),
            $usa('audit.resolvers.tags', AuditTagsResolver::class)
                ? Finding::ok('owen-it usa el resolvedor de tags del paquete.')
                : Finding::failure('owen-it no usa el resolvedor de tags del paquete: los registros salen sin canal ni traza. En config/audit.php, pon `resolvers.tags` en '.AuditTagsResolver::class.'.'),
            config('audit.console') === true
                ? Finding::ok('owen-it audita también la consola.')
                : Finding::failure('owen-it no audita lo que cambia un comando, un seeder ni un job. En config/audit.php, pon `console` en true.'),
            ($limite = (int) config('audit.threshold')) > 0
                ? Finding::failure("audit.threshold es {$limite}: owen-it borra los registros que pasan de ese número, la base lo rechaza y el modelo deja de poder guardarse. En config/audit.php, pon `threshold` en 0.")
                : Finding::ok('owen-it no borra registros viejos.'),
        ];
    }

    /**
     * Un modelo sin decidir es un aviso y no una falla: detener un despliegue
     * por eso llevaría a registrarlo sin mirar. Quien falla es la batería.
     *
     * @return list<Finding>
     */
    private function deLosModelos(): array
    {
        $codigo = $this->laravel->make(HostModels::class);
        $modelos = ModelDecisions::of($codigo->all(), $codigo->unreadable);
        $nombres = fn (array $clases): string => implode(', ', array_map(class_basename(...), $clases));
        [$registrados, $excluidos, $pendientes, $ilegibles] = array_map(count(...), [$modelos->recorded, $modelos->excluded, $modelos->pending, $modelos->unreadable]);
        $total = $modelos->count();

        $cuenta = "De {$total} ".($total === 1 ? 'modelo' : 'modelos').", {$registrados} ".($registrados === 1 ? 'se registra' : 'se registran')
            .", {$excluidos} ".($excluidos === 1 ? 'se excluye' : 'se excluyen').' con su motivo'
            ." y {$pendientes} ".($pendientes === 1 ? 'está pendiente' : 'están pendientes');

        return array_values(array_filter([
            match (true) {
                $total === 0 => new Finding(Severity::Note, 'No hay modelos en las carpetas que carga tu composer.json: no se puede decir si alguno falta de registrar.'),
                $pendientes === 0 => Finding::ok("{$cuenta}."),
                default => new Finding(Severity::Warning, "{$cuenta}: {$nombres($modelos->pending)}. Nada dice si es a propósito. Haz que owen-it los audite, o exclúyelos con su motivo desde el provider de su módulo, con ActivityCatalog::exclude()."),
            },
            $modelos->contradicted === [] ? null : new Finding(Severity::Warning, "{$nombres($modelos->contradicted)} ".(count($modelos->contradicted) === 1 ? 'está excluido y se registra igual' : 'están excluidos y se registran igual').': excluir no apaga owen-it. Quítale la auditoría al modelo, o quita la exclusión.'),
            $modelos->aliasWarning(),
            $ilegibles === 0 ? null : new Finding(Severity::Note, "{$ilegibles} ".($ilegibles === 1 ? 'clase no se pudo cargar, así que no se sabe si es un modelo' : 'clases no se pudieron cargar, así que no se sabe si son modelos').'. Las nombra php artisan activity:survey.'),
        ]));
    }

    /** @return list<Finding> */
    private function deLosRoles(): array
    {
        if (! RolePackage::isUsed()) {
            return [];
        }

        return [($falta = RolePackage::missing()) === null
            ? Finding::ok('Cada cambio de rol y de permiso queda en la auditoría.')
            : Finding::failure("Un cambio de rol o de permiso puede no quedar registrado: {$falta}")];
    }

    /** @return list<Finding> */
    private function delAnfitrion(): array
    {
        $proveedor = (string) config('activity.actor.provider');
        $proxies = $this->proxiesDeConfianza();
        $conexion = (string) config('queue.default');
        $driver = (string) config("queue.connections.{$conexion}.driver");
        $cola = (string) (config('activity.queue') ?: config("queue.connections.{$conexion}.queue", 'default'));

        return [
            is_array(config("auth.providers.{$proveedor}"))
                ? Finding::ok("El actor de cada hecho se busca en el proveedor «{$proveedor}».")
                : Finding::failure("activity.actor.provider apunta a «{$proveedor}», que no está en auth.providers: cada evento trazable con actor fallaría. Pon ahí el proveedor donde viven tus usuarios."),
            array_intersect($proxies, self::ANY_PROXY) !== []
                ? Finding::failure('Los proxies de confianza están abiertos ('.implode(', ', array_intersect($proxies, self::ANY_PROXY)).'): la IP y la ubicación de cada hecho, y la IP de cada auditoría, las diría el cliente, que puede mandar esas cabeceras. Declara las direcciones de tus proxies en trustProxies(at: [...]), en bootstrap/app.php.')
                : Finding::ok('Los proxies de confianza están acotados.'),
            // Por el driver y no por el nombre: una conexión puede llamarse de otro modo y ser `sync`.
            $driver === 'sync'
                ? Finding::failure("La cola por defecto («{$conexion}») usa el driver sync: los hechos se escriben dentro de la petición. Define QUEUE_CONNECTION con una cola de verdad y deja un worker corriendo.")
                : Finding::ok("Los hechos se escriben por la cola «{$cola}» de la conexión «{$conexion}», con el driver {$driver}. Si ese driver usa un worker, tiene que estar corriendo, y uno solo en todo el sistema atiende esa cola: con dos, la cadena de hechos se bifurca. La elige ACTIVITY_QUEUE."),
            // Apagado es como nace y no es una falla, pero sin decirlo una instalación sin un solo hecho se ve igual que una sana.
            config('activity.enabled') === true
                ? Finding::ok('El registro de actividad está encendido: los accesos y los demás hechos se anotan.')
                : new Finding(Severity::Warning, 'El registro de actividad está apagado: no se anota ningún acceso ni ningún otro hecho. Así nace, porque guarda IP y ubicación. Se enciende con ACTIVITY_LOG_ENABLED=true cuando el aviso de privacidad del sistema declare lo que registra. Después, si la config está en caché, se rehace con php artisan config:cache, y se reinicia el worker, que ya leyó la configuración: php artisan queue:restart.'),
        ];
    }

    /**
     * Lo que el anfitrión declaró con `trustProxies(at: …)`, que Laravel guarda
     * sin una forma pública de leerlo, o la config de respaldo. Una lista
     * puede venir como texto separado por comas.
     *
     * @return list<string>
     */
    private function proxiesDeConfianza(): array
    {
        $proxies = Closure::bind(fn () => TrustProxies::$alwaysTrustProxies, null, TrustProxies::class)() ?: config('trustedproxy.proxies');

        return array_values(array_map(trim(...), is_string($proxies) ? explode(',', $proxies) : Arr::wrap($proxies)));
    }

    /**
     * Cada cadena registrada guarda su cabeza al verificarse. Sin una cabeza
     * reciente nadie notaría que le borraron la cola.
     *
     * @param  array<string, class-string<Model>>  $cadenas
     * @return list<Finding>
     */
    private function deLaUltimaVerificacion(array $cadenas): array
    {
        $hallazgos = [];

        foreach ($cadenas as $tabla => $modelo) {
            $conexion = (new $modelo)->getConnection();

            // Lo dice ya la revisión del motor, y de una tabla ajena no hay cadena que verificar.
            if ((TableShape::absent($conexion, $tabla) ?? TableShape::foreign($conexion, $tabla)) !== null) {
                continue;
            }

            $cabeza = $modelo::lastHead();
            $programa = 'Programa su comando de verificación en el schedule del anfitrión, antes de chains:send-heads.';

            $hallazgos[] = match (true) {
                // Una cadena sin filas no guarda cabeza: no hay nada que exigirle todavía.
                $cabeza === null && $modelo::query()->doesntExist() => Finding::ok("La cadena «{$tabla}» está vacía: todavía no hay nada que verificar."),
                // Sigue siendo falla aunque la fila sea de hace un minuto: la primera verificación con filas va a mano (DTR-42).
                $cabeza === null => Finding::failure("La cadena «{$tabla}» nunca se ha verificado. La primera verificación con filas se corre a mano, sin esperar al schedule: corre su comando de verificación. {$programa} Si ya se había verificado, el disco `local` no se conservó entre despliegues: sin él no se nota una cola borrada."),
                CarbonImmutable::parse($cabeza['at'])->lt(now()->subHours(self::STALE_AFTER_HOURS)) => Finding::failure("La cadena «{$tabla}» se verificó por última vez hace más de ".self::STALE_AFTER_HOURS." horas, el {$cabeza['at']}. {$programa}"),
                default => Finding::ok("La cadena «{$tabla}» se verificó el {$cabeza['at']}."),
            };
        }

        return $hallazgos;
    }
}
