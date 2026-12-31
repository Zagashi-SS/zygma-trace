<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Closure;
use Zygma\Trace\ActivityCatalog;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\AuditTagsResolver;
use Zygma\Trace\Support\HostModels;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Nota;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Pedido;
use Zygma\Trace\Tests\Support\Cliente;
use Zygma\Trace\Tests\Support\Usuario;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * `activity:survey` sobre los sistemas de los que parte una instalación. Corre
 * antes de migrar, con la cuenta de siempre: cada prueba empieza con la base
 * del anfitrión sin nada del paquete.
 */
class SurveyTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['auth.providers.users.model' => Usuario::class]);
        $this->app->instance(HostModels::class, new HostModels([
            'Zygma\\Trace\\Tests\\Support\\Anfitrion\\' => [__DIR__.'/../Support/Anfitrion'],
        ]));

        $this->vaciarLaBase();
        $this->comoDueno(function (Connection $dueno): void {
            foreach (['pedidos', 'notas', 'nota_pedido', 'sessions'] as $tabla) {
                $dueno->getSchemaBuilder()->create($tabla, fn (Blueprint $columnas) => $columnas->id());
            }
        });
    }

    protected function tearDown(): void
    {
        Relation::morphMap([], false);
        Relation::requireMorphMap(false);

        parent::tearDown();
    }

    public function test_un_sistema_sin_historial_no_tiene_bloqueos(): void
    {
        [$salida, $codigo] = $this->reconocer();

        $this->assertStringContainsString('Caso: no guarda historial.', $salida);
        $this->assertStringContainsString('Bloqueos: 0.', $salida);
        $this->assertSame(0, $codigo);
    }

    /** Lo corre quien todavía no decide nada: no puede dejar huella. */
    public function test_solo_lee(): void
    {
        $escribe = [];
        DB::listen(function (QueryExecuted $consulta) use (&$escribe): void {
            if (! preg_match('/^\s*(select|show)\b/i', $consulta->sql)) {
                $escribe[] = $consulta->sql;
            }
        });

        $this->reconocer(function (Connection $dueno): void {
            $this->auditsDeOwenItConHistoria($dueno);
            $this->activityLogDeSpatie($dueno);
        }, function () use (&$escribe): void {
            $escribe = [];
        });

        $this->assertSame([], $escribe);
    }

    public function test_una_audits_con_filas_se_conserva_y_no_bloquea(): void
    {
        [$salida, $codigo] = $this->reconocer($this->auditsDeOwenItConHistoria(...));

        $this->assertStringContainsString('Caso: ya guarda cambios, sin protección.', $salida);
        $this->assertStringContainsString('«audits» tiene 4 filas, del 2026-03-01 al 2026-11-01', $salida);
        $this->assertStringContainsString('Si `audits` ya tiene filas', $salida);
        $this->assertSame(0, $codigo);
    }

    public function test_una_audits_vacia_se_puede_quitar(): void
    {
        [$salida] = $this->reconocer(function (Connection $dueno): void {
            $this->auditsDeOwenItConHistoria($dueno);
            $dueno->table('audits')->delete();
        });

        $this->assertStringContainsString('Caso: no guarda historial.', $salida);
        $this->assertStringContainsString('«audits» está vacía', $salida);
    }

    public function test_la_activity_log_de_otro_paquete_es_un_bloqueo(): void
    {
        [$salida, $codigo] = $this->reconocer($this->activityLogDeSpatie(...));

        $this->assertStringContainsString('Caso: usa otro paquete de registro.', $salida);
        $this->assertStringContainsString('«activity_log» ya existe y es de otro paquete', $salida);
        $this->assertStringContainsString('Tiene 1 fila.', $salida);
        $this->assertStringContainsString('Bloqueos: 1.', $salida);
        $this->assertSame(1, $codigo);
    }

    /** Mandar la actividad a otra base quita el bloqueo, no la historia: tiene que seguir a la vista. */
    public function test_la_historia_que_se_queda_en_la_conexion_principal_se_sigue_diciendo(): void
    {
        [$salida, $codigo] = $this->reconocer(function (Connection $dueno): void {
            $this->auditsDeOwenItConHistoria($dueno);
            $this->activityLogDeSpatie($dueno);
        }, fn () => config([
            // La base que trae el servidor: no tiene nada del paquete, y aquí solo se lee.
            'database.connections.aparte' => ['database' => self::enMySql() ? 'mysql' : 'postgres'] + config('database.connections.raiz'),
            'activity.connection' => 'aparte',
            'audit.drivers.database.connection' => 'aparte',
        ]));

        $this->assertStringContainsString('usa otro paquete de registro', $salida);
        $this->assertStringContainsString('ya guarda cambios, sin protección', $salida);
        $this->assertStringContainsString('«activity_log» se queda en la conexión principal, con 1 fila', $salida);
        $this->assertStringContainsString('«audits» se queda en la conexión principal, con 4 filas', $salida);
        $this->assertSame(0, $codigo);
    }

    /** Otro nombre de conexión no es otra base: ahí la tabla ajena sigue estorbando. */
    public function test_otra_conexion_a_la_misma_base_no_quita_el_bloqueo(): void
    {
        config(['database.connections.gemela' => config('database.connections.duena')]);

        [$salida, $codigo] = $this->reconocer($this->activityLogDeSpatie(...), fn () => config(['activity.connection' => 'gemela']));

        $this->assertStringContainsString('es de otro paquete', $salida);
        $this->assertStringNotContainsString('conexión principal', $salida);
        $this->assertSame(1, $codigo);
    }

    public function test_dos_historiales_a_la_vez_se_dicen_los_dos(): void
    {
        [$salida] = $this->reconocer(function (Connection $dueno): void {
            $this->auditsDeOwenItConHistoria($dueno);
            $this->activityLogDeSpatie($dueno);
        });

        $this->assertStringContainsString('Caso: ya guarda cambios, sin protección; usa otro paquete de registro.', $salida);
    }

    public function test_una_bitacora_propia_se_lista_con_sus_filas(): void
    {
        [$salida, $codigo] = $this->reconocer(function (Connection $dueno): void {
            $dueno->getSchemaBuilder()->create('http_logs', fn (Blueprint $tabla) => $tabla->id());
            $dueno->table('http_logs')->insert([['id' => 1], ['id' => 2]]);
            $dueno->getSchemaBuilder()->table('pedidos', fn (Blueprint $tabla) => $tabla->unsignedBigInteger('updated_by')->nullable());
        });

        $this->assertStringContainsString('Caso: lleva una bitácora propia.', $salida);
        $this->assertStringContainsString('http_logs (2 filas)', $salida);
        $this->assertStringContainsString('pedidos.updated_by', $salida);
        $this->assertSame(0, $codigo);
    }

    public function test_dice_en_que_paso_se_quedo_una_instalacion_a_medias(): void
    {
        [$salida] = $this->reconocer(antes: fn () => config([
            'audit.implementation' => Audit::class,
            'audit.resolvers.tags' => AuditTagsResolver::class,
            'audit.console' => true,
            'activity.chain.key' => null,
        ]));

        $this->assertStringContainsString('De la guía ya está hecho el paso 3. Faltan el 2, el 5 y el 6.', $salida);
    }

    public function test_con_el_paquete_ya_instalado_manda_al_doctor(): void
    {
        [$salida, $codigo] = $this->reconocer(fn () => $this->assertSame(0, $this->artisan('migrate')->run()));

        $this->assertStringContainsString('Caso: el paquete ya creó sus tablas.', $salida);
        $this->assertStringContainsString('activity:doctor', $salida);
        $this->assertSame(0, $codigo);
    }

    public function test_dice_que_modelos_se_registran_cuales_no_y_cuales_no_tienen_alias(): void
    {
        Relation::morphMap(['pedido' => Pedido::class]);

        [$salida] = $this->reconocer();

        $this->assertStringContainsString('Se registra 1 de 2 modelos: Pedido.', $salida);
        $this->assertStringContainsString('No se registran, y nada dice si es a propósito: Nota.', $salida);
        $this->assertStringContainsString('Sin alias: Nota.', $salida);
        $this->assertStringContainsString('Tablas sin un modelo en tu código, donde suelen vivir las relaciones: nota_pedido.', $salida);
        $this->assertStringContainsString('No se pudieron cargar', $salida);
        $this->assertStringContainsString('Huerfano', $salida);
    }

    public function test_un_modelo_excluido_sale_con_su_motivo_y_no_como_pendiente(): void
    {
        ActivityCatalog::exclude([Nota::class => 'Es un borrador: se borra al enviarla.']);

        [$salida] = $this->reconocer();

        $this->assertStringContainsString('Se registra 1 de 2 modelos: Pedido.', $salida);
        $this->assertStringContainsString('DATO Se excluye con su motivo: Nota (Es un borrador: se borra al enviarla.)', $salida);
        $this->assertStringNotContainsString('nada dice si es a propósito', $salida);
        $this->assertStringContainsString('Sin alias: Pedido.', $salida, 'El excluido no deja filas: no necesita alias.');
    }

    /** Con historia, el alias correcto es el nombre que la clase ya tiene. Está declarado aunque no cambie nada hoy. */
    public function test_el_nombre_de_hoy_cuenta_como_alias(): void
    {
        Relation::morphMap([Pedido::class => Pedido::class, 'nota' => Nota::class]);

        [$salida] = $this->reconocer();

        $this->assertStringNotContainsString('Sin alias', $salida);
    }

    /** Con enforceMorphMap, preguntarle su alias a un modelo que no lo tiene lanza una excepción. */
    public function test_un_mapa_obligatorio_no_tira_el_comando(): void
    {
        Relation::enforceMorphMap(['pedido' => Pedido::class]);

        [$salida, $codigo] = $this->reconocer();

        $this->assertStringContainsString('Sin alias: Nota.', $salida);
        $this->assertStringContainsString('Bloqueos: 0.', $salida);
        $this->assertSame(0, $codigo);
    }

    /** owen-it borra los registros que pasan del límite, y la base lo rechaza: el modelo deja de poder guardarse. */
    public function test_un_limite_de_historial_es_un_bloqueo(): void
    {
        [$salida, $codigo] = $this->reconocer(antes: fn () => config(['audit.threshold' => 100]));

        $this->assertStringContainsString('owen-it guarda solo los últimos registros de Pedido', $salida);
        $this->assertSame(1, $codigo);
    }

    public function test_usuarios_con_id_de_texto_son_un_bloqueo(): void
    {
        [$salida, $codigo] = $this->reconocer(antes: fn () => config(['auth.providers.users.model' => Cliente::class]));

        $this->assertStringContainsString('no es un número entero', $salida);
        $this->assertSame(1, $codigo);
    }

    public function test_dos_tipos_de_usuario_con_acceso_propio_son_un_bloqueo(): void
    {
        [$salida, $codigo] = $this->reconocer(antes: fn () => config([
            'auth.providers.socios' => ['driver' => 'eloquent', 'model' => Pedido::class],
            'auth.guards.socios' => ['driver' => 'session', 'provider' => 'socios'],
        ]));

        $this->assertStringContainsString('más de un tipo de usuario', $salida);
        $this->assertSame(1, $codigo);
    }

    public function test_una_base_por_cliente_es_un_bloqueo(): void
    {
        foreach ([
            ['tenancy.bootstrappers' => ['Stancl\\Tenancy\\Bootstrappers\\DatabaseTenancyBootstrapper']],
            ['tenancy.bootstrappers' => [], 'multitenancy.tenant_database_connection_name' => 'tenant'],
        ] as $config) {
            [$salida, $codigo] = $this->reconocer(antes: fn () => config($config));

            $this->assertStringContainsString('una base de datos por cliente', $salida);
            $this->assertSame(1, $codigo);
        }
    }

    public function test_con_roles_dice_si_cambiarlos_dejara_registro(): void
    {
        $this->assertStringNotContainsString('rol', $this->reconocer()[0]);

        [$salida, $codigo] = $this->reconocer(antes: fn () => config(['permission.table_names.roles' => 'roles']));

        $this->assertStringContainsString('cambiarlos puede no dejar registro', $salida);
        $this->assertStringContainsString('pon `events_enabled` en true', $salida);
        $this->assertSame(0, $codigo);

        [$salida] = $this->reconocer(antes: fn () => config(['permission.events_enabled' => true]));

        $this->assertStringContainsString('cada cambio quedará en la auditoría', $salida);
    }

    public function test_un_prefijo_en_las_tablas_es_un_bloqueo(): void
    {
        config(['database.connections.con_prefijo' => ['prefix' => 'tienda_'] + config('database.connections.duena')]);

        [$salida, $codigo] = $this->reconocer(antes: fn () => config(['database.default' => 'con_prefijo']));

        $this->assertStringContainsString('prefijo «tienda_»', $salida);
        $this->assertSame(1, $codigo);
    }

    public function test_sin_conexion_lo_dice_y_no_se_cae(): void
    {
        config(['database.connections.nadie' => ['port' => '3999'] + config('database.connections.prueba')]);

        [$salida, $codigo] = $this->reconocer(antes: fn () => config(['database.default' => 'nadie']));

        $this->assertStringContainsString('No se pudo entrar a la base', $salida);
        $this->assertStringContainsString('Se registra 1 de 2 modelos', $salida);
        $this->assertSame(1, $codigo);
    }

    /** Galera no está medido, y un servidor suelto responde que no está en un clúster. */
    #[Group('solo-mariadb')]
    public function test_un_mariadb_suelto_no_pasa_por_un_cluster(): void
    {
        $this->assertStringNotContainsString('Galera', $this->reconocer()[0]);
    }

    /**
     * Prepara el sistema con la cuenta que migra y corre el comando con ella.
     *
     * @return array{string, int} lo que dijo, en una sola línea, y su código de salida
     */
    private function reconocer(?Closure $sistema = null, ?Closure $antes = null): array
    {
        return $this->comoDueno(function (Connection $dueno) use ($sistema, $antes): array {
            $sistema === null || $sistema($dueno);
            $antes === null || $antes();

            $codigo = Artisan::call('activity:survey');

            return [(string) preg_replace('/\s+/', ' ', Artisan::output()), $codigo];
        });
    }
}
