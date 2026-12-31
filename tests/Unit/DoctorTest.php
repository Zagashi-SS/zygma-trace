<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Zygma\Trace\ActivityCatalog;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\AuditTagsResolver;
use Zygma\Trace\Support\HostModels;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Huerfano;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Nota;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Pedido;
use Zygma\Trace\Tests\TestCase;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Storage;
use OwenIt\Auditing\Models\Audit as AuditDeOwenIt;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Lo que `activity:doctor` revisa sin tocar la base: la config del anfitrión.
 *
 * Cada prueba parte de una config correcta y descompone una sola cosa. El motor
 * de estas pruebas es sqlite, que el paquete no soporta, así que el doctor
 * siempre trae esa falla: aquí se mira el mensaje de cada revisión, y el verde
 * completo se prueba con un motor de verdad en `tests/Database/DoctorTest.php`.
 */
class DoctorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->app->detectEnvironment(fn (): string => 'production');

        config([
            'activity.chain.key' => 'llave-de-prueba',
            'activity.chain.heads_to' => 'ancla@ejemplo.test',
            'audit.implementation' => Audit::class,
            'audit.resolvers.tags' => AuditTagsResolver::class,
            'audit.console' => true,
            'queue.default' => 'database',
        ]);
    }

    protected function tearDown(): void
    {
        TrustProxies::flushState();
        Relation::morphMap([], false);

        parent::tearDown();
    }

    public function test_rechaza_un_motor_que_no_es_postgres_ni_mysql(): void
    {
        $this->artisan('activity:doctor')
            ->expectsOutputToContain('no en «sqlite»')
            ->assertExitCode(1);
    }

    public function test_un_limite_de_historial_de_owen_it_es_una_falla(): void
    {
        config(['audit.threshold' => 100]);

        $this->artisan('activity:doctor')
            ->expectsOutputToContain('audit.threshold es 100')
            ->assertExitCode(1);
    }

    public function test_fuera_de_production_una_falla_es_un_aviso_y_no_cambia_el_codigo_de_salida(): void
    {
        $this->app->detectEnvironment(fn (): string => 'local');

        $this->artisan('activity:doctor')
            ->expectsOutputToContain('AVISO')
            ->expectsOutputToContain('no en «sqlite»')
            ->expectsOutputToContain('Avisos que en production serían fallas: 1.')
            ->doesntExpectOutputToContain('FALLA')
            ->assertExitCode(0);
    }

    /** @param  array<string, mixed>  $config */
    #[DataProvider('configDescompuesta')]
    public function test_dice_que_le_falta_a_la_config_del_anfitrion(array $config, string $mensaje): void
    {
        // Con la config correcta el mensaje no sale: la revisión no falla siempre.
        $this->artisan('activity:doctor')->doesntExpectOutputToContain($mensaje);

        config($config);

        $this->artisan('activity:doctor')->expectsOutputToContain($mensaje)->assertExitCode(1);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function configDescompuesta(): array
    {
        return [
            'sin llave de la cadena' => [['activity.chain.key' => null], 'Falta la llave de la cadena'],
            'sin destino del ancla' => [['activity.chain.heads_to' => ''], 'Falta el destino del ancla'],
            'owen-it con su propio Audit' => [['audit.implementation' => AuditDeOwenIt::class], 'owen-it no guarda con el Audit del paquete'],
            'owen-it sin el resolvedor de tags' => [['audit.resolvers.tags' => null], 'owen-it no usa el resolvedor de tags del paquete'],
            'owen-it sin auditar la consola' => [['audit.console' => false], 'owen-it no audita lo que cambia un comando'],
            'roles con los avisos de Spatie apagados' => [['permission.table_names' => ['roles' => 'roles'], 'permission.events_enabled' => false], 'Un cambio de rol o de permiso puede no quedar registrado'],
            'proveedor del actor que no existe' => [['activity.actor.provider' => 'clientes'], 'no está en auth.providers'],
            'proxies de confianza abiertos en la config' => [['trustedproxy.proxies' => '*'], 'Los proxies de confianza están abiertos'],
            'proxies que confían en quien llame' => [['trustedproxy.proxies' => 'REMOTE_ADDR'], 'Los proxies de confianza están abiertos'],
            'proxies con una red que abarca todo' => [['trustedproxy.proxies' => '10.0.0.1, 0.0.0.0/0'], 'Los proxies de confianza están abiertos'],
            'cola sync' => [['queue.default' => 'sync'], 'usa el driver sync: los hechos se escriben dentro de la petición'],
            'cola con otro nombre y el driver sync' => [['queue.default' => 'ahora', 'queue.connections.ahora' => ['driver' => 'sync']], 'La cola por defecto («ahora») usa el driver sync'],
        ];
    }

    /** El límite de un solo worker es de la cola de los hechos, no de toda la conexión. */
    public function test_dice_por_que_cola_van_los_hechos_y_que_la_atiende_un_solo_worker(): void
    {
        $this->artisan('activity:doctor')
            ->expectsOutputToContain('Los hechos se escriben por la cola «default» de la conexión «database», con el driver database')
            ->expectsOutputToContain('uno solo en todo el sistema atiende esa cola');

        config(['activity.queue' => 'traza']);

        $this->artisan('activity:doctor')
            ->expectsOutputToContain('Los hechos se escriben por la cola «traza» de la conexión «database», con el driver database');
    }

    public function test_de_los_roles_habla_solo_si_el_sistema_los_usa(): void
    {
        $this->artisan('activity:doctor')->doesntExpectOutputToContain('cambio de rol');

        config(['permission.table_names' => ['roles' => 'roles'], 'permission.events_enabled' => true]);

        $this->artisan('activity:doctor')->expectsOutputToContain('Cada cambio de rol y de permiso queda en la auditoría.');
    }

    /** Un pendiente pide una decisión, no detiene un despliegue: la que falla es la batería. */
    public function test_dice_cuantos_modelos_hay_de_cada_estado_y_nombra_los_pendientes(): void
    {
        config(['activity.enabled' => true]);
        Relation::morphMap(['pedido' => Pedido::class]);
        $this->conLosModelosDelAnfitrion();

        $this->artisan('activity:doctor')
            ->expectsOutputToContain('AVISO  De 2 modelos, 1 se registra, 0 se excluyen con su motivo y 1 está pendiente: Nota.')
            ->expectsOutputToContain('ActivityCatalog::exclude()')
            ->expectsOutputToContain('1 clase no se pudo cargar')
            ->expectsOutputToContain('La trazabilidad no está bien instalada: 1 falla.');

        ActivityCatalog::exclude([Nota::class => 'Es un borrador.', Huerfano::class => 'No es un modelo.']);

        $this->artisan('activity:doctor')
            ->expectsOutputToContain('BIEN   De 2 modelos, 1 se registra, 1 se excluye con su motivo y 0 están pendientes.')
            ->doesntExpectOutputToContain('AVISO')
            ->doesntExpectOutputToContain('no se pudo cargar');
    }

    public function test_avisa_de_un_modelo_excluido_que_se_registra_igual(): void
    {
        $this->conLosModelosDelAnfitrion();
        ActivityCatalog::exclude([Pedido::class => 'Trae datos de salud.']);

        $this->artisan('activity:doctor')
            ->expectsOutputToContain('AVISO  Pedido está excluido y se registra igual');
    }

    /** Solo de los que dejan filas: uno pendiente todavía no guarda nada. */
    public function test_nombra_los_modelos_que_se_registran_sin_alias(): void
    {
        $this->conLosModelosDelAnfitrion();

        $this->artisan('activity:doctor')
            ->expectsOutputToContain('AVISO  Sin alias: Pedido.')
            ->expectsOutputToContain("Relation::morphMap(['Zygma\\Trace\\Tests\\Support\\Anfitrion\\Models\\Pedido' => Pedido::class])");

        // Lo que acaba de pedir. No cambia lo que se guarda hoy, y aun así cuenta como decidido.
        Relation::morphMap([Pedido::class => Pedido::class]);

        $this->artisan('activity:doctor')->doesntExpectOutputToContain('Sin alias');
    }

    /** Sin modelos que mirar, decir que están todos decididos sería falso. */
    public function test_sin_modelos_a_la_vista_no_dice_que_estan_decididos(): void
    {
        $this->app->instance(HostModels::class, new HostModels([]));

        $this->artisan('activity:doctor')
            ->expectsOutputToContain('LÍMITE No hay modelos en las carpetas que carga tu composer.json')
            ->doesntExpectOutputToContain('se registra');
    }

    public function test_los_proxies_abiertos_desde_bootstrap_tambien_cuentan(): void
    {
        TrustProxies::at('*');

        $this->artisan('activity:doctor')->expectsOutputToContain('Los proxies de confianza están abiertos');
    }

    public function test_los_proxies_abiertos_cuentan_aunque_no_haya_cabeceras_de_ubicacion(): void
    {
        // La IP de cada hecho y de cada auditoría también sale de lo que diga el proxy.
        TrustProxies::at('*');
        config(['activity.context.location_headers' => []]);

        $this->artisan('activity:doctor')->expectsOutputToContain('Los proxies de confianza están abiertos');
    }

    private function conLosModelosDelAnfitrion(): void
    {
        $this->app->instance(HostModels::class, new HostModels([
            'Zygma\\Trace\\Tests\\Support\\Anfitrion\\' => [__DIR__.'/../Support/Anfitrion'],
        ]));
    }
}
