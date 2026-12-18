<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Closure;
use DateTimeInterface;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\AuditTagsResolver;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * `activity:doctor` contra un motor de verdad.
 *
 * Cada prueba parte de una instalación correcta, en `production`, y descompone
 * una sola cosa. Aquí la app y quien migra son dos cuentas también en
 * Postgres: el doctor revisa justo eso.
 */
class DoctorTest extends DatabaseTestCase
{
    private const string APP = 'traza_app';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // La cuenta que migra, en una conexión aparte: es lo que recibe `--owner`.
        $app['config']->set('database.connections.dueno', [
            'username' => self::enMySql() ? 'traza_migra' : 'postgres',
        ] + $app['config']->get('database.connections.prueba'));
        // La misma base y la misma cuenta, pero en otro servidor: uno donde nadie escucha.
        $app['config']->set('database.connections.otro_servidor', ['port' => '3999'] + $app['config']->get('database.connections.dueno'));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->detectEnvironment(fn (): string => 'production');

        config([
            'activity.enabled' => true,
            'activity.chain.heads_to' => 'ancla@ejemplo.test',
            'audit.implementation' => Audit::class,
            'audit.resolvers.tags' => AuditTagsResolver::class,
            'audit.console' => true,
            'queue.default' => 'database',
        ]);

