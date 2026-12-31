<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\ActivityCatalog;
use Zygma\Trace\ActivityRecorder;
use Zygma\Trace\Enums\AccessActivity;
use Zygma\Trace\Models\Activity;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\HostModels;
use Zygma\Trace\Testing\AcceptanceBattery;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Huerfano;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Nota;
use Zygma\Trace\Tests\Support\Anfitrion\Models\Pedido;
use Zygma\Trace\Tests\Support\Cliente;
use Zygma\Trace\Tests\Support\ClienteQueSeRetira;
use Zygma\Trace\Tests\Support\ClienteSinPapelera;
use Zygma\Trace\Tests\Support\Usuario;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\SkippedTest;

/**
 * La batería de aceptación, extendida como la extiende un anfitrión: declara
 * su modelo auditado y la batería hace el resto.
 *
 * Cada prueba empieza con una fila ajena en cada cadena, que la batería tiene
 * que quitar antes de empezar: en un anfitrión la base no se rehace entre una
 * prueba y la siguiente.
 */
class BateriaDeAceptacionTest extends AnfitrionTestCase
{
    use AcceptanceBattery;

    protected ?string $duena = 'duena';

    protected ?string $deLaApp = null;

    /** @var class-string<Model> */
    private string $modelo = Cliente::class;

    private bool $conHechosPropios = false;

    private string $declarada = 'traza';

    protected function setUp(): void
    {
        parent::setUp();

        $this->registro();
        $this->hecho();

        // Lo que el entorno de pruebas de un anfitrión puede traer distinto:
        // la actividad apagada, sin llave, otra cola, su disco de verdad y
        // solo sus tipos de hecho. La batería lo fija ella al abrir.
        config(['activity.enabled' => false, 'activity.chain.key' => '', 'queue.default' => 'null', 'activity.kinds' => [AccessActivity::class]]);
        Storage::forgetDisk('local');

        // Un anfitrión con sus modelos ya decididos: Pedido se registra.
        $this->app->instance(HostModels::class, new HostModels([
            'Zygma\\Trace\\Tests\\Support\\Anfitrion\\' => [__DIR__.'/../Support/Anfitrion'],
        ]));
        ActivityCatalog::exclude([Nota::class => 'Es un borrador.', Huerfano::class => 'No es un modelo.']);
    }

    protected function auditedModel(): Model
    {
        return new ($this->modelo)(['nombre' => 'Pepe']);
    }

    protected function auditedChange(): array
    {
        return ['nombre' => 'José'];
    }

    protected function batteryDatabase(): string
    {
        return $this->declarada;
    }

    protected function ownerConnection(): ?string
    {
        return $this->duena;
    }

    protected function appConnection(): ?string
    {
        return $this->deLaApp;
    }

    protected function accessUser(string $password): Authenticatable
    {
        if ($this->conHechosPropios) {
            app(ActivityRecorder::class)->record(AccessActivity::PasswordReset, null);
        }

        return Usuario::create(['name' => 'Oscar Prueba', 'email' => 'oscar@ejemplo.test', 'password' => $password]);
    }

    public function test_al_cerrar_no_deja_rastro_y_las_cadenas_siguen_protegidas(): void
    {
        $this->test_entrar_salir_y_fallar_el_acceso_dejan_hechos_encadenados();
        $this->test_crear_actualizar_eliminar_y_restaurar_dejan_una_fila_por_cambio();
        $this->assertGreaterThan(0, Audit::query()->count() * Activity::query()->count() * Usuario::query()->count() * Cliente::query()->count());

        $this->closeAcceptanceBattery();

        $this->assertSame([0, 0, 0, 0], [Audit::query()->count(), Activity::query()->count(), Usuario::withTrashed()->count(), Cliente::withTrashed()->count()]);
        // Protegidas con el mensaje de la migración: a la cuenta dueña solo la frena el disparador.
        $this->registro();
        $this->hecho();
        $this->comoDueno(function (Connection $dueno): void {
            $this->assertStringContainsString(Audit::PROTECTION_MESSAGE, (string) $this->rechazo($dueno, "UPDATE audits SET event = 'alterado'"));
            $this->assertStringContainsString(Activity::PROTECTION_MESSAGE, (string) $this->rechazo($dueno, 'DELETE FROM activity_log'));
        });
    }

