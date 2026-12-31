<?php

declare(strict_types=1);

namespace Zygma\Trace\Testing;

use Carbon\CarbonImmutable;
use Closure;
use Zygma\Trace\ActivityCatalog;
use Zygma\Trace\ActivityRecorder;
use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Enums\AccessActivity;
use Zygma\Trace\Models\Activity;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\Channel;
use Zygma\Trace\Support\HostModels;
use Zygma\Trace\Support\ModelDecisions;
use Zygma\Trace\Support\SecretRedactor;
use Zygma\Trace\Support\Trace;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\PreCondition;
use Throwable;

/**
 * La batería de aceptación: las pruebas con las que un sistema comprueba, en
 * su propia base de pruebas, que la trazabilidad registra, se encadena y se
 * protege. Es un trait para una clase de prueba del sistema, que conserva su
 * `TestCase` y declara su base de pruebas y un modelo auditado:
 *
 *     class TrazabilidadTest extends TestCase
 *     {
 *         use AcceptanceBattery;
 *
 *         protected function batteryDatabase(): string
 *         {
 *             return 'sistema_pruebas';
 *         }
 *
 *         protected function auditedModel(): Model
 *         {
 *             return new Cliente(['nombre' => 'Pepe']);
 *         }
 *
 *         protected function auditedChange(): array
 *         {
 *             return ['nombre' => 'José'];
 *         }
 *     }
 *
 * Qué pide del sistema:
 *
 * - La base de pruebas ya migrada, y la clase sin `RefreshDatabase` ni
 *   `DatabaseTransactions`: alterar una fila con la protección apagada lo hace
 *   la cuenta dueña por otra conexión, que no ve lo que está sin confirmar.
 * - `audits` y `activity_log` en una misma base, y una conexión que entre a
 *   ella con la cuenta que migra, declarada en `ownerConnection()`. En
 *   Postgres puede ser la de la app si es la misma cuenta; en MySQL y en
 *   MariaDB tiene que ser otra.
 * - Si la suite entra con la cuenta que migra, que es como `RefreshDatabase`
 *   corre en las demás clases de un sistema con dos cuentas, una conexión con
 *   la de la app, declarada en `appConnection()`: la batería la abre y escribe
 *   por ella. Ahí `ownerConnection()` puede faltar: es la de la suite.
 * - `config/audit.php` como lo pide la guía, con `console` en `true`: PHPUnit
 *   corre en consola.
 *
 * Qué hace con la base: cada prueba empieza y termina con `audits` y
 * `activity_log` vacías, y borra las filas del modelo y los usuarios que creó.
 * Para eso la cuenta dueña quita la protección y la repone. Por eso corre solo
 * contra la base que el sistema nombra en `batteryDatabase()`: se niega a
 * empezar fuera del entorno `testing`, y también si alguna de sus conexiones
 * entró a otra base, que es lo que pasa cuando ese entorno apunta a la del
 * sistema.
 *
 * Mientras corre fija en su proceso la llave de la cadena, la cola `sync`,
 * `activity.enabled` y un disco `local` de mentira, donde las verificaciones
 * guardan sus cabezas.
 */
trait AcceptanceBattery
{
    /** @var list<Model> Lo que la batería guardó en las tablas del sistema, para borrarlo al cerrar. */
    private array $batteryRows = [];

    private ?string $batteryTimezone = null;

    /** La conexión con la que entró la suite, antes de que la batería abriera la de la app. */
    private ?string $batterySuite = null;

    /** Una instancia válida y sin guardar del modelo auditado: con `Auditable` y `SavesWithItsAudit` o `SoftDeletesWithItsAudit`. */
    abstract protected function auditedModel(): Model;

    /**
     * Lo que cambia la edición: al menos un atributo, con un valor distinto
     * del que trae `auditedModel()`. Sin atributos secretos.
     *
     * @return array<string, mixed>
     */
    abstract protected function auditedChange(): array;

