<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Zygma\Trace\Models\Activity;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Tests\Support\Colaborador;
use Zygma\Trace\Tests\Support\ColaboradorSinTransaccion;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use OwenIt\Auditing\Events\Auditing;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\PermissionServiceProvider;

/**
 * Quién le dio o le quitó qué rol a quién queda en la auditoría, con la
 * actividad apagada, que es como nace el paquete.
 *
 * Spatie avisa lo que se le pidió y no lo que cambió: guardar los mismos roles
 * le hace decir «quité todos» y «puse todos». Aquí se exige lo que cambió.
 */
class CambiosDeRolTest extends AnfitrionTestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), PermissionServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('activity.enabled', false);
        $app['config']->set('permission.events_enabled', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->comoDueno(function (Connection $dueno): void {
            foreach (['roles', 'permissions'] as $tabla) {
                $dueno->getSchemaBuilder()->create($tabla, function (Blueprint $t): void {
                    $t->id();
                    $t->unsignedBigInteger('team_id')->nullable();
                    $t->string('name');
                    $t->string('guard_name');
                    $t->timestamps();
                });
            }
            foreach (['model_has_roles' => 'role_id', 'model_has_permissions' => 'permission_id'] as $tabla => $columna) {
                $dueno->getSchemaBuilder()->create($tabla, function (Blueprint $t) use ($columna): void {
                    $t->unsignedBigInteger($columna);
                    $t->string('model_type');
                    $t->unsignedBigInteger('model_id');
                    $t->unsignedBigInteger('team_id')->nullable();
                });
            }
            $dueno->getSchemaBuilder()->create('role_has_permissions', function (Blueprint $t): void {
                $t->unsignedBigInteger('permission_id');
                $t->unsignedBigInteger('role_id');
            });
        });

        foreach (['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $tabla) {
            $this->darALaApp('SELECT, INSERT, UPDATE, DELETE', $tabla);
        }

        foreach (['admin', 'editor', 'lector'] as $rol) {
            Role::create(['name' => $rol]);
        }
        foreach (['ver', 'crear', 'borrar'] as $permiso) {
            Permission::create(['name' => $permiso]);
        }
    }

    protected function tearDown(): void
    {
        Relation::requireMorphMap(false);
        Relation::morphMap([], false);

        parent::tearDown();
    }

    public function test_dar_y_quitar_un_rol_queda_en_la_cadena_con_la_actividad_apagada(): void
    {
        $ana = $this->colaborador('Ana');
        $luis = $this->colaborador('Luis');
        Auth::login($ana);

        $luis->assignRole('admin');
        $luis->removeRole('admin');

        [$alta, $baja] = $this->registros();

        $this->assertSame(['roles-changed', [], ['roles' => [1 => 'admin']]], [$alta->event, $alta->old_values, $alta->new_values]);
        $this->assertSame(['roles-changed', ['roles' => [1 => 'admin']], []], [$baja->event, $baja->old_values, $baja->new_values]);
        $this->assertSame([Colaborador::class, (string) $luis->id], [$alta->auditable_type, (string) $alta->auditable_id]);
        $this->assertSame([Colaborador::class, (string) $ana->id], [$alta->user_type, (string) $alta->user_id]);
        $this->assertStringContainsString('canal:', (string) $alta->tags);
        $this->assertNull(Audit::verifyChain()['broken']);
        $this->artisan('audits:verify')->assertExitCode(0);
        $this->assertSame(0, Activity::count());
    }

    public function test_los_permisos_de_un_rol_y_los_de_una_persona_tambien(): void
    {
        $rol = Role::findByName('editor');
        $luis = $this->colaborador('Luis');

        $rol->givePermissionTo('ver', 'crear');
        $rol->revokePermissionTo('crear');
        $luis->givePermissionTo('borrar');

        $this->assertSame([
            [Role::class, 'permissions-changed', [], ['permissions' => [1 => 'ver', 2 => 'crear']]],
            [Role::class, 'permissions-changed', ['permissions' => [2 => 'crear']], []],
            [Colaborador::class, 'permissions-changed', [], ['permissions' => [3 => 'borrar']]],
        ], $this->resumen());
    }

    public function test_guardar_el_mismo_conjunto_no_deja_registro(): void
    {
        $luis = $this->colaborador('Luis')->assignRole('admin', 'editor');
        $rol = Role::findByName('editor')->givePermissionTo('ver', 'crear');
        $antes = count($this->registros());

        $luis->syncRoles('editor', 'admin');
        $luis->syncRoles(['admin', 'editor']);
        $rol->syncPermissions('ver', 'crear');
        // El alta que un seeder repite en cada despliegue.
        $luis->assignRole('admin');
        $rol->givePermissionTo('ver');

        $this->assertCount($antes, $this->registros());
    }

    public function test_guardar_otro_conjunto_deja_un_registro_con_lo_que_cambio(): void
    {
        $luis = $this->colaborador('Luis')->assignRole('admin', 'editor');
        $rol = Role::findByName('editor')->givePermissionTo('ver', 'crear');

        $luis->syncRoles('editor', 'lector');
        $rol->syncPermissions('crear', 'borrar');
        $luis->syncRoles([]);
        $luis->syncRoles('lector');

        $this->assertSame([
            [Colaborador::class, 'roles-changed', ['roles' => [1 => 'admin']], ['roles' => [3 => 'lector']]],
            [Role::class, 'permissions-changed', ['permissions' => [1 => 'ver']], ['permissions' => [3 => 'borrar']]],
            [Colaborador::class, 'roles-changed', ['roles' => [2 => 'editor', 3 => 'lector']], []],
            [Colaborador::class, 'roles-changed', [], ['roles' => [3 => 'lector']]],
        ], array_slice($this->resumen(), 2));
    }

    /** Un sistema con un solo dueño le quita el rol al anterior cuando se lo da a otro. */
    public function test_quitarle_un_rol_a_otra_persona_a_mitad_de_un_sync_tambien_se_registra(): void
    {
        $ana = $this->colaborador('Ana')->assignRole('admin');
        $luis = $this->colaborador('Luis')->assignRole('lector');
        Event::listen(RoleDetachedEvent::class, fn (RoleDetachedEvent $evento) => $evento->model->is($luis) ? $ana->removeRole('admin') : null);

        $luis->syncRoles('admin');

        $this->assertSame([
            [(string) $ana->id, ['roles' => [1 => 'admin']], []],
            [(string) $luis->id, ['roles' => [3 => 'lector']], ['roles' => [1 => 'admin']]],
        ], array_map(fn (Audit $fila): array => [(string) $fila->auditable_id, $fila->old_values, $fila->new_values], array_slice($this->registros(), 2)));
    }

    public function test_el_rol_que_reparte_un_seeder_queda_encadenado(): void
    {
        $luis = $this->colaborador('Luis');

        Model::withoutEvents(fn () => $luis->assignRole('admin'));

        $this->assertCount(1, $this->registros());
        $this->assertNull(Audit::verifyChain()['broken']);
    }

    /**
     * La baja que Spatie no avisa no se registra, pero el alta que viene después
     * sí: lo último anotado dice que lo tenía, y no es cierto.
     */
    public function test_volver_a_dar_lo_que_se_quito_sin_aviso_se_registra(): void
    {
        $luis = $this->colaborador('Luis')->assignRole('admin');
        $luis->roles()->detach();
        $luis->assignRole('admin');
        $luis->roles()->detach();
        $luis->syncRoles('admin');

        $this->assertSame(array_fill(0, 3, [Colaborador::class, 'roles-changed', [], ['roles' => [1 => 'admin']]]), $this->resumen());
    }

    /** Un permiso y un rol se unen por los dos lados, y cada lado se registra a su nombre. */
    public function test_volver_a_dar_un_permiso_que_se_quito_desde_el_otro_lado_se_registra(): void
    {
        Role::findByName('editor')->givePermissionTo('ver');
        Permission::findByName('ver')->removeRole('editor');
        Role::findByName('editor')->givePermissionTo('ver');

        $this->assertSame([
            [Role::class, 'permissions-changed', [], ['permissions' => [1 => 'ver']]],
            [Permission::class, 'roles-changed', ['roles' => [2 => 'editor']], []],
            [Role::class, 'permissions-changed', [], ['permissions' => [1 => 'ver']]],
        ], $this->resumen());
    }

    public function test_repetir_un_rol_que_ya_tenia_antes_de_instalar_no_deja_registro(): void
    {
        $luis = $this->colaborador('Luis');
        DB::table('model_has_roles')->insert(['role_id' => 1, 'model_type' => Colaborador::class, 'model_id' => $luis->id]);
        app()->forgetScopedInstances(); // Fue en otra petición.

        $luis->assignRole('admin');
        $this->assertSame([], $this->registros());

        $luis->assignRole('admin', 'editor');
        $this->assertSame([[Colaborador::class, 'roles-changed', [], ['roles' => [2 => 'editor']]]], $this->resumen());
    }

    /** Una importación grande apaga los eventos de la conexión para no gastar memoria. */
    public function test_sin_los_eventos_de_la_conexion_se_registra_lo_que_se_pidio(): void
    {
        $luis = $this->colaborador('Luis');
        DB::connection()->unsetEventDispatcher();

        $luis->assignRole('admin');

        $this->assertSame([[Colaborador::class, 'roles-changed', [], ['roles' => [1 => 'admin']]]], $this->resumen());
    }

    /** Las filas que el sistema inserta a mano pasan por la misma conexión. */
    public function test_lo_que_se_inserta_a_mano_no_se_confunde_con_lo_que_se_pide(): void
    {
        $luis = $this->colaborador('Luis')->assignRole('admin');
        $fila = ['role_id' => 1, 'model_type' => 'OtraClase', 'model_id' => $luis->id];

        DB::table('model_has_roles')->insert($fila);
        DB::table('model_has_roles')->insert(['role_id' => DB::raw('3')] + $fila);
        $luis->roles()->attach(2);
        $luis->roles()->detach(2);
        $luis->permissions()->attach(1);
        $luis->assignRole('admin');
        $luis->givePermissionTo('ver');

        $this->assertSame([
            [Colaborador::class, 'roles-changed', [], ['roles' => [1 => 'admin']]],
            [Colaborador::class, 'permissions-changed', [], ['permissions' => [1 => 'ver']]],
        ], $this->resumen());
    }

    public function test_repetirle_el_rol_a_otra_persona_a_mitad_de_un_alta_no_confunde_de_quien_es(): void
    {
        $ana = $this->colaborador('Ana')->assignRole('admin');
        $luis = $this->colaborador('Luis');
        // Antes que la escucha del paquete: el alta de Luis espera mientras se repite la de Ana.
        $propias = Event::getRawListeners()[RoleAttachedEvent::class];
        Event::forget(RoleAttachedEvent::class);
        Event::listen(RoleAttachedEvent::class, fn (RoleAttachedEvent $evento) => $evento->model->is($luis) ? $ana->assignRole('admin') : null);
        array_map(fn (mixed $escucha) => Event::listen(RoleAttachedEvent::class, $escucha), $propias);

        $luis->assignRole('admin');

        $this->assertSame([(string) $ana->id, (string) $luis->id], array_map(fn (Audit $fila): string => (string) $fila->auditable_id, $this->registros()));
    }

    /** Un rol borrado y vuelto a crear se llama igual y es otro. */
    public function test_volver_a_dar_un_rol_que_se_quito_se_registra_otra_vez(): void
    {
        $luis = $this->colaborador('Luis')->assignRole('admin');
        $luis->removeRole('admin');
        $luis->assignRole('admin');
        Role::findByName('admin')->delete();
        Role::create(['name' => 'admin']);
        $luis->refresh()->assignRole('admin');

        $this->assertSame([
            [[], ['roles' => [1 => 'admin']]],
            [['roles' => [1 => 'admin']], []],
            [[], ['roles' => [1 => 'admin']]],
            [[], ['roles' => [4 => 'admin']]],
        ], array_map(fn (Audit $fila): array => [$fila->old_values, $fila->new_values], $this->registros()));
    }

    public function test_el_cambio_y_su_registro_se_guardan_juntos_en_la_transaccion_de_quien_llama(): void
    {
        $luis = $this->colaborador('Luis');

        $this->assertInstanceOf(RuntimeException::class, $this->error(fn () => DB::transaction(function () use ($luis): void {
            $luis->syncRoles('admin');
            throw new RuntimeException('algo falló después');
        })));
        $this->assertSame([], $this->registros());

        config(['activity.chain.key' => null]);
        $this->assertStringContainsString('AUDIT_CHAIN_KEY', (string) $this->error(fn () => DB::transaction(fn () => $luis->syncRoles('admin')))?->getMessage());
        $this->assertSame(0, DB::table('model_has_roles')->count());
    }

    /** El rol ya quedó cuando llega el aviso: si el registro falla, se deshace. */
    public function test_un_cambio_que_no_se_pudo_registrar_se_deshace(): void
    {
        $luis = $this->colaborador('Luis')->assignRole('lector');
        $rol = Role::findByName('editor')->givePermissionTo('ver');
        $antes = count($this->registros());
        $llave = config('activity.chain.key');
        config(['activity.chain.key' => null]);
        // Otra petición guarda los permisos en caché mientras el cambio está hecho.
        Event::listen(Auditing::class, function (): void {
            app(PermissionRegistrar::class)->getPermissions();
        });

        foreach ([
            fn () => $luis->assignRole('admin', 'lector'),
            fn () => $rol->givePermissionTo('crear'),
        ] as $cambio) {
            $this->assertStringContainsString('AUDIT_CHAIN_KEY', (string) $this->error($cambio)?->getMessage());
        }
        DB::transaction(fn () => $this->error(fn () => $luis->assignRole('admin')));

        config(['activity.chain.key' => $llave]);
        $this->assertSame(['lector'], $luis->fresh()?->getRoleNames()->all());
        $this->assertSame(['ver'], $rol->fresh()?->permissions->pluck('name')->all());
        $editor = $luis->assignRole('editor')->fresh();
        $this->assertSame([true, false], [$editor?->can('ver'), $editor?->can('crear')]);
        $this->assertCount($antes + 1, $this->registros());
    }

    /**
     * Spatie avisa lo que se le pidió quitar, lo tuviera o no la persona:
     * reponerlo al fallar el registro la volvería administradora.
     */
    public function test_lo_que_se_quita_no_se_repone_si_falla_el_registro(): void
    {
        $luis = $this->colaborador('Luis')->assignRole('lector')->givePermissionTo('ver');
        $rol = Role::findByName('editor')->givePermissionTo('ver');
        $antes = count($this->registros());
        $llave = config('activity.chain.key');
        config(['activity.chain.key' => null]);
        Log::spy();

        foreach ([
            fn () => $luis->removeRole('admin'),
            fn () => $luis->revokePermissionTo('borrar'),
            fn () => $rol->revokePermissionTo('crear'),
            fn () => $luis->removeRole('lector'),
        ] as $cambio) {
            $this->assertStringContainsString('AUDIT_CHAIN_KEY', (string) $this->error($cambio)?->getMessage());
        }

        config(['activity.chain.key' => $llave]);
        $this->assertSame([], $luis->fresh()?->getRoleNames()->all());
        $this->assertSame(['ver'], $luis->fresh()?->getPermissionNames()->all());
        $this->assertSame(['ver'], $rol->fresh()?->permissions->pluck('name')->all());
        $this->assertCount($antes, $this->registros());
        // Lo que se quitó y no quedó en la auditoría se dice en el registro de errores.
        Log::shouldHaveReceived('critical')->times(4);
        Log::shouldHaveReceived('critical')->withArgs(fn (string $mensaje, array $datos): bool => $datos === [
            'type' => $luis->getMorphClass(), 'id' => $luis->getKey(), 'old' => ['roles' => [3 => 'lector']],
        ])->once();
    }

    /** Un `sync` sí sabe lo que tenía, y en qué equipo: Spatie lo acaba de leer. */
    #[TestWith([Colaborador::class])]
    #[TestWith([ColaboradorSinTransaccion::class])]
    public function test_un_sync_que_no_se_pudo_registrar_deja_lo_que_tenia(string $clase): void
    {
        config(['permission.teams' => true]);
        app()->forgetInstance(PermissionRegistrar::class);
        setPermissionsTeamId(8);
        $luis = $clase::create(['name' => 'Luis', 'email' => 'luis@ejemplo.test', 'password' => 'password'])->assignRole('lector')->givePermissionTo('ver');
        $llave = config('activity.chain.key');
        config(['activity.chain.key' => null]);

        foreach ([fn () => $luis->syncRoles('admin'), fn () => $luis->syncPermissions('crear'), fn () => $luis->syncRoles()] as $cambio) {
            $this->assertStringContainsString('AUDIT_CHAIN_KEY', (string) $this->error($cambio)?->getMessage());
        }

        config(['activity.chain.key' => $llave]);
        foreach (['model_has_roles' => 'role_id', 'model_has_permissions' => 'permission_id'] as $tabla => $columna) {
            $this->assertEquals([(object) [$columna => $tabla === 'model_has_roles' ? 3 : 1, 'team_id' => 8]], DB::table($tabla)->get([$columna, 'team_id'])->all());
        }
    }

    /** Quien limpia los permisos propios de una persona cada vez que cambia de rol. */
    public function test_quitarle_un_permiso_a_mitad_de_un_sync_de_roles_tambien_se_registra(): void
    {
        $luis = $this->colaborador('Luis')->assignRole('lector')->givePermissionTo('ver');
        Event::listen(RoleDetachedEvent::class, fn (RoleDetachedEvent $evento) => $evento->model->revokePermissionTo('ver'));

        $luis->syncRoles('admin');

        $this->assertSame([
            [Colaborador::class, 'permissions-changed', ['permissions' => [1 => 'ver']], []],
            [Colaborador::class, 'roles-changed', ['roles' => [3 => 'lector']], ['roles' => [1 => 'admin']]],
        ], array_slice($this->resumen(), 2));
    }

    /** Una sesión con la foto de antes hace de réplica de lectura que todavía no se pone al día. */
    public function test_con_una_replica_de_lectura_atrasada_se_registra_igual(): void
    {
        $luis = $this->colaborador('Luis')->assignRole('lector');
        $replica = DB::connection('otra');
        $replica->statement('set session '.(self::enMySql() ? '' : 'characteristics as ').'transaction isolation level repeatable read');
        $replica->beginTransaction();
        $replica->table('roles')->count();
        DB::connection()->setReadPdo($replica->getPdo());

        try {
            $luis->removeRole('lector');
            $luis->assignRole(Role::create(['name' => 'recién creado']));
        } finally {
            DB::connection()->setReadPdo(null);
            $replica->rollBack();
        }

        $this->assertSame([
            [Colaborador::class, 'roles-changed', ['roles' => [3 => 'lector']], []],
            [Colaborador::class, 'roles-changed', [], ['roles' => [4 => 'recién creado']]],
        ], array_slice($this->resumen(), 1));
    }

    public function test_el_rol_que_se_da_antes_de_guardar_a_la_persona_se_registra_al_guardarla(): void
    {
        $nueva = new Colaborador(['name' => 'Eva', 'email' => 'eva@ejemplo.test', 'password' => 'password']);
        $nueva->assignRole('editor');
        $this->assertSame([], $this->registros());

        $this->colaborador('Luis');
        $nueva->save();
        $nueva->update(['name' => 'Eva María']);

        $this->assertSame([[Colaborador::class, 'roles-changed', [], ['roles' => [2 => 'editor']]]], $this->resumen());
        $this->assertSame((string) $nueva->id, (string) $this->registros()[0]->auditable_id);
    }

    /** Una migración del anfitrión puede repartir permisos antes de que exista la tabla. */
    public function test_sin_la_tabla_de_auditoria_el_rol_se_da_igual(): void
    {
        config(['audit.drivers.database.table' => 'todavia_no_existe']);

        $luis = $this->colaborador('Luis');
        $luis->assignRole('admin');
        $luis->syncRoles('editor');

        $this->assertSame(['editor'], $luis->getRoleNames()->all());
    }

    public function test_con_la_auditoria_apagada_no_se_registra(): void
    {
        config(['audit.enabled' => false]);

        $this->colaborador('Luis')->assignRole('admin');

        $this->assertSame([], $this->registros());
    }

    /** `Role` fuera del mapa no puede impedir que se le den permisos. */
    public function test_con_el_mapa_de_alias_obligatorio_un_rol_sin_alias_se_registra_por_su_clase(): void
    {
        Relation::enforceMorphMap(['colaborador' => Colaborador::class]);

        Role::findByName('editor')->givePermissionTo('ver');
        $this->colaborador('Luis')->assignRole('editor');

        $this->assertSame([Role::class, 'colaborador'], array_column($this->resumen(), 0));
    }

    public function test_con_equipos_el_mismo_rol_en_otro_equipo_es_otro_cambio(): void
    {
        config(['permission.teams' => true]);
        app()->forgetInstance(PermissionRegistrar::class);
        $luis = $this->colaborador('Luis');

        foreach ([7, 7, 8] as $equipo) {
            setPermissionsTeamId($equipo);
            $luis->assignRole('admin');
        }
        DB::table('model_has_roles')->insert(['role_id' => 1, 'model_type' => Colaborador::class, 'model_id' => $luis->id, 'team_id' => 9]);
        $luis->assignRole('admin');
        $llave = config('activity.chain.key');
        config(['activity.chain.key' => null]);
        $this->error(fn () => $luis->syncRoles('editor'));
        config(['activity.chain.key' => $llave]);
        $luis->syncRoles([]);

        $this->assertSame([
            [Colaborador::class, 'roles-changed', ['team_id' => 7], ['team_id' => 7, 'roles' => [1 => 'admin']]],
            [Colaborador::class, 'roles-changed', ['team_id' => 8], ['team_id' => 8, 'roles' => [1 => 'admin']]],
            [Colaborador::class, 'roles-changed', ['team_id' => 8, 'roles' => [1 => 'admin']], ['team_id' => 8]],
        ], $this->resumen());
    }

    private function colaborador(string $nombre): Colaborador
    {
        return Colaborador::create(['name' => $nombre, 'email' => strtolower($nombre).'@ejemplo.test', 'password' => 'password']);
    }

    /** @return list<Audit> */
    private function registros(): array
    {
        return array_values(Audit::query()->orderBy('id')->get()->all());
    }

    /** @return list<array{string, string, array<string, mixed>, array<string, mixed>}> */
    private function resumen(): array
    {
        return array_map(fn (Audit $fila): array => [$fila->auditable_type, $fila->event, $fila->old_values, $fila->new_values], $this->registros());
    }
}
