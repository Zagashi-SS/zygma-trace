<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Closure;
use DateTimeInterface;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\AuditTagsResolver;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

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

    /** `php artisan about` dice, con la cuenta de la app, el servidor y si el paquete lo acepta. */
    public function test_about_dice_el_servidor_y_que_lo_acepta(): void
    {
        $version = (string) DB::scalar(self::enMySql() ? 'select version()' : 'show server_version');
        $nombre = match (true) {
            ! self::enMySql() => 'Postgres',
            self::enMariaDb() => 'MariaDB',
            default => 'MySQL',
        };

        $this->assertSame("{$nombre} {$version} · aceptado", $this->motorEnAbout());

        // Sin servidor, `about` no se cae: lo dice.
        config(['activity.connection' => 'otro_servidor']);
        $this->assertSame('sin conexión', $this->motorEnAbout());
    }

    /** La línea del motor en la sección del paquete de `php artisan about`. */
    private function motorEnAbout(): ?string
    {
        Artisan::call('about', ['--only' => 'ZygmaTrace', '--json' => true]);

        return json_decode(Artisan::output(), true)['zygma_trace']['motor'] ?? null;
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

    /** A la tabla de otro paquete no le falta nada: agregarle columnas, como pide la revisión de arriba, la rompería. */
    public function test_una_activity_log_de_otro_paquete_es_una_sola_falla_que_no_pide_cambiarla(): void
    {
        $this->comoDueno(function (Connection $dueno): void {
            $dueno->unprepared('DROP TABLE activity_log');
            $this->activityLogDeSpatie($dueno);
            // En MySQL el permiso que la app ya tenía sobre ese nombre sobrevive a la tabla.
            self::enMySql() || $dueno->unprepared('GRANT SELECT ON activity_log TO traza_app');
        });

        $this->doctor()
            ->expectsOutputToContain('«activity_log» ya existe y es de otro paquete')
            ->doesntExpectOutputToContain('A «activity_log» le falta la columna')
            ->doesntExpectOutputToContain('nunca se ha verificado')
            ->assertExitCode(1);
    }

    /** Así queda la base cuando la migración se detuvo: la cadena de esa tabla no se llegó a dar de alta, y no hay que darla. */
    public function test_con_la_migracion_detenida_no_pide_dar_de_alta_la_cadena_de_la_tabla_ajena(): void
    {
        $this->comoDueno(function (): void {
            $this->vaciarLaBase();
            $dueno = DB::connection('prueba');
            $this->activityLogDeSpatie($dueno);
            $error = $this->error(fn () => $this->artisan('migrate', ['--force' => true])->run());
            $this->assertStringContainsString('es de otro paquete', (string) $error?->getMessage());
            self::enMySql() || $dueno->unprepared('GRANT USAGE ON SCHEMA public TO traza_app; GRANT SELECT ON ALL TABLES IN SCHEMA public TO traza_app');
        });
        $this->darPermisosALaApp();

        $this->doctor()
            ->expectsOutputToContain('«activity_log» ya existe y es de otro paquete')
            ->doesntExpectOutputToContain('Falta la fila de candado de la cadena «activity_log»')
            ->assertExitCode(1);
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

    /** Los dos uuid de un hecho entran a su hash. */
    #[DataProvider('uuidsDeUnHecho')]
    public function test_falla_si_un_uuid_de_activity_log_cambio_de_tipo(string $columna, string $nula): void
    {
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared(self::enMySql()
            ? "ALTER TABLE activity_log MODIFY {$columna} varchar(36) {$nula}"
            : "ALTER TABLE activity_log ALTER COLUMN {$columna} TYPE varchar(36)"));

        $this->doctor()
            ->expectsOutputToContain("La columna {$columna} de «activity_log» es de tipo varchar y el paquete la espera ".(self::enMySql() ? 'char' : 'uuid'))
            ->assertExitCode(1);
    }

    /** @return array<string, array{string, string}> */
    public static function uuidsDeUnHecho(): array
    {
        return ['id' => ['id', 'NOT NULL'], 'trace_id' => ['trace_id', 'NULL']];
    }

    /** Sin InnoDB no hay transacción ni candado de fila: el candado de la cadena no detiene a nadie y la auditoría no se revierte con su cambio. */
    #[DataProvider('tablasTransaccionales')]
    #[Group('solo-mysql')]
    public function test_en_mysql_falla_si_una_tabla_de_la_cadena_no_es_innodb(string $tabla, string $antes): void
    {
        $this->soloEn('mysql');
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared("ALTER TABLE {$tabla} {$antes} ENGINE = MyISAM"));

        $this->doctor()->expectsOutputToContain("«{$tabla}» es MyISAM y no InnoDB")->assertExitCode(1);
    }

    /** @return array<string, array{string, string}> la tabla, y lo que hay que quitarle antes: MyISAM no admite sus índices de más de 1000 bytes */
    public static function tablasTransaccionales(): array
    {
        return [
            'audits' => ['audits', 'DROP INDEX audits_auditable_type_auditable_id_index, DROP INDEX audits_user_id_user_type_index,'],
            'activity_log' => ['activity_log', ''],
            'activity_chain_locks' => ['activity_chain_locks', ''],
        ];
    }

    public function test_falla_si_a_una_tabla_le_falta_un_disparador(): void
    {
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared('DROP TRIGGER audits_no_delete'.(self::enMySql() ? '' : ' ON audits')));

        $this->doctor()->expectsOutputToContain('A «audits» le falta el disparador audits_no_delete')->assertExitCode(1);
    }

    /** No basta el nombre: un disparador con el nombre del paquete puede correr en otro momento o no rechazar nada. */
    #[DataProvider('disparadoresDeMySqlQueNoProtegen')]
    #[Group('solo-mysql')]
    public function test_en_mysql_falla_un_disparador_con_el_nombre_del_paquete_que_no_protege(string $nombre, string $tabla, string $crear, string $dice): void
    {
        $this->soloEn('mysql');
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared("DROP TRIGGER {$nombre}; CREATE TRIGGER {$nombre} {$crear}"));

        $this->doctor()
            ->expectsOutputToContain("El disparador {$nombre} de «{$tabla}» {$dice}")
            ->doesntExpectOutputToContain("«{$tabla}» tiene su disparador {$nombre}.")
            ->assertExitCode(1);
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function disparadoresDeMySqlQueNoProtegen(): array
    {
        return [
            'en otro momento' => ['audits_no_update', 'audits', 'AFTER INSERT ON audits FOR EACH ROW SET @nada = 1', 'no es el del paquete: corre AFTER INSERT'],
            'sin rechazar' => ['audits_no_delete', 'audits', 'BEFORE DELETE ON audits FOR EACH ROW SET @nada = 1', 'no rechaza: su cuerpo no lleva SIGNAL'],
            'sin anotar el intento' => ['activity_log_no_update', 'activity_log', "BEFORE UPDATE ON activity_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No.'", 'rechaza sin anotar el intento en activity_rejections'],
            'el de la tabla de candados sin rechazar' => ['activity_chain_locks_no_update', 'activity_chain_locks', 'BEFORE UPDATE ON activity_chain_locks FOR EACH ROW SET NEW.chain = OLD.chain', 'no rechaza: su cuerpo no lleva SIGNAL'],
        ];
    }

    #[DataProvider('disparadoresDePostgresQueNoProtegen')]
    #[Group('solo-pgsql')]
    public function test_en_postgres_falla_un_disparador_con_el_nombre_del_paquete_que_no_protege(string $nombre, string $crear, string $dice): void
    {
        $this->soloEn('pgsql');
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION traza_no_hace_nada() RETURNS TRIGGER AS \$\$ BEGIN RETURN NEW; END; \$\$ LANGUAGE plpgsql;
            DROP TRIGGER {$nombre} ON audits;
            CREATE TRIGGER {$nombre} {$crear};
            SQL));

        $this->doctor()
            ->expectsOutputToContain("El disparador {$nombre} de «audits» {$dice}")
            ->doesntExpectOutputToContain("«audits» tiene su disparador {$nombre}.")
            ->assertExitCode(1);
    }

    /** @return array<string, array{string, string, string}> */
    public static function disparadoresDePostgresQueNoProtegen(): array
    {
        return [
            'en otro momento' => ['audits_no_update', 'AFTER INSERT ON audits FOR EACH ROW EXECUTE FUNCTION audits_son_inalterables()', 'no es el del paquete: tiene que correr BEFORE UPDATE'],
            'por sentencia y no por fila' => ['audits_no_delete', 'BEFORE DELETE ON audits FOR EACH STATEMENT EXECUTE FUNCTION audits_son_inalterables()', 'no es el del paquete: tiene que correr BEFORE DELETE'],
            'sin rechazar' => ['audits_no_truncate', 'BEFORE TRUNCATE ON audits FOR EACH STATEMENT EXECUTE FUNCTION traza_no_hace_nada()', 'no rechaza: su función, traza_no_hace_nada, no lleva RAISE EXCEPTION'],
            'solo con algunas columnas' => ['audits_no_update', 'BEFORE UPDATE OF event ON audits FOR EACH ROW EXECUTE FUNCTION audits_son_inalterables()', 'no es el del paquete: corre solo si cambian algunas columnas'],
            'con una condición' => ['audits_no_delete', "BEFORE DELETE ON audits FOR EACH ROW WHEN (OLD.event = 'nunca') EXECUTE FUNCTION audits_son_inalterables()", 'no es el del paquete: lleva una condición WHEN'],
        ];
    }

    /** MySQL y MariaDB no disparan los disparadores en lo que borra o cambia una llave foránea (medido). */
    #[Group('solo-mysql')]
    public function test_en_mysql_falla_una_llave_foranea_en_cascada_desde_una_cadena(): void
    {
        $this->soloEn('mysql');
        $this->conUnaLlaveForaneaEnCascada(function (): void {
            DB::connection('prueba')->delete("delete from padres where id = '7'");
            $this->assertSame(0, DB::connection('prueba')->table('audits')->count(), 'La cascada pasó por el disparador.');

            $this->doctor()
                ->expectsOutputToContain('«audits» tiene la llave foránea audits_padre_foreign hacia «padres» con ON DELETE CASCADE')
                ->assertExitCode(1)
                ->run();
        });
    }

    /** En Postgres la cascada sí pasa por el disparador (medido): ahí no hay nada que revisar. */
    #[Group('solo-pgsql')]
    public function test_en_postgres_una_llave_foranea_en_cascada_choca_con_el_disparador(): void
    {
        $this->soloEn('pgsql');
        $this->conUnaLlaveForaneaEnCascada(function (): void {
            $this->assertStringContainsString(Audit::PROTECTION_MESSAGE, (string) $this->rechazo(DB::connection('prueba'), "DELETE FROM padres WHERE id = '7'"));
            $this->assertSame(1, DB::connection('prueba')->table('audits')->count());

            $this->doctor()->doesntExpectOutputToContain('llave foránea')->run();
        });
    }

    /** Una tabla `padres` de la que cuelga `audits` con `ON DELETE CASCADE`, y un registro colgado de ella. */
    private function conUnaLlaveForaneaEnCascada(Closure $hace): void
    {
        $this->comoDueno(function (Connection $dueno): void {
            $dueno->getSchemaBuilder()->create('padres', fn (Blueprint $tabla) => $tabla->string('id', 36)->primary());
            $dueno->table('padres')->insert(['id' => '7']);
            $dueno->getSchemaBuilder()->table('audits', fn (Blueprint $tabla) => $tabla->foreign('user_id', 'audits_padre_foreign')->references('id')->on('padres')->cascadeOnDelete());
        });
        if (self::enMySql()) {
            $this->raiz()->unprepared("GRANT SELECT, DELETE ON traza.padres TO '".self::APP."'@'%'");
        } else {
            $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared('GRANT SELECT, DELETE ON padres TO traza_app'));
        }

        try {
            $this->registro();
            $this->comoLaApp();
            $hace();
        } finally {
            if (self::enMySql()) {
                $this->raiz()->unprepared("REVOKE SELECT, DELETE ON traza.padres FROM '".self::APP."'@'%'");
            }
        }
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

        // Medido: en MySQL la app no ve ninguno, y quien migra ve los de las dos cadenas y el de la tabla de candados.
        // En MariaDB depende de la versión: la 10.11.14 no le muestra ninguno a la app, y la 10.11.20, la 11.4 y la 11.8 los cinco, sin TRIGGER.
        // La tabla de rechazos no la ve en ninguna: el doctor decide por el permiso.
        $ve = fn (string $conexion): int => count(DB::connection($conexion)->select('select trigger_name from information_schema.triggers where trigger_schema = database()'));
        $this->assertContains($ve('prueba'), self::enMariaDb() ? [0, 5] : [0]);
        $this->assertSame(5, $ve('dueno'));
        $this->assertFalse(DB::connection('prueba')->getSchemaBuilder()->hasTable('activity_rejections'));

        $this->doctor(dueno: null)
            ->expectsOutputToContain(self::sinVer())
            ->expectsOutputToContain('--owner')
            ->assertExitCode(1);
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_una_conexion_a_otra_base_no_sirve_de_owner(): void
    {
        $this->soloEn('mysql');

        $this->doctor(dueno: 'raiz')->expectsOutputToContain(self::sinVer())->assertExitCode(1);
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_un_owner_que_tampoco_ve_los_disparadores_no_los_da_por_perdidos(): void
    {
        $this->soloEn('mysql');

        // La conexión de la app, pasada como si fuera la de quien migra.
        $this->doctor(dueno: 'prueba')
            ->expectsOutputToContain(self::sinVer())
            ->doesntExpectOutputToContain('le falta el disparador')
            ->doesntExpectOutputToContain('Falta la tabla activity_rejections')
            ->assertExitCode(1);
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_un_owner_de_otro_servidor_no_sirve_ni_se_consulta(): void
    {
        $this->soloEn('mysql');

        $this->doctor(dueno: 'otro_servidor')
            ->expectsOutputToContain(self::sinVer())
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
            ->doesntExpectOutputToContain(self::sinVer())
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
        // MariaDB nombra a la cuenta con FOR y no con TO.
        $this->raiz()->unprepared("CREATE ROLE IF NOT EXISTS traza_rol; GRANT ALL PRIVILEGES ON traza.* TO traza_rol; GRANT traza_rol TO {$app}; SET DEFAULT ROLE traza_rol ".(self::enMariaDb() ? 'FOR' : 'TO')." {$app}");

        try {
            $fila = $this->registro();
            $this->comoLaApp();

            // Medido: lo que da el rol no aparece entre los permisos de la cuenta, y aun así llega al disparador.
            $this->assertSame([], DB::connection('prueba')->select("select 1 from information_schema.schema_privileges where grantee = \"{$app}\""));
            $this->assertStringContainsString('La auditoría no se modifica', (string) $this->rechazo(DB::connection('prueba'), "UPDATE audits SET event = 'otro' WHERE id = {$fila->getKey()}"));

            $this->doctor()->expectsOutputToContain('La cuenta de la app (traza_app@%) tiene roles (traza_rol)')->assertExitCode(1)->run();
        } finally {
            // MariaDB no le quita a la cuenta el rol por defecto que se borra.
            if (self::enMariaDb()) {
                $this->raiz()->unprepared("SET DEFAULT ROLE NONE FOR {$app}");
            }
            $this->raiz()->unprepared('DROP ROLE IF EXISTS traza_rol');
        }
    }

    #[Group('solo-mariadb')]
    public function test_en_mariadb_falla_si_la_app_recibe_permisos_de_public(): void
    {
        $this->soloEn('mariadb');
        $this->raiz()->unprepared('GRANT UPDATE ON traza.* TO PUBLIC');

        try {
            $fila = $this->registro();
            $this->comoLaApp();

            // Medido: lo que se da a PUBLIC no aparece en information_schema, y aun así llega al disparador.
            $this->assertSame([], DB::connection('prueba')->select("select 1 from information_schema.schema_privileges where privilege_type = 'UPDATE'"));
            $this->assertStringContainsString('La auditoría no se modifica', (string) $this->rechazo(DB::connection('prueba'), "UPDATE audits SET event = 'otro' WHERE id = {$fila->getKey()}"));

            $this->doctor()
                ->expectsOutputToContain('La cuenta de la app (traza_app@%) recibe permisos de PUBLIC (UPDATE ON `traza`.*)')
                ->assertExitCode(1)
                ->run();
        } finally {
            $this->raiz()->unprepared('REVOKE UPDATE ON traza.* FROM PUBLIC');
        }
    }

    /** Cuenta lo que PUBLIC recibe sobre todo el servidor, sobre esta base o sobre una de sus tablas; no lo de otra base. */
    #[DataProvider('permisosDePublic')]
    #[Group('solo-mariadb')]
    public function test_en_mariadb_lo_que_se_da_a_public_cuenta_si_alcanza_a_esta_base(string $permiso, string $sobre, ?string $dice): void
    {
        $this->soloEn('mariadb');
        // Un permiso de tabla pide que la tabla exista.
        $this->raiz()->unprepared('CREATE DATABASE IF NOT EXISTS otra_base; CREATE TABLE IF NOT EXISTS otra_base.audits (id int NOT NULL PRIMARY KEY)');
        $this->raiz()->unprepared("GRANT {$permiso} ON {$sobre} TO PUBLIC");

        try {
            $doctor = $this->doctor();
            $dice === null
                ? $doctor->doesntExpectOutputToContain('recibe permisos de PUBLIC')->expectsOutputToContain('Sin fallas.')->assertExitCode(0)->run()
                : $doctor->expectsOutputToContain("recibe permisos de PUBLIC ({$dice})")->assertExitCode(1)->run();
        } finally {
            $this->raiz()->unprepared("REVOKE {$permiso} ON {$sobre} FROM PUBLIC; DROP DATABASE IF EXISTS otra_base");
        }
    }

    /** @return array<string, array{string, string, ?string}> */
    public static function permisosDePublic(): array
    {
        return [
            'global' => ['UPDATE', '*.*', 'UPDATE ON *.*'],
            'de una tabla' => ['DELETE', 'traza.audits', 'DELETE ON `traza`.`audits`'],
            'de una tabla que no es de la cadena' => ['SELECT', 'traza.migrations', 'SELECT ON `traza`.`migrations`'],
            'de la base, con comodín' => ['INSERT', '`tra%`.*', 'INSERT ON `tra%`.*'],
            'de otra base' => ['SELECT', 'otra_base.*', null],
            'de una tabla de otra base' => ['UPDATE', 'otra_base.audits', null],
        ];
    }

    #[Group('solo-mariadb')]
    public function test_en_mariadb_un_rol_dado_a_public_es_una_falla(): void
    {
        $this->soloEn('mariadb');
        $this->raiz()->unprepared('CREATE ROLE IF NOT EXISTS traza_publico; GRANT UPDATE ON traza.* TO traza_publico; GRANT traza_publico TO PUBLIC');

        try {
            $fila = $this->registro();
            $this->comoLaApp();

            // Medido: el rol vale para la app sin SET ROLE, y no aparece entre sus roles ni entre sus permisos.
            $this->assertSame([], DB::connection('prueba')->select('select role_name from information_schema.applicable_roles'));
            $this->assertStringContainsString('La auditoría no se modifica', (string) $this->rechazo(DB::connection('prueba'), "UPDATE audits SET event = 'otro' WHERE id = {$fila->getKey()}"));

            $this->doctor()
                ->expectsOutputToContain('recibe permisos de PUBLIC (el rol `traza_publico`)')
                ->assertExitCode(1)
                ->run();
        } finally {
            $this->raiz()->unprepared('REVOKE traza_publico FROM PUBLIC; DROP ROLE IF EXISTS traza_publico');
        }
    }

    #[Group('solo-mysql')]
    public function test_en_mysql_informa_como_limite_lo_que_el_permiso_rechaza_sin_anotar(): void
    {
        $this->soloEn('mysql');

        $sabor = self::enMariaDb() ? 'MariaDB' : 'MySQL';

        $this->doctor()
            ->expectsOutputToContain("El servidor es {$sabor} ")
            ->expectsOutputToContain('LÍMITE')
            ->expectsOutputToContain("Lo que {$sabor} rechaza por permiso no queda anotado")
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

    /** MariaDB no tiene `enforce_gtid_consistency`. */
    #[Group('solo-mysql')]
    #[Group('sin-mariadb')]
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
    public function test_en_mysql_falla_si_la_tabla_de_rechazos_no_es_myisam(): void
    {
        $this->soloEn('mysql');
        // Como queda si el servidor cambió el motor al crearla.
        $this->comoDueno(fn (Connection $dueno) => $dueno->unprepared('ALTER TABLE activity_rejections ENGINE = InnoDB'));

        $this->doctor()
            ->expectsOutputToContain('La tabla activity_rejections es InnoDB y no MyISAM')
            ->doesntExpectOutputToContain('se anotan en activity_rejections')
            ->assertExitCode(1);
    }

    #[Group('solo-mariadb')]
    public function test_en_mariadb_el_doctor_no_habla_de_gtid_y_revisa_la_lectura_con_candado(): void
    {
        $this->soloEn('mariadb');

        $this->doctor()
            ->expectsOutputToContain('El servidor deja que un disparador anote el intento que rechaza')
            ->expectsOutputToContain('innodb_snapshot_isolation está apagado')
            ->expectsOutputToContain('activity_rejections, que es MyISAM')
            ->doesntExpectOutputToContain('enforce_gtid_consistency')
            ->assertExitCode(0);
    }

    #[Group('solo-mariadb')]
    public function test_en_mariadb_innodb_snapshot_isolation_encendido_es_una_falla(): void
    {
        $this->soloEn('mariadb');

        $this->conAjuste('innodb_snapshot_isolation', 'ON', 'OFF', fn () => $this->doctor()
            ->expectsOutputToContain('innodb_snapshot_isolation está encendido')
            ->assertExitCode(1)
            ->run());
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

    /** En MariaDB, `FOR UPDATE` pide solo SELECT: ver la prueba siguiente. */
    #[Group('solo-mysql')]
    #[Group('sin-mariadb')]
    public function test_en_mysql_falla_si_la_app_no_puede_tomar_la_fila_de_candado(): void
    {
        $this->soloEn('mysql');
        $this->raiz()->unprepared("REVOKE UPDATE ON traza.activity_chain_locks FROM '".self::APP."'@'%'");

        // Medido: con solo SELECT, el alta se detiene al tomar la fila con `FOR UPDATE`.
        $this->comoLaApp();
        $this->assertStringContainsString('command denied', (string) $this->error(fn () => $this->registro())?->getMessage());

        $this->doctor()->expectsOutputToContain('La cuenta de la app no tiene UPDATE sobre activity_chain_locks')->assertExitCode(1);
    }

    #[Group('solo-mariadb')]
    public function test_en_mariadb_la_app_toma_la_fila_de_candado_con_solo_select(): void
    {
        $this->soloEn('mariadb');
        $this->raiz()->unprepared("REVOKE UPDATE ON traza.activity_chain_locks FROM '".self::APP."'@'%'");

        // Medido: con solo SELECT, el alta toma la fila con `FOR UPDATE` y encadena.
        $this->comoLaApp();
        $this->assertNull($this->error(fn () => $this->registro()));
        $this->assertNotNull($this->rechazo(DB::connection('prueba'), "UPDATE activity_chain_locks SET chain = 'otra'"));

        $this->doctor()
            ->doesntExpectOutputToContain('no tiene UPDATE sobre activity_chain_locks')
            ->expectsOutputToContain('La cadena «audits» tiene su fila de candado');
    }

    /** Con solo SELECT la fila sigue siendo un candado: la otra sesión espera, no se cuela. */
    #[Group('solo-mariadb')]
    public function test_en_mariadb_con_solo_select_la_fila_de_candado_detiene_a_otra_sesion(): void
    {
        $this->soloEn('mariadb');
        $this->raiz()->unprepared("REVOKE UPDATE ON traza.activity_chain_locks FROM '".self::APP."'@'%'");

        $this->otraSesionEsperaElCandado();
    }

    /** Medido: quien espera la fila de candado más que `innodb_lock_wait_timeout` recibe el error 1205 y su alta no entra. */
    #[Group('solo-mysql')]
    public function test_en_mysql_quien_espera_el_candado_mas_que_el_limite_recibe_el_error_1205(): void
    {
        $this->soloEn('mysql');

        $this->otraSesionEsperaElCandado();
    }

    /**
     * Una sesión de la app da de alta un registro dentro de una transacción
     * que no cierra; otra, con un segundo de espera, intenta lo mismo. Al
     * cerrar la primera, la segunda entra.
     */
    private function otraSesionEsperaElCandado(): void
    {
        $this->comoLaApp();
        $una = DB::connection('prueba');
        DB::connection('otra')->unprepared('SET SESSION innodb_lock_wait_timeout = 1');
        $enLaOtra = function (): ?Throwable {
            config(['audit.drivers.database.connection' => 'otra']);

            try {
                return $this->error(fn () => $this->registro());
            } finally {
                config(['audit.drivers.database.connection' => null]);
            }
        };

        $una->beginTransaction();

        try {
            $this->registro();
            $this->assertStringContainsString('1205 Lock wait timeout exceeded', (string) $enLaOtra()?->getMessage());
        } finally {
            $una->rollBack();
        }

        $this->assertNull($enLaOtra());
        $this->assertSame(1, $una->table('audits')->count());
    }

    /** Lo que dice el doctor cuando no tiene con qué ver los disparadores y la tabla de rechazos. */
    private static function sinVer(): string
    {
        return self::enMariaDb() ? 'no puede ver la tabla de rechazos' : 'no puede ver los disparadores';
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

    /** Con `mysql` corre también en MariaDB, que usa la misma pieza de motor. */
    private function soloEn(string $motor): void
    {
        if (! in_array($motor, self::enMariaDb() ? ['mysql', 'mariadb'] : [self::motor()], true)) {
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