    /**
     * El nombre de la base de pruebas del sistema, escrito y no leído de la
     * configuración: la batería se niega a empezar contra una que se llame
     * distinto. Solo compara el nombre, no el servidor.
     */
    abstract protected function batteryDatabase(): string;

    /** La conexión con la cuenta que migra. Sin declararla, la de la suite. */
    protected function ownerConnection(): ?string
    {
        return null;
    }

    /**
     * La conexión con la cuenta de la app. Sin declararla, la de la suite. Un
     * sistema con dos cuentas cuya suite entra con la que migra, para que
     * `RefreshDatabase` corra en sus otras clases, la declara aquí: mientras
     * corre, la batería la deja como conexión principal.
     */
    protected function appConnection(): ?string
    {
        return null;
    }

    /** Un usuario del sistema, ya guardado, que entra con su `email` y esa contraseña. */
    protected function accessUser(string $password): Authenticatable
    {
        return config('auth.providers.users.model')::factory()->create(['password' => Hash::make($password)]);
    }

    #[PreCondition]
    protected function openAcceptanceBattery(): void
    {
        if (! app()->runningUnitTests()) {
            $this->fail('La batería vacía audits y activity_log: solo corre con APP_ENV=testing, contra una base de pruebas.');
        }
        $this->batterySuite ??= DB::getDefaultConnection();
        DB::setDefaultConnection($this->appConnection() ?? $this->batterySuite);
        // En la de la suite abre `RefreshDatabase` su transacción, y con la dueña se vacían las cadenas.
        foreach ([$this->batterySuite, $this->ownerConnection() ?? $this->batterySuite, (new Audit)->getConnectionName(), (new Activity)->getConnectionName()] as $conexion) {
            if (DB::connection($conexion)->transactionLevel() > 0) {
                $this->fail('La batería no corre dentro de una transacción: quita RefreshDatabase y DatabaseTransactions de esta clase.');
            }
        }
        $this->batteryOwner();

        config(['activity.enabled' => true, 'activity.chain.key' => 'llave-de-la-bateria', 'queue.default' => 'sync']);
        Storage::fake('local');
        ActivityCatalog::kinds(BatteryFact::class);
        Route::middleware('web')->post('/_bateria/entrar', fn (Request $peticion): string => Auth::attempt($peticion->only('email', 'password')) ? 'dentro' : 'fuera');
        Route::middleware('web')->post('/_bateria/salir', function (): string {
            Auth::logout();

            return 'fuera';
        });

        if ($this->batteryTimezone === null) {
            $this->batteryTimezone = date_default_timezone_get();
            $this->beforeApplicationDestroyed(fn () => $this->closeAcceptanceBattery());
        }
        $this->emptyTheChains();
    }

    /** Deja la base como la encontró: sin lo que creó y con las cadenas vacías y protegidas. */
    protected function closeAcceptanceBattery(): void
    {
        foreach (array_reverse($this->batteryRows) as $fila) {
            $fila->newQueryWithoutScopes()->whereKey($fila->getKey())->toBase()->delete();
        }
        $this->batteryRows = [];
        $this->emptyTheChains();
        date_default_timezone_set((string) $this->batteryTimezone);
    }

    /** Un modelo sin registrar puede ser una decisión o un olvido, y el código tiene que decir cuál. */
    public function test_cada_modelo_se_registra_o_se_excluye_con_su_motivo(): void
    {
        $codigo = app(HostModels::class);
        $modelos = ModelDecisions::of($codigo->all(), $codigo->unreadable);
        if ($modelos->count() === 0 && $modelos->unreadable === []) {
            $this->markTestSkipped('No hay modelos en las carpetas que carga el composer.json del sistema.');
        }

        $exclusion = "ActivityCatalog::exclude([Modelo::class => 'por qué no'])";
        foreach ([
            "Falta decidir si se registran. Haz que owen-it los audite, o exclúyelos desde el provider de su módulo con {$exclusion}:" => $modelos->pending,
            'Están excluidos y se registran igual: excluir no apaga owen-it. Quítales la auditoría, o quita la exclusión:' => $modelos->contradicted,
            "No se pudieron cargar, así que no se sabe si son modelos. Arréglalas, o di por qué no cuentan con {$exclusion}:" => $modelos->unreadable,
        ] as $falta => $clases) {
            $this->assertSame([], $clases, $falta."\n- ".implode("\n- ", $clases));
        }
    }