    /** Falla por cada cosa que nadie ha decidido, y dice cuál con el nombre completo de la clase. */
    public function test_un_modelo_sin_decidir_la_pone_en_rojo_y_lo_nombra(): void
    {
        $decidido = ActivityCatalog::excluidos();

        foreach ([
            'Falta decidir si se registran' => [Nota::class, Arr::except($decidido, Nota::class)],
            'No se pudieron cargar' => [Huerfano::class, Arr::except($decidido, Huerfano::class)],
            'Están excluidos y se registran igual' => [Pedido::class, [...$decidido, Pedido::class => 'Trae datos de salud.']],
        ] as $mensaje => [$clase, $motivos]) {
            config(['activity.excluded' => $motivos]);

            $error = $this->error(fn () => $this->test_cada_modelo_se_registra_o_se_excluye_con_su_motivo());

            $this->assertInstanceOf(AssertionFailedError::class, $error);
            $this->assertStringContainsString($mensaje, $error->getMessage());
            $this->assertStringContainsString($clase, $error->getMessage());
        }
    }

    /** Un anfitrión cuyas clases no se encuentran no puede salir en verde: se salta y lo dice. */
    public function test_sin_modelos_a_la_vista_no_da_la_decision_por_buena(): void
    {
        $this->app->instance(HostModels::class, new HostModels([]));

        $this->assertInstanceOf(SkippedTest::class, $this->error(fn () => $this->test_cada_modelo_se_registra_o_se_excluye_con_su_motivo()));
    }

    /** Las verificaciones guardan sus cabezas en el disco `local`: el de verdad no se toca. */
    public function test_guarda_las_cabezas_en_un_disco_de_mentira(): void
    {
        $this->test_con_la_cola_borrada_la_verificacion_avisa_de_la_cabeza_perdida();

        $this->assertStringContainsString('framework/testing/disks/local', Storage::disk('local')->path('chain-heads'));
        $this->assertNotSame([], Storage::disk('local')->allFiles());
    }

    /** Sin papelera no hay restauración ni tag de borrado definitivo, y sin secreto no hay nada que ocultar. */
    public function test_con_un_modelo_sin_papelera_ni_secreto_se_salta_lo_que_no_aplica(): void
    {
        $this->modelo = ClienteSinPapelera::class;

        $this->assertInstanceOf(SkippedTest::class, $this->error(fn () => $this->test_borrar_de_verdad_lleva_el_tag_de_borrado_definitivo()));
        $this->assertInstanceOf(SkippedTest::class, $this->error(fn () => $this->test_un_atributo_secreto_se_guarda_oculto()));
        $this->assertSame(0, Audit::query()->count(), 'Una prueba que se salta no escribe nada.');

        $this->test_crear_actualizar_eliminar_y_restaurar_dejan_una_fila_por_cambio();
        $this->assertSame(['created', 'updated', 'deleted'], Audit::query()->orderBy('id')->pluck('event')->all());
        $this->test_un_cambio_cuya_auditoria_falla_no_queda();
    }

    /** La papelera la decide lo que hizo `delete()`, no que el modelo lleve `SoftDeletes`. */
    #[TestWith([false, ['created', 'updated', 'deleted']])]
    #[TestWith([true, ['created', 'updated', 'deleted', 'restored']])]
    public function test_con_un_modelo_que_solo_va_a_la_papelera_si_alguien_lo_usa(bool $enUso, array $eventos): void
    {
        $this->modelo = ClienteQueSeRetira::class;
        ClienteQueSeRetira::$enUso = $enUso;

        $this->test_crear_actualizar_eliminar_y_restaurar_dejan_una_fila_por_cambio();
        $this->assertSame($eventos, Audit::query()->orderBy('id')->pluck('event')->all());
        $this->test_borrar_de_verdad_lleva_el_tag_de_borrado_definitivo();
        $this->test_un_cambio_cuya_auditoria_falla_no_queda();
    }