        if (! self::enMySql()) {
            $clave = (string) env('PRUEBA_DB_CLAVE');
            DB::connection('dueno')->unprepared(<<<SQL
                DO \$\$ BEGIN
                    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'traza_app') THEN
                        CREATE ROLE traza_app LOGIN PASSWORD '{$clave}';
                    END IF;
                END \$\$;
                GRANT USAGE ON SCHEMA public TO traza_app;
                GRANT SELECT, INSERT ON audits, activity_log TO traza_app;
                GRANT USAGE ON ALL SEQUENCES IN SCHEMA public TO traza_app;
                SQL);
        }

        $this->comoLaApp();
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            DB::purge('dueno');
        }

        parent::tearDown();
    }

    public function test_una_instalacion_correcta_sale_en_verde(): void
    {
        $this->doctor()
            ->expectsOutputToContain('Sin fallas.')
            ->doesntExpectOutputToContain('FALLA')
            ->doesntExpectOutputToContain('AVISO')
            ->assertExitCode(0);
    }

    public function test_el_registro_apagado_es_un_aviso_que_dice_como_encenderlo_y_que_reiniciar(): void
    {
        // Apagado es como nace: la instalación está bien, pero no anota ningún acceso.
        config(['activity.enabled' => false]);

        $this->doctor()
            ->expectsOutputToContain('AVISO')
            ->expectsOutputToContain('El registro de actividad está apagado')
            ->expectsOutputToContain('ACTIVITY_LOG_ENABLED=true')
            ->expectsOutputToContain('php artisan config:cache')
            ->expectsOutputToContain('php artisan queue:restart')
            ->expectsOutputToContain('Sin fallas.')
            ->doesntExpectOutputToContain('FALLA')
            ->assertExitCode(0);
    }

    public function test_falla_si_falta_una_tabla(): void
    {
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared('DROP TABLE activity_log'));

        $this->doctor()->expectsOutputToContain('Falta la tabla «activity_log»')->assertExitCode(1);
    }

    public function test_falla_si_a_una_tabla_le_falta_una_columna(): void
    {
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared('ALTER TABLE activity_log DROP COLUMN trace_id'));

        $this->doctor()->expectsOutputToContain('A «activity_log» le falta la columna trace_id')->assertExitCode(1);
    }

    public function test_falla_si_una_columna_que_entra_al_hash_cambio_de_tipo(): void
    {
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared(self::enMySql()
            ? 'ALTER TABLE audits MODIFY created_at timestamp NULL'
            : 'ALTER TABLE audits ALTER COLUMN created_at TYPE timestamptz'));

        $this->doctor()
            ->expectsOutputToContain('La columna created_at de «audits» es de tipo '.(self::enMySql() ? 'timestamp' : 'timestamptz'))
            ->assertExitCode(1);
    }

    public function test_falla_si_a_una_tabla_le_falta_un_disparador(): void
    {
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared('DROP TRIGGER audits_no_delete'.(self::enMySql() ? '' : ' ON audits')));

        $this->doctor()->expectsOutputToContain('A «audits» le falta el disparador audits_no_delete')->assertExitCode(1);
    }

    #[Group('solo-pgsql')]
    public function test_en_postgres_un_disparador_apagado_es_una_falla(): void
    {
        $this->soloEn('pgsql');
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared('ALTER TABLE audits DISABLE TRIGGER audits_no_update'));

        $this->doctor()->expectsOutputToContain('El disparador audits_no_update de «audits» está apagado')->assertExitCode(1);
    }

    public function test_una_cadena_con_filas_que_nunca_se_verifico_es_una_falla_que_pide_verificarla_a_mano(): void
    {
        // Es el hueco entre la primera fila y la primera verificación: sigue siendo falla (DTR-42).
        $this->registro();

        $this->doctor()
            ->expectsOutputToContain('La cadena «audits» nunca se ha verificado')
            ->expectsOutputToContain('La primera verificación con filas se corre a mano, sin esperar al schedule')
            ->expectsOutputToContain('La cadena «activity_log» está vacía')
            ->assertExitCode(1);
    }

    public function test_una_verificacion_vieja_es_una_falla(): void
    {
        $this->verificada('audits', now()->subHours(49));
        $this->verificada('activity_log', now()->subHours(47));

        $this->doctor()
            ->expectsOutputToContain('La cadena «audits» se verificó por última vez hace más de 48 horas')
            ->doesntExpectOutputToContain('La cadena «activity_log» se verificó por última vez')
            ->assertExitCode(1);
    }

    #[Group('solo-pgsql')]
    public function test_en_postgres_falla_si_la_app_es_duena_de_una_tabla(): void
    {
        $this->soloEn('pgsql');
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared('ALTER TABLE audits OWNER TO traza_app'));

        $this->doctor()
            ->expectsOutputToContain('La cuenta de la app (traza_app) es dueña de «audits»')
            ->doesntExpectOutputToContain('(traza_app) es dueña de «activity_log»')
            ->assertExitCode(1);
    }

    #[Group('solo-pgsql')]
    public function test_en_postgres_un_superusuario_cuenta_como_dueno(): void
    {
        $this->soloEn('pgsql');

        $this->doctor(cuenta: 'postgres')->expectsOutputToContain('La cuenta de la app (postgres) es dueña de «activity_log»')->assertExitCode(1);
    }

    #[DataProvider('nivelesDePermiso')]
    #[Group('solo-mysql')]
    public function test_en_mysql_falla_si_la_app_puede_alterar_una_tabla_en_cualquier_nivel(string $permiso, string $sobre, string $mensaje): void
    {
        $this->soloEn('mysql');

        $this->conPermiso($permiso, $sobre, fn () => $this->doctor()
            ->expectsOutputToContain('La cuenta de la app (traza_app@%) puede alterar')
            ->expectsOutputToContain($mensaje)
            ->assertExitCode(1)
            ->run());
    }

    /** @return array<string, array{string, string, string}> */
    public static function nivelesDePermiso(): array
    {
        return [
            'global' => ['UPDATE', '*.*', 'UPDATE (global)'],
            'de base' => ['ALL PRIVILEGES', 'traza.*', 'DROP (base)'],
            'de tabla' => ['DELETE', 'traza.audits', 'DELETE (tabla)'],
            'alter' => ['ALTER', 'traza.activity_log', 'ALTER (tabla)'],
            'trigger' => ['TRIGGER', 'traza.audits', 'TRIGGER (tabla)'],
        ];
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_los_permisos_de_la_base_se_suman_a_los_de_la_tabla(): void
    {
        $this->soloEn('mysql');

        $fila = $this->registro();
        $editar = "UPDATE audits SET event = 'otro' WHERE id = {$fila->getKey()}";

        // Con sus permisos tabla por tabla, a la app la rechaza el permiso.
        $this->assertStringContainsString('command denied', (string) $this->rechazo(DB::connection('prueba'), $editar));

        $this->conPermiso('ALL PRIVILEGES', 'traza.*', function () use ($editar): void {
            $this->comoLaApp();

            // Con `ALL` sobre la base llega hasta el disparador, aunque por tabla solo tenga SELECT e INSERT.
            $this->assertStringContainsString('La auditoría no se modifica', (string) $this->rechazo(DB::connection('prueba'), $editar));
        });
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_sin_la_cuenta_que_migra_no_se_ven_los_disparadores(): void
    {
        $this->soloEn('mysql');

        // Medido: la app no ve ninguno, y quien migra ve los de las dos cadenas y el de la tabla de candados.
        $ve = fn (string $conexion): int => count(DB::connection($conexion)->select('select trigger_name from information_schema.triggers where trigger_schema = database()'));
        $this->assertSame(0, $ve('prueba'));
        $this->assertSame(5, $ve('dueno'));

        $this->doctor(dueno: null)
            ->expectsOutputToContain('no puede ver los disparadores')
            ->expectsOutputToContain('--owner')
            ->assertExitCode(1);
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_una_conexion_a_otra_base_no_sirve_de_owner(): void
    {
        $this->soloEn('mysql');

        $this->doctor(dueno: 'raiz')->expectsOutputToContain('no puede ver los disparadores')->assertExitCode(1);
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_un_owner_que_tampoco_ve_los_disparadores_no_los_da_por_perdidos(): void
    {
        $this->soloEn('mysql');

        // La conexión de la app, pasada como si fuera la de quien migra.
        $this->doctor(dueno: 'prueba')
            ->expectsOutputToContain('no puede ver los disparadores')
            ->doesntExpectOutputToContain('le falta el disparador')
            ->doesntExpectOutputToContain('Falta la tabla activity_rejections')
            ->assertExitCode(1);
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_un_owner_de_otro_servidor_no_sirve_ni_se_consulta(): void
    {
        $this->soloEn('mysql');

        $this->doctor(dueno: 'otro_servidor')
            ->expectsOutputToContain('no puede ver los disparadores')
            ->doesntExpectOutputToContain('No se pudo revisar')
            ->assertExitCode(1);
    }

    #[Group('solo-pgsql')]
    public function test_en_postgres_cuenta_como_duena_la_app_que_puede_tomar_el_rol_dueno(): void
    {
        $this->soloEn('pgsql');

        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared(<<<'SQL'
            DO $$ BEGIN
                IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'traza_dueno') THEN CREATE ROLE traza_dueno; END IF;
            END $$;
            GRANT ALL ON SCHEMA public TO traza_dueno;
            ALTER TABLE audits OWNER TO traza_dueno;
            GRANT traza_dueno TO traza_app WITH INHERIT FALSE, SET TRUE;
            SQL));

        try {
            // Medido: sin heredar el rol, la app lo toma y apaga un disparador.
            $this->assertNull($this->rechazo(DB::connection('prueba'), 'SET ROLE traza_dueno; ALTER TABLE audits DISABLE TRIGGER audits_no_delete; RESET ROLE'));

            $this->doctor()->expectsOutputToContain('La cuenta de la app (traza_app) es dueña de «audits»')->assertExitCode(1)->run();
        } finally {
            $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared('REVOKE traza_dueno FROM traza_app'));
        }
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_con_una_sola_cuenta_el_doctor_ve_los_disparadores_sin_owner(): void
    {
        $this->soloEn('mysql');

        $this->doctor(dueno: null, cuenta: 'traza_migra')
            ->expectsOutputToContain('La cuenta de la app (traza_migra@%) puede alterar')
            ->expectsOutputToContain('«audits» tiene su disparador audits_no_delete')
            ->doesntExpectOutputToContain('no puede ver los disparadores')
            ->assertExitCode(1);
    }

    public function test_falla_si_la_conexion_de_owner_no_existe(): void
    {
        $this->comoLaApp();

        $this->artisan('activity:doctor', ['--owner' => 'ninguna'])
            ->expectsOutputToContain('La conexión «ninguna» de --owner no está en config/database.php')
            ->assertExitCode(1);
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_falla_si_la_app_tiene_un_rol(): void
    {
        $this->soloEn('mysql');

        $app = "'".self::APP."'@'%'";
        $this->raiz()->unprepared("CREATE ROLE IF NOT EXISTS traza_rol; GRANT ALL PRIVILEGES ON traza.* TO traza_rol; GRANT traza_rol TO {$app}; SET DEFAULT ROLE traza_rol TO {$app}");

        try {
            $fila = $this->registro();
            $this->comoLaApp();

            // Medido: lo que da el rol no aparece entre los permisos de la cuenta, y aun así llega al disparador.
            $this->assertSame([], DB::connection('prueba')->select("select 1 from information_schema.schema_privileges where grantee = \"{$app}\""));
            $this->assertStringContainsString('La auditoría no se modifica', (string) $this->rechazo(DB::connection('prueba'), "UPDATE audits SET event = 'otro' WHERE id = {$fila->getKey()}"));

            $this->doctor()->expectsOutputToContain('La cuenta de la app (traza_app@%) tiene roles (traza_rol)')->assertExitCode(1)->run();
        } finally {
            $this->raiz()->unprepared('DROP ROLE IF EXISTS traza_rol');
        }
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_informa_como_limite_lo_que_el_permiso_rechaza_sin_anotar(): void
    {
        $this->soloEn('mysql');

        $this->doctor()
            ->expectsOutputToContain('LÍMITE')
            ->expectsOutputToContain('Lo que MySQL rechaza por permiso no queda anotado')
            ->assertExitCode(0);
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_el_binlog_sin_confianza_es_un_aviso_tambien_en_production(): void
    {
        $this->soloEn('mysql');

        $this->conAjuste('log_bin_trust_function_creators', '0', '1', fn () => $this->doctor()
            ->expectsOutputToContain('AVISO')
            ->expectsOutputToContain('log_bin_trust_function_creators en 0')
            ->assertExitCode(0)
            ->run());
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_gtid_encendido_es_una_falla(): void
    {
        $this->soloEn('mysql');

        // Con GTID la tabla de rechazos no se crea: que falte no es otra falla.
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared('DROP TABLE activity_rejections'));

        $this->conAjuste('enforce_gtid_consistency', 'ON', 'OFF', fn () => $this->doctor()
            ->expectsOutputToContain('enforce_gtid_consistency está encendido')
            ->doesntExpectOutputToContain('Falta la tabla activity_rejections')
            ->assertExitCode(1)
            ->run());
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_falla_si_falta_la_tabla_de_rechazos(): void
    {
        $this->soloEn('mysql');
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared('DROP TABLE activity_rejections'));

        $this->doctor()->expectsOutputToContain('Falta la tabla activity_rejections')->assertExitCode(1);
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_falla_si_falta_la_fila_de_candado_de_una_cadena(): void
    {
        $this->soloEn('mysql');
        $this->comoDueno(fn (Connection $dueno) => $dueno->delete("delete from activity_chain_locks where chain = 'audits'"));

        $this->doctor()
            ->expectsOutputToContain('Falta la fila de candado de la cadena «audits»')
            ->doesntExpectOutputToContain('Falta la fila de candado de la cadena «activity_log»')
            ->assertExitCode(1);
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_falla_si_la_tabla_de_candados_perdio_su_disparador(): void
    {
        $this->soloEn('mysql');
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared('DROP TRIGGER activity_chain_locks_no_update'));

        $this->doctor()->expectsOutputToContain('le falta el disparador activity_chain_locks_no_update')->assertExitCode(1);
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_falla_si_la_app_no_puede_leer_la_tabla_de_candados(): void
    {
        $this->soloEn('mysql');
        $this->raiz()->unprepared("REVOKE SELECT, UPDATE ON traza.activity_chain_locks FROM '".self::APP."'@'%'");

        $this->doctor()->expectsOutputToContain('La cuenta de la app no puede leer activity_chain_locks')->assertExitCode(1);
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_falla_si_la_app_no_puede_tomar_la_fila_de_candado(): void
    {
        $this->soloEn('mysql');
        $this->raiz()->unprepared("REVOKE UPDATE ON traza.activity_chain_locks FROM '".self::APP."'@'%'");

        // Medido: con solo SELECT, el alta se detiene al tomar la fila con `FOR UPDATE`.
        $this->comoLaApp();
        $this->assertStringContainsString('command denied', (string) $this->error(fn () => $this->registro())?->getMessage());

        $this->doctor()->expectsOutputToContain('La cuenta de la app no tiene UPDATE sobre activity_chain_locks')->assertExitCode(1);
    }

    /** Cambia un ajuste del servidor mientras corre el bloque. */
    private function conAjuste(string $ajuste, string $valor, string $original, Closure $hace): void
    {
        $this->raiz()->unprepared("SET GLOBAL {$ajuste} = {$valor}");

        try {
            $hace();
        } finally {
            $this->raiz()->unprepared("SET GLOBAL {$ajuste} = {$original}");
        }
    }

    private function soloEn(string $motor): void
    {
        if (self::motor() !== $motor) {
            $this->markTestSkipped("Solo aplica a {$motor}.");
        }
    }

    /** Le da un permiso a la app mientras corre el bloque: en MySQL los permisos sobreviven a la base. */
    private function conPermiso(string $permiso, string $sobre, Closure $hace): void
    {
        $app = "'".self::APP."'@'%'";
        $this->raiz()->unprepared("GRANT {$permiso} ON {$sobre} TO {$app}");

        try {
            $hace();
        } finally {
            $this->raiz()->unprepared("REVOKE {$permiso} ON {$sobre} FROM {$app}");
        }
    }

    /** El doctor, con la cuenta de la app. En MySQL recibe además la conexión de quien migra. */
    private function doctor(?string $dueno = 'dueno', string $cuenta = self::APP): PendingCommand
    {
        $this->comoLaApp($cuenta);

        return $this->artisan('activity:doctor', self::enMySql() && $dueno !== null ? ['--owner' => $dueno] : []);
    }

    private function comoLaApp(string $cuenta = self::APP): void
    {
        config(['database.connections.prueba.username' => $cuenta]);
        DB::purge('prueba');
    }

    /** En Postgres la base de estas pruebas vuelve a la cuenta que migra: aquí la app es otra. */
    protected function comoDueno(Closure $hace): mixed
    {
        try {
            return parent::comoDueno($hace);
        } finally {
            $this->comoLaApp();
        }
    }

    /** Deja la cabeza de una cadena como la guarda su comando de verificación. */
    private function verificada(string $tabla, DateTimeInterface $cuando): void
    {
        Storage::disk('local')->append("chain-heads/{$tabla}.jsonl", (string) json_encode([
            'at' => $cuando->format(DATE_ATOM), 'id' => 1, 'hash' => str_repeat('a', 64), 'filas' => 1,
        ]));
    }
}