    public function test_crear_actualizar_eliminar_y_restaurar_dejan_una_fila_por_cambio(): void
    {
        $modelo = $this->auditedModel();
        $cambio = $this->auditedChange();
        $papelera = false;
        $antes = [];

        [$traza, $canal] = $this->inWebRequest(function () use ($modelo, $cambio, &$papelera, &$antes): void {
            $this->batterySave($modelo);
            $antes = Arr::only($modelo->getAttributes(), array_keys($cambio));
            $modelo->update($cambio);
            $modelo->delete();
            // Un modelo con papelera puede borrar de verdad lo que nadie usa: cuenta lo que hizo.
            if ($papelera = $modelo->exists) {
                $modelo->restore();
            }
        });

        $filas = $this->auditsOf($modelo);
        $this->assertSame([...['created', 'updated', 'deleted'], ...($papelera ? ['restored'] : [])], $filas->pluck('event')->all());
        foreach ($cambio as $atributo => $valor) {
            $this->assertEquals($antes[$atributo], $filas[0]->new_values[$atributo] ?? null, "El alta no guardó {$atributo}.");
            $this->assertEquals([$antes[$atributo], $valor], [$filas[1]->old_values[$atributo] ?? null, $filas[1]->new_values[$atributo] ?? null], "La edición no guardó {$atributo}.");
            $this->assertEquals($valor, $filas[2]->old_values[$atributo] ?? null, "El borrado no guardó {$atributo}.");
        }

        foreach ($filas as $fila) {
            $tags = explode(',', (string) $fila->tags);

            $this->assertContains('canal:'.$canal, $tags);
            $this->assertContains('traza:'.$traza, $tags);
            $this->assertSame(
                $fila->event === 'deleted' && ! $papelera && self::hasTrash($modelo),
                in_array('borrado:definitivo', $tags, true),
                "El tag borrado:definitivo no dice lo que pasó en la fila «{$fila->event}».",
            );
        }

        $this->assertChained(new Audit);
        $this->assertSame(0, $this->verify('audits:verify')[0]);
    }

    /** owen-it registra igual el borrado que va a la papelera y el que no: el tag los distingue. */
    public function test_borrar_de_verdad_lleva_el_tag_de_borrado_definitivo(): void
    {
        $modelo = $this->auditedModel();
        if (! self::hasTrash($modelo)) {
            $this->markTestSkipped('El modelo declarado no tiene papelera: su borrado no lleva el tag.');
        }

        $this->batterySave($modelo)->forceDelete();

        $ultima = $this->auditsOf($modelo)->last();
        $this->assertSame('deleted', $ultima?->event);
        $this->assertContains('borrado:definitivo', explode(',', (string) $ultima?->tags));
        $this->assertFalse($modelo->newQueryWithoutScopes()->whereKey($modelo->getKey())->exists());
    }