    /** Vacía las dos cadenas: fuera del entorno de pruebas no debe ni empezar. */
    public function test_solo_corre_en_el_entorno_de_pruebas(): void
    {
        $this->registro();
        $this->app?->detectEnvironment(fn (): string => 'production');

        try {
            $error = $this->error(fn () => $this->openAcceptanceBattery());
        } finally {
            $this->app?->detectEnvironment(fn (): string => 'testing');
        }

        $this->assertInstanceOf(AssertionFailedError::class, $error);
        $this->assertStringContainsString('solo corre con APP_ENV=testing', $error->getMessage());
        $this->assertSame(1, Audit::query()->count(), 'Vació la cadena antes de negarse.');
    }

    /** El entorno `testing` puede apuntar a la base del sistema: la batería solo vacía la que el sistema declaró. */
    public function test_no_empieza_contra_una_base_distinta_de_la_declarada(): void
    {
        $this->registro();
        $this->hecho();
        $this->declarada = 'la_de_pruebas';

        try {
            $error = $this->error(fn () => $this->openAcceptanceBattery());
        } finally {
            $this->declarada = 'traza';
        }

        $this->assertInstanceOf(AssertionFailedError::class, $error);
        $this->assertStringContainsString('esperaba «la_de_pruebas»', $error->getMessage());
        $this->assertStringContainsString('entró a «traza»', $error->getMessage());
        $this->assertSame([1, 1], [Audit::query()->count(), Activity::query()->count()], 'Vació las cadenas antes de negarse.');
    }

    /** Lo que diga la configuración no cuenta: la sesión puede haber entrado a otra base que la que nombra. */
    public function test_le_pregunta_al_servidor_a_que_base_entro(): void
    {
        $this->registro();
        $this->hecho();
        $this->declarada = 'la_de_pruebas';
        $seLlaman = fn (string $base) => array_map(fn (string $conexion) => DB::connection($conexion)->setDatabaseName($base), ['prueba', 'duena']);
        $seLlaman('la_de_pruebas');

        try {
            $error = $this->error(fn () => $this->openAcceptanceBattery());
        } finally {
            $this->declarada = 'traza';
            $seLlaman('traza');
        }

        $this->assertInstanceOf(AssertionFailedError::class, $error);
        $this->assertStringContainsString('entró a «traza»', $error->getMessage());
        $this->assertSame([1, 1], [Audit::query()->count(), Activity::query()->count()], 'Vació las cadenas antes de negarse.');
    }

    /** La que quita la protección y vacía es la conexión dueña: también ella dice a qué base entró. */
    public function test_tambien_le_pregunta_a_la_conexion_duena(): void
    {
        $this->registro();
        $otra = self::enMySql() ? 'information_schema' : 'postgres';
        config(['database.connections.a_otra_base' => ['database' => $otra] + config('database.connections.duena')]);
        DB::connection('a_otra_base')->setDatabaseName('traza');
        $this->duena = 'a_otra_base';

        try {
            $error = $this->error(fn () => $this->openAcceptanceBattery());
        } finally {
            $this->duena = 'duena';
            DB::purge('a_otra_base');
        }

        $this->assertInstanceOf(AssertionFailedError::class, $error);
        $this->assertStringContainsString("la conexión «a_otra_base» entró a «{$otra}»", $error->getMessage());
        $this->assertSame(1, Audit::query()->count(), 'Vació la cadena antes de negarse.');
    }

    /** Las filas de la batería entran por la conexión de la app, que no las puede borrar: en otra base se quedarían. */
    public function test_tambien_le_pregunta_a_la_conexion_de_la_app(): void
    {
        $this->registro();
        $this->hecho();
        $otra = self::enMySql() ? 'information_schema' : 'postgres';
        config(['database.connections.a_otra_base' => ['database' => $otra] + config('database.connections.prueba')]);
        DB::connection('a_otra_base')->setDatabaseName('traza');
        config(['activity.connection' => 'a_otra_base']);

        try {
            $error = $this->error(fn () => $this->openAcceptanceBattery());
        } finally {
            config(['activity.connection' => null]);
            DB::purge('a_otra_base');
        }

        $this->assertInstanceOf(AssertionFailedError::class, $error);
        $this->assertStringContainsString("la conexión «a_otra_base» entró a «{$otra}»", $error->getMessage());
        $this->assertSame([1, 1], [Audit::query()->count(), Activity::query()->count()], 'Vació las cadenas antes de negarse.');
    }

    public function test_no_corre_dentro_de_una_transaccion(): void
    {
        DB::beginTransaction();

        try {
            $error = $this->error(fn () => $this->openAcceptanceBattery());
        } finally {
            DB::rollBack();
        }

        $this->assertInstanceOf(AssertionFailedError::class, $error);
        $this->assertStringContainsString('no corre dentro de una transacción', $error->getMessage());
    }

    /** Lo que la cuenta dueña borra dentro de una transacción ajena se puede revertir: las cadenas no quedarían vacías. */
    public function test_no_corre_con_una_transaccion_en_la_conexion_duena(): void
    {
        $this->registro();
        DB::connection('duena')->beginTransaction();

        try {
            $error = $this->error(fn () => $this->openAcceptanceBattery());
        } finally {
            DB::connection('duena')->rollBack();
        }

        $this->assertInstanceOf(AssertionFailedError::class, $error);
        $this->assertStringContainsString('no corre dentro de una transacción', $error->getMessage());
        $this->assertSame(1, Audit::query()->count(), 'Vació la cadena antes de negarse.');
    }

    /** La cuenta dueña quita la protección y vacía las cadenas: si su conexión entra a otra base, no debe ni empezar. */
    public function test_no_empieza_si_la_conexion_duena_entra_a_otra_base(): void
    {
        config(['database.connections.a_otra_base' => ['database' => 'otra'] + config('database.connections.duena')]);
        $this->duena = 'a_otra_base';
        $error = $this->error(fn () => $this->openAcceptanceBattery());
        $this->duena = 'duena';

        $this->assertInstanceOf(AssertionFailedError::class, $error);
        $this->assertStringContainsString('no entra a la base donde vive audits', $error->getMessage());
    }

    /** Un anfitrión puede llevar la actividad a otra conexión: la batería lo dice en vez de vaciar la tabla que no es. */
    public function test_no_empieza_si_una_cadena_vive_en_otra_base(): void
    {
        config(['database.connections.a_otra_base' => ['database' => 'otra'] + config('database.connections.prueba')]);
        config(['activity.connection' => 'a_otra_base']);

        try {
            $error = $this->error(fn () => $this->openAcceptanceBattery());
        } finally {
            config(['activity.connection' => null]);
        }

        $this->assertInstanceOf(AssertionFailedError::class, $error);
        $this->assertStringContainsString('no entra a la base donde vive activity_log', $error->getMessage());
    }

    /** Un sistema puede anotar hechos propios al dar de alta un usuario o al guardar su modelo. */
    public function test_los_hechos_propios_del_sistema_no_la_confunden(): void
    {
        $this->conHechosPropios = true;
        Cliente::created(fn () => app(ActivityRecorder::class)->record(AccessActivity::PasswordReset, null));

        $this->test_un_job_despachado_desde_una_peticion_lleva_su_traza();
        $this->closeAcceptanceBattery();
        $this->test_entrar_salir_y_fallar_el_acceso_dejan_hechos_encadenados();

        $this->assertSame(4, Activity::query()->count(), 'El hecho propio del sistema no se anotó: la prueba no probó nada.');
    }

    /** Un anfitrión que da canal a sus rutas: la batería espera el de su mapa, en la auditoría y en cada hecho. */
    public function test_con_un_mapa_de_canales_espera_el_canal_del_mapa(): void
    {
        config(['activity.channels' => ['_bateria/*' => 'panel']]);

        $this->test_crear_actualizar_eliminar_y_restaurar_dejan_una_fila_por_cambio();
        $this->test_entrar_salir_y_fallar_el_acceso_dejan_hechos_encadenados();

        $this->assertContains('canal:panel', explode(',', (string) Audit::query()->value('tags')));
        $this->assertSame(['panel'], Activity::query()->get()->pluck('context.canal')->unique()->values()->all());
    }

    /** La regla vigente: en MySQL la batería pide la cuenta dueña y la de la app, también en local. */
    #[Group('solo-mysql')]
    public function test_en_mysql_pide_dos_cuentas(): void
    {
        $this->duena = null;
        $error = $this->error(fn () => $this->openAcceptanceBattery());
        $this->duena = 'duena';

        $this->assertInstanceOf(AssertionFailedError::class, $error);
        $this->assertStringContainsString('pide dos cuentas', $error->getMessage());
    }
}