    /** Sin la llave de la cadena la auditoría no se puede escribir, y el cambio se va con ella. */
    public function test_un_cambio_cuya_auditoria_falla_no_queda(): void
    {
        $modelo = $this->auditedModel();
        $cambio = $this->auditedChange();
        $filas = fn (): int => $modelo->newQueryWithoutScopes()->count();
        $falla = function (Closure $hace): void {
            config(['activity.chain.key' => '']);
            try {
                $hace();
                $this->fail('El cambio pasó sin su auditoría.');
            } catch (Throwable $error) {
                $this->assertStringContainsString('Falta AUDIT_CHAIN_KEY', $error->getMessage());
            } finally {
                config(['activity.chain.key' => 'llave-de-la-bateria']);
            }
        };

        $habia = $filas();
        $this->batteryRows[] = $nuevo = $this->auditedModel();
        $falla(fn () => $nuevo->save());
        $this->assertSame($habia, $filas(), 'El alta quedó sin su auditoría.');

        $this->batterySave($modelo);
        $antes = Arr::only($modelo->getAttributes(), array_keys($cambio));
        $falla(fn () => $modelo->update($cambio));
        $this->assertEquals($antes, Arr::only((array) $modelo->newQueryWithoutScopes()->whereKey($modelo->getKey())->toBase()->first(), array_keys($cambio)), 'La edición quedó sin su auditoría.');

        $falla(fn () => $modelo->fresh()?->delete());
        if (! self::hasTrash($modelo)) {
            $this->assertSame($habia + 1, $filas(), 'El borrado quedó sin su auditoría.');

            return;
        }
        $this->assertFalse($modelo->fresh()?->trashed(), 'El borrado quedó sin su auditoría.');

        $falla(fn () => $modelo->fresh()?->forceDelete());
        $this->assertSame($habia + 1, $filas(), 'El borrado definitivo quedó sin su auditoría.');

        $modelo->fresh()?->delete();
        if ($filas() === $habia) {
            return; // La borró de verdad: no hay nada que restaurar.
        }
        $falla(fn () => $modelo->newQueryWithoutScopes()->findOrFail($modelo->getKey())->restore());
        $this->assertTrue($modelo->newQueryWithoutScopes()->findOrFail($modelo->getKey())->trashed(), 'La restauración quedó sin su auditoría.');
    }

    public function test_un_atributo_secreto_se_guarda_oculto(): void
    {
        $modelo = $this->auditedModel();
        $secreto = array_key_first(array_filter($modelo->getAttributeModifiers(), fn (mixed $modificador): bool => $modificador === SecretRedactor::class));
        if ($secreto === null) {
            $this->markTestSkipped('El modelo declarado no tiene ningún atributo con SecretRedactor.');
        }

        $modelo->setAttribute($secreto, 'secreto-uno-de-la-bateria');
        $this->batterySave($modelo);
        $modelo->setAttribute($secreto, 'secreto-dos-de-la-bateria')->save();

        [$alta, $edicion] = $this->auditsOf($modelo)->all();
        $this->assertSame('[oculto]', $alta->new_values[$secreto] ?? null);
        $this->assertSame(['[oculto]', '[oculto]'], [$edicion->old_values[$secreto] ?? null, $edicion->new_values[$secreto] ?? null]);
        $this->assertStringNotContainsString('-de-la-bateria', (string) json_encode([$alta->getAttributes(), $edicion->getAttributes()]));
    }

    /** El correo de un intento fallido no se guarda en claro: su hash y su dominio. */
    public function test_entrar_salir_y_fallar_el_acceso_dejan_hechos_encadenados(): void
    {
        $usuario = $this->accessUser('clave-de-la-bateria');
        if ($usuario instanceof Model) {
            $this->batteryRows[] = $usuario;
        }

        $this->post('/_bateria/entrar', ['email' => 'Nadie@Bateria.Example', 'password' => 'mal'])->assertContent('fuera');
        $this->post('/_bateria/entrar', ['email' => data_get($usuario, 'email'), 'password' => 'clave-de-la-bateria'])->assertContent('dentro');
        $this->post('/_bateria/salir')->assertContent('fuera');

        // Solo los tres del acceso: el sistema puede anotar hechos propios al dar de alta a su usuario.
        $acceso = [AccessActivity::LoginFailed, AccessActivity::Login, AccessActivity::Logout];
        $hechos = Activity::query()->whereIn('event', array_column($acceso, 'value'))->orderBy('id')->get();
        $this->assertSame($acceso, $hechos->pluck('event')->all());
        [$fallo, $entrada, $salida] = $hechos->all();

        $this->assertNull($fallo->user_id);
        $this->assertSame(
            [hash('sha256', 'nadie@bateria.example'), 'bateria.example'],
            [$fallo->context['identifier_hash'] ?? null, $fallo->context['identifier_domain'] ?? null],
        );
        $this->assertStringNotContainsStringIgnoringCase('nadie@', (string) json_encode($fallo->getAttributes()));

        $this->assertEquals([$usuario->getAuthIdentifier(), $usuario->getAuthIdentifier()], [$entrada->user_id, $salida->user_id]);
        // El canal de cada ruta, el que le dé el mapa del sistema o `web`.
        $this->assertSame(
            [Channel::of(Request::create('/_bateria/entrar', 'POST')), Channel::of(Request::create('/_bateria/entrar', 'POST')), Channel::of(Request::create('/_bateria/salir', 'POST'))],
            [$fallo->context['canal'] ?? null, $entrada->context['canal'] ?? null, $salida->context['canal'] ?? null],
            'Un hecho del acceso no lleva el canal de la ruta por la que entró.',
        );
        $this->assertSame(64, strlen((string) $entrada->session_hash));
        $this->assertSame($entrada->session_hash, $salida->session_hash);
        $this->assertNotSame($entrada->trace_id, $salida->trace_id, 'Cada petición abre su propia traza.');

        $this->assertChained(new Activity);
        $this->assertSame(0, $this->verify('activity:verify')[0]);
    }

    public function test_un_job_despachado_desde_una_peticion_lleva_su_traza(): void
    {
        $modelo = $this->auditedModel();
        $cambio = $this->auditedChange();

        [$traza] = $this->inWebRequest(function () use ($modelo, $cambio): void {
            $this->batterySave($modelo);

            // Estática: el job se serializa, y no debe llevarse la clase de prueba.
            dispatch(static function () use ($modelo, $cambio): void {
                $modelo->update($cambio);
                app(ActivityRecorder::class)->record(BatteryFact::ContactsImported, null);
            });
        });

        $filas = $this->auditsOf($modelo);
        $this->assertSame(['created', 'updated'], $filas->pluck('event')->all());
        foreach ($filas as $fila) {
            $this->assertContains('traza:'.$traza, explode(',', (string) $fila->tags));
        }
        $this->assertSame($traza, Activity::query()->where('event', BatteryFact::ContactsImported->value)->sole()->trace_id);
    }

    public function test_la_base_rechaza_editar_borrar_y_vaciar_las_cadenas(): void
    {
        $this->batterySave($this->auditedModel());
        app(ActivityRecorder::class)->record(BatteryFact::ContactsImported, null);

        foreach ([new Audit, new Activity] as $cadena) {
            $tabla = $cadena->getTable();
            $app = $cadena->getConnection();
            $evento = $app->table($tabla)->value('event');
            $this->assertNotNull($evento, "La cadena {$tabla} está vacía: no hay nada que la base pueda rechazar.");

            foreach (["UPDATE {$tabla} SET event = 'alterado'", "DELETE FROM {$tabla}", "TRUNCATE TABLE {$tabla}"] as $sql) {
                try {
                    $app->unprepared($sql);
                    $this->fail("La base dejó pasar: {$sql}");
                } catch (QueryException) {
                    $this->assertSame($evento, $app->table($tabla)->value('event'));
                }
            }
        }
    }

    public function test_una_fila_alterada_hace_fallar_la_verificacion_y_la_nombra(): void
    {
        $this->threeLinksPerChain();

        foreach ([['audits:verify', new Audit, 'el registro de auditoría'], ['activity:verify', new Activity, 'la actividad']] as [$comando, $cadena, $nombre]) {
            $segunda = $cadena->newQuery()->orderBy('id')->skip(1)->firstOrFail();
            $this->unprotected($cadena, fn (Builder $tabla) => $tabla->where('id', $segunda->getKey())->update(['user_agent' => 'alterado']));

            [$codigo, $salida] = $this->verify($comando);

            $this->assertNotSame(0, $codigo, "{$comando} dio por buena una cadena con una fila alterada.");
            $this->assertStringContainsString("Cadena rota en {$nombre} {$segunda->getKey()}.", $salida);
        }
    }

    public function test_con_la_cola_borrada_la_verificacion_avisa_de_la_cabeza_perdida(): void
    {
        $this->threeLinksPerChain();

        foreach ([['audits:verify', new Audit, 'el registro'], ['activity:verify', new Activity, 'la actividad']] as [$comando, $cadena, $nombre]) {
            $this->assertSame(0, $this->verify($comando)[0]);
            $ultima = $cadena->newQuery()->orderByDesc('id')->firstOrFail();
            $this->unprotected($cadena, fn (Builder $tabla) => $tabla->where('id', $ultima->getKey())->delete());

            [$codigo, $salida] = $this->verify($comando);

            $this->assertNotSame(0, $codigo, "{$comando} no echó de menos la cola borrada.");
            $this->assertStringContainsString("Falta o cambió {$nombre} {$ultima->getKey()}, cabeza de la cadena el", $salida);
        }
    }

    /**
     * La receta del hash, contra valores literales: una fila fija se guarda en
     * las tablas de este sistema, se lee de vuelta y tiene que dar su hash.
     */
    public function test_una_fila_fija_guardada_y_releida_da_su_hash_literal(): void
    {
        /** @var array{llave: string, zona_de_la_app: string, audits: list<array{fila: array<string, mixed>, hash: string}>, activity_log: list<array{fila: array<string, mixed>, hash: string}>} $vectores */
        $vectores = json_decode((string) file_get_contents(__DIR__.'/vectores-de-hash.json'), true, flags: JSON_THROW_ON_ERROR);
        config(['activity.chain.key' => $vectores['llave'], 'app.timezone' => $vectores['zona_de_la_app']]);
        date_default_timezone_set($vectores['zona_de_la_app']);

        foreach ($vectores['audits'] as ['fila' => $fila]) {
            (new Audit)->setRawAttributes($fila)->save();
        }
        foreach ($vectores['activity_log'] as ['fila' => $fila]) {
            // El vector trae la fecha como la devuelve Postgres: se guarda como la guarda este motor.
            $fila['occurred_at'] = app(Engine::class)->instantToStorage(CarbonImmutable::parse($fila['occurred_at']));
            (new Activity)->setRawAttributes($fila)->save();
        }

        foreach ([[new Audit, 'audits'], [new Activity, 'activity_log']] as [$cadena, $nombre]) {
            $leidas = $cadena->newQuery()->orderBy('id')->get();

            $this->assertSame(array_column($vectores[$nombre], 'hash'), $leidas->pluck('hash')->all(), "Las filas fijas de {$nombre} no dan su hash literal.");
            foreach ($leidas as $leida) {
                $this->assertSame($leida->hash, $leida->computeHash($leida->previous_hash));
            }
        }
    }

    /**
     * Corre algo dentro de una petición del grupo `web` y devuelve la traza
     * que se le abrió y su canal: el que le dé el mapa del sistema a su ruta,
     * o `web`.
     *
     * @return array{string, string}
     */
    private function inWebRequest(Closure $hace): array
    {
        Route::middleware('web')->post('/_bateria/peticion', function () use ($hace): array {
            $hace();

            return ['traza' => (string) Trace::current(), 'canal' => Channel::current()];
        });

        ['traza' => $traza, 'canal' => $canal] = $this->post('/_bateria/peticion')->assertOk()->json();
        $this->assertTrue(Str::isUuid((string) $traza), 'La petición no abrió una traza: el grupo web no pasa por AssignTrace.');

        return [(string) $traza, (string) $canal];
    }

    private function batterySave(Model $modelo): Model
    {
        $modelo->save();
        $this->batteryRows[] = $modelo;

        return $modelo;
    }

    /** Tres auditorías del modelo declarado y tres hechos. */
    private function threeLinksPerChain(): void
    {
        $modelo = $this->batterySave($this->auditedModel());
        $modelo->update($this->auditedChange());
        $modelo->delete();

        foreach ([1, 2, 3] as $_) {
            app(ActivityRecorder::class)->record(BatteryFact::ContactsImported, null);
        }
    }

    /** @return Collection<int, Audit> */
    private function auditsOf(Model $modelo): Collection
    {
        return Audit::query()
            ->where('auditable_type', $modelo->getMorphClass())
            ->where('auditable_id', (string) $modelo->getKey())
            ->orderBy('id')
            ->get();
    }

    /** Cada fila de la cadena lleva el hash de la anterior, y la primera, ninguno. */
    private function assertChained(Model $cadena): void
    {
        $previo = null;

        foreach ($cadena->newQuery()->orderBy('id')->get() as $fila) {
            $this->assertNotNull($fila->hash);
            $this->assertSame($previo, $fila->previous_hash, "La fila {$fila->getKey()} de {$cadena->getTable()} no enlaza con la anterior.");
            $previo = $fila->hash;
        }
    }

    /** @return array{int, string} el código de salida y lo que dijo */
    private function verify(string $comando): array
    {
        return [Artisan::call($comando), Artisan::output()];
    }

    private static function hasTrash(Model $modelo): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($modelo), true);
    }

    /**
     * La conexión de la cuenta que migra. Es la que quita la protección y
     * vacía las cadenas, así que tiene que entrar a la base donde viven las
     * dos, en el mismo servidor. La regla vigente en MySQL y en MariaDB: esa
     * cuenta y la de la app son dos, también en local. Se comprueba en cada
     * uso, no solo al abrir.
     */
    private function batteryOwner(): Connection
    {
        $duena = DB::connection($this->ownerConnection() ?? $this->batterySuite);
        $donde = fn (Connection $conexion): array => [$conexion->getConfig('host'), $conexion->getConfig('port'), $conexion->getConfig('unix_socket'), $conexion->getDatabaseName()];

        foreach ([new Audit, new Activity] as $cadena) {
            $app = $cadena->getConnection();

            if ($donde($duena) != $donde($app)) {
                $this->fail("La conexión de ownerConnection() no entra a la base donde vive {$cadena->getTable()}: la batería pide las dos cadenas en una misma base, y la cuenta que migra esa base.");
            }
            // MariaDB es de la familia, con el driver `mysql` o con el `mariadb`.
            if (in_array($app->getDriverName(), ['mysql', 'mariadb'], true) && $duena->getConfig('username') === $app->getConfig('username')) {
                $this->fail('En MySQL y en MariaDB la batería pide dos cuentas, la de la app y la que migra: si tu suite entra con la de la app, declara la otra en ownerConnection(); si entra con la que migra, declara la de la app en appConnection().');
            }
            $this->assertBatteryDatabase($app);
        }
        $this->assertBatteryDatabase($duena);

        return $duena;
    }

    /**
     * El entorno `testing` puede apuntar a cualquier base: la batería solo
     * toca la que el sistema declaró. Se le pregunta al servidor, por la
     * sesión que escribe: la configuración dice a cuál se pidió entrar.
     */
    private function assertBatteryDatabase(Connection $conexion): void
    {
        $declarada = $this->batteryDatabase();
        $entro = $conexion->scalar($conexion->getDriverName() === 'pgsql' ? 'select current_database()' : 'select database()', [], false);

        if ($entro !== $declarada) {
            $this->fail("La batería vacía audits y activity_log, y solo corre contra la base que declara batteryDatabase(): esperaba «{$declarada}» y la conexión «{$conexion->getName()}» entró a «{$entro}».");
        }
    }

    /** Lo que haría quien tiene la cuenta dueña: quitar la protección, tocar la tabla y volver a ponerla. */
    private function unprotected(Model $cadena, Closure $hace): void
    {
        $motor = app(Engine::class);
        $duena = $this->batteryOwner();
        $tabla = $cadena->getTable();

        $motor->unprotect($duena, $tabla);
        try {
            $hace($duena->table($tabla));
        } finally {
            $motor->protect($duena, $tabla, $cadena::PROTECTION_MESSAGE);
        }
    }

    private function emptyTheChains(): void
    {
        foreach ([new Audit, new Activity] as $cadena) {
            if ($this->batteryOwner()->table($cadena->getTable())->exists()) {
                $this->unprotected($cadena, fn (Builder $tabla) => $tabla->delete());
            }
        }
    }
}
