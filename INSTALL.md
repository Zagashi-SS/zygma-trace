# Instalar ZygmaTrace

Una sola guía para Postgres y MySQL. Lo que es de un solo motor va dentro de su
paso, bajo un apartado «En Postgres» o «En MySQL»: haz el de tu motor y salta el
otro.

Esta guía se ejecuta. Antes de cada versión, cada bloque `bash` corre tal cual
y en este orden sobre un sistema recién creado, en los dos motores, y cada paso
se comprueba al terminar. Un paso que sobra o que falta pone esa prueba en rojo.
Ese sistema es un boilerplate de Laravel con sus módulos en `app/Modules`: donde
la guía dice «el boilerplate», o nombra una ruta como
`app/Modules/Access/Models/User.php`, en tu sistema va lo que haga sus veces.

**Requisitos:** PHP 8.5 y Laravel 13, sobre Postgres 16 o posterior, o MySQL
8.4. `owen-it/laravel-auditing` 14, que Composer trae con el paquete. Un worker
de cola y el cron de `schedule:run`.

**Para qué sistema es.** Para uno nuevo, sin auditoría que conservar. Si tu
tabla `audits` ya tiene filas que importan, lee antes
[Si `audits` ya tiene filas](#si-audits-ya-tiene-filas): esta guía la borra en
el paso 4.

## Lo que pones tú

Los comandos leen estas variables de tu terminal. Expórtalas antes de empezar,
con tus valores y sin comillas ni barras invertidas dentro de ellos. Un bloque que no encuentra la
suya se detiene sin hacer nada: por eso cada una aparece como `${VARIABLE:?}`.

| Variable                                   | Qué es                                                                                                                                                                                                  |
| ------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `TRAZA_MIGRA_USUARIO`, `TRAZA_MIGRA_CLAVE` | La cuenta con la que tu sistema entra hoy a la base. Es dueña de sus tablas y se queda como la cuenta que migra                                                                                         |
| `TRAZA_APP_USUARIO`, `TRAZA_APP_CLAVE`     | Una cuenta nueva, que todavía no existe. Con ella entrará la app, y no podrá alterar el registro                                                                                                        |
| `TRAZA_ADMIN_USUARIO`, `TRAZA_ADMIN_CLAVE` | La cuenta que administra el servidor de base de datos. Crea la cuenta de la app y le da sus permisos                                                                                                    |
| `TRAZA_ANCLA`                              | Un correo que se lee fuera de este servidor. Recibe la cabeza de cada cadena                                                                                                                            |
| `TRAZA_PROXIES`                            | Las direcciones de tus proxies o balanceadores, separadas por coma                                                                                                                                      |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`        | Los mismos de tu `.env`                                                                                                                                                                                 |
| `TRAZA_BASE_DE_PRUEBAS`                    | La base contra la que corre tu suite de pruebas: la que fija tu `phpunit.xml` o tu `.env.testing`. Ya existe y **no es la del sistema**: la batería del paso 12 borra de ella `audits` y `activity_log` |

## 1. Composer

Agrega el repositorio del paquete y pídelo:

```bash
composer config repositories.zygma_trace vcs https://github.com/Zagashi-SS/zygma-trace
composer require zygma/trace
```

Sin versión, Composer toma la más reciente que esté etiquetada y deja su
restricción en tu `composer.json`.

El repositorio es privado: Composer necesita una credencial de GitHub que lo
pueda leer. Con esa URL es un token con lectura de «Contents» sobre el
repositorio, en la variable `COMPOSER_AUTH` o guardado con
`composer config --global github-oauth.github.com`. Si tu servidor ya entra a
GitHub con una llave SSH, declara el repositorio de tipo `git` y con
`git@github.com:Zagashi-SS/zygma-trace.git`, en lugar de `vcs` y esa URL: Composer
lo clona con la llave, sin token.

Laravel descubre el provider solo. Desde este paso existe `config('activity')`
con los valores por defecto del paquete, y el registro nace apagado.

## 2. Publicar la configuración

```bash
php artisan vendor:publish --tag=activity-config
```

Deja `config/activity.php` en el sistema. Lo que ese archivo no defina lo sigue
dando el paquete.

## 3. Decirle a owen-it que use las piezas del paquete

La auditoría la guarda owen-it. El paquete le da el modelo que encadena cada
registro y el resolvedor que le pone canal y traza. En `config/audit.php` quedan
tres claves:

| Clave            | Valor                                                  | Sin ella                                                   |
| ---------------- | ------------------------------------------------------ | ---------------------------------------------------------- |
| `implementation` | `Zygma\Trace\Models\Audit::class`              | Los registros no se encadenan                              |
| `resolvers.tags` | `Zygma\Trace\Support\AuditTagsResolver::class` | Los registros salen sin canal ni traza                     |
| `console`        | `true`                                                 | No se audita lo que cambia un comando, un seeder ni un job |

```bash
test -f config/audit.php || php artisan vendor:publish --provider='OwenIt\Auditing\AuditingServiceProvider' --tag=config
sed -i -E \
    -e 's|(.implementation. => ).*|\1\\Zygma\\Trace\\Models\\Audit::class,|' \
    -e 's|(.console. => ).*|\1true,|' \
    -e '/.resolvers. => \[/a\        "tags" => \\Zygma\\Trace\\Support\\AuditTagsResolver::class,' \
    config/audit.php
```

El comando sirve para un `config/audit.php` como lo publica owen-it. Si el tuyo
ya cambió, deja las tres claves a mano.

## 4. Quitar la tabla `audits` que ya traía el sistema

La migración del paquete crea `audits` con las columnas de la cadena y sus
disparadores, pero no toca una tabla que ya existe: un sistema que ya la tenía
conserva la suya. Quien ya usaba owen-it la trae sin `hash` y sin protección; el
boilerplate, por ejemplo. En un sistema nuevo se quita, para que la cree el
paquete: la tabla, la anotación de que su migración corrió y la migración.

```bash
php artisan tinker --execute '
    Illuminate\Support\Facades\Schema::dropIfExists("audits");
    Illuminate\Support\Facades\Schema::hasTable("migrations")
        && Illuminate\Support\Facades\DB::table("migrations")->where("migration", "like", "%_create_audits_table")->delete();
'
find app database -name '*_create_audits_table.php' -delete
```

Si tu sistema no traía esa tabla, este paso no cambia nada.

## 5. La llave de la cadena y el ancla

```bash
printf '\nAUDIT_CHAIN_KEY=%s\nAUDIT_HEADS_TO=%s\n' "$(php -r 'echo bin2hex(random_bytes(32));')" "${TRAZA_ANCLA:?}" >> .env
```

Con la llave se firma cada eslabón. Vive en el entorno, nunca en la base, y **no
cambia nunca**: si cambia o se pierde, lo ya guardado deja de verificar. Guarda
una copia fuera del servidor.

El ancla es el correo al que `chains:send-heads` manda la cabeza de cada cadena.
Así hay una copia fuera del servidor, que quien altere la base no puede tocar.

## 6. Migrar

Todavía con la cuenta de siempre, que es la dueña de las tablas. El paquete trae
las migraciones de tu motor y Laravel las corre junto con las tuyas. Crean
`audits` y `activity_log`, y en MySQL también `activity_chain_locks` y
`activity_rejections`.

### En MySQL

Con el binlog encendido, MySQL solo deja crear disparadores a una cuenta con
`SUPER` (error 1419), y la migración del paquete se detiene antes de crear una
tabla que quedaría sin protección. Antes de migrar, quien administra el servidor
lo permite:

```bash
mysql --host="${DB_HOST:?}" --port="${DB_PORT:?}" --user="${TRAZA_ADMIN_USUARIO:?}" --password="${TRAZA_ADMIN_CLAVE:?}" \
    --execute='SET PERSIST log_bin_trust_function_creators = 1'
```

Con el binlog apagado no hace falta, y tampoco estorba.

### En los dos motores

```bash
php artisan migrate
```

## 7. Dos cuentas en la base

Quien puede alterar una tabla puede borrar su rastro. Por eso la app entra con
una cuenta que solo lee e inserta en `audits` y `activity_log`, y las
migraciones corren con otra, la dueña. Hasta aquí tu sistema tenía una sola, la
dueña: se queda para migrar, y la app recibe una nueva.

### En Postgres

La cuenta de la app no es dueña de las tablas ni miembro del rol dueño. Los
permisos por defecto cubren las tablas que la cuenta que migra cree después. Si
una de ellas es una cadena propia de tu sistema, quítale a la app `UPDATE` y
`DELETE` con otro `REVOKE`, como aquí a `audits` y `activity_log`.

```bash
PGPASSWORD="${TRAZA_ADMIN_CLAVE:?}" psql --host="${DB_HOST:?}" --port="${DB_PORT:?}" --username="${TRAZA_ADMIN_USUARIO:?}" \
    --dbname="${DB_DATABASE:?}" --set=ON_ERROR_STOP=1 <<SQL
CREATE ROLE ${TRAZA_APP_USUARIO:?} LOGIN PASSWORD '${TRAZA_APP_CLAVE:?}';
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO ${TRAZA_APP_USUARIO:?};
REVOKE UPDATE, DELETE ON audits, activity_log FROM ${TRAZA_APP_USUARIO:?};
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO ${TRAZA_APP_USUARIO:?};
ALTER DEFAULT PRIVILEGES FOR ROLE ${TRAZA_MIGRA_USUARIO:?} IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO ${TRAZA_APP_USUARIO:?};
ALTER DEFAULT PRIVILEGES FOR ROLE ${TRAZA_MIGRA_USUARIO:?} IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO ${TRAZA_APP_USUARIO:?};
SQL
```

### En MySQL

Los permisos de la app van tabla por tabla, nunca sobre la base entera: MySQL
suma los niveles, y con `ALL` sobre la base la app llegaría a alterar el
registro aunque su tabla diga otra cosa. Tampoco lleva roles. Primero la cuenta:

```bash
mysql --host="${DB_HOST:?}" --port="${DB_PORT:?}" --user="${TRAZA_ADMIN_USUARIO:?}" --password="${TRAZA_ADMIN_CLAVE:?}" <<SQL
CREATE USER '${TRAZA_APP_USUARIO:?}'@'%' IDENTIFIED BY '${TRAZA_APP_CLAVE:?}';
SQL
```

Y después sus permisos. En `audits` y `activity_log` solo lee e inserta. En
`activity_chain_locks` lee y actualiza, que es lo que pide tomar el candado de
su cadena. En `activity_rejections` nada. En las demás tablas, lo de siempre.

```bash
entrar=(mysql --host="${DB_HOST:?}" --port="${DB_PORT:?}" --user="${TRAZA_ADMIN_USUARIO:?}" --password="${TRAZA_ADMIN_CLAVE:?}" "${DB_DATABASE:?}")
"${entrar[@]}" --skip-column-names --execute='SHOW TABLES' | while read -r tabla; do
    case "$tabla" in
        audits | activity_log) permisos='SELECT, INSERT' ;;
        activity_chain_locks) permisos='SELECT, UPDATE' ;;
        activity_rejections) continue ;;
        *) permisos='SELECT, INSERT, UPDATE, DELETE' ;;
    esac
    echo "GRANT ${permisos} ON \`${tabla}\` TO '${TRAZA_APP_USUARIO:?}'@'%';"
done | "${entrar[@]}"
```

**Repite este último bloque después de cada migración que cree una tabla**: la
app no puede leer una tabla nueva hasta que recibe sus permisos. Si tu sistema
tiene una cadena propia, pon antes su tabla junto a `audits` y `activity_log`:
sin eso recibe los permisos de una tabla cualquiera, y el diagnóstico falla.

### En los dos motores

La app pasa a entrar con su cuenta, y la que migra queda en dos variables
nuevas:

```bash
: "${TRAZA_APP_USUARIO:?}" "${TRAZA_APP_CLAVE:?}" "${TRAZA_MIGRA_USUARIO:?}" "${TRAZA_MIGRA_CLAVE:?}" &&
    sed -i -E '/^DB_(USERNAME|PASSWORD)=/d' .env &&
    cat >> .env <<ENV

DB_USERNAME='${TRAZA_APP_USUARIO:?}'
DB_PASSWORD='${TRAZA_APP_CLAVE:?}'
DB_MIGRA_USERNAME='${TRAZA_MIGRA_USUARIO:?}'
DB_MIGRA_PASSWORD='${TRAZA_MIGRA_CLAVE:?}'
ENV
```

Las comillas simples hacen que cada valor llegue a Laravel tal cual: sin ellas,
un `#` corta la contraseña y un espacio deja el `.env` sin poder leerse.

Y `config/database.php` gana la conexión `migra`: la principal, con las
credenciales de la cuenta que migra.

```bash
sed -i '0,/^return \[/s//$database = [/' config/database.php
cat >> config/database.php <<'PHP'

/*
 * La cuenta que migra: la conexión principal con otras credenciales.
 * Se usa con `php artisan migrate --database=migra`.
 */
$database['connections']['migra'] = [
    ...$database['connections'][$database['default']],
    'username' => env('DB_MIGRA_USERNAME'),
    'password' => env('DB_MIGRA_PASSWORD'),
];

return $database;
PHP
```

Desde ahora las migraciones corren con `php artisan migrate --database=migra`.
Si tu sistema guarda la config en caché, rehazla con `php artisan config:cache`.

**Si las credenciales no viven en el `.env`, cámbialas donde viven.** En un
contenedor suelen ser variables de entorno de verdad, y esas le ganan al `.env`:
el bloque de arriba no cambiaría nada y la app seguiría entrando con la cuenta
dueña. En DDEV son las de `web_environment`, en `.ddev/config.yaml`: pon ahí las
cuatro y corre `ddev restart`. `php artisan db:show` dice con qué cuenta entra
la app; tiene que ser la nueva.

**Lo que necesita más permisos que la app usa la conexión `migra`.** Un volcado
de la base es el caso común: con la cuenta de la app, `mysqldump` no puede tomar
sus candados ni ver los disparadores. Si tu sistema hace respaldos, apúntalos a
`migra`.

**Dónde quedan las credenciales de la cuenta que migra.** Al terminar este paso,
`DB_MIGRA_USERNAME` y `DB_MIGRA_PASSWORD` están en el mismo `.env`, o en el
mismo entorno, que las de la app, y la conexión `migra` las lee: la app en
ejecución las tiene a la mano. Lo que se pierde con eso: quien tome la app, sea
ejecutando código en ella o leyendo su `.env`, puede entrar a la base como dueña
y alterar las tablas del registro: quitar los disparadores, cambiar filas o
borrarlas. Las dos cuentas siguen deteniendo un descuido y una inyección de SQL
por la conexión de la app, y nada más. La alternativa es que esas dos variables
existan solo en el entorno del proceso que despliega, que es quien migra y quien
corre el diagnóstico del paso 11: ahí se definen y ahí corren
`php artisan migrate --database=migra` y
`php artisan activity:doctor --owner=migra`. El `.env` del servidor no las
lleva, y en la app en ejecución la conexión `migra` sigue declarada pero no
tiene con qué entrar. Eso solo se sostiene si la caché de configuración no se
las lleva: `php artisan config:cache` guarda en `bootstrap/cache/config.php` lo
que valían las variables en el proceso que lo corrió, y ese archivo lo lee la
app. Con caché, el despliegue la quita con `php artisan config:clear`, migra y
corre el diagnóstico, y la construye al final, en un entorno que ya no tiene
esas dos variables. Un respaldo que use `migra` las recibe igual, en el entorno
de su propio proceso. Esta guía las deja junto a las de la app; cuál de
las dos formas es la regla está por decidirse.

## 8. Acotar los proxies de confianza

```bash
: "${TRAZA_PROXIES:?}" &&
    sed -i -E '/^TRUSTED_PROXIES=/d' .env &&
    printf '\nTRUSTED_PROXIES=%s\n' "${TRAZA_PROXIES:?}" >> .env
```

La IP de cada auditoría y de cada hecho, y su ubicación, salen de cabeceras que
solo se creen si la petición llegó por un proxy de confianza. Con `*` se le cree
a cualquiera, o sea al cliente, que puede mandar esas cabeceras.

El boilerplate lee la lista de `TRUSTED_PROXIES` y nace con `*`. En otro
sistema, es lo que recibe `trustProxies(at: …)` en `bootstrap/app.php`.

## 9. La cola

Los hechos se escriben por la cola. Con el driver `sync` se escriben dentro de
la petición, y si fallan la tumban. `QUEUE_CONNECTION` apunta a una conexión con
worker (`database`, `redis`), y el worker está corriendo. El boilerplate ya
viene con `database`.

## 10. Programar la verificación y mandar el ancla

```bash
cat >> routes/console.php <<'PHP'

\Illuminate\Support\Facades\Schedule::command('audits:verify')->dailyAt('03:10');
\Illuminate\Support\Facades\Schedule::command('activity:verify')->dailyAt('03:20');
\Illuminate\Support\Facades\Schedule::command('chains:send-heads')->dailyAt('03:30');
PHP
php artisan audits:verify
php artisan activity:verify
php artisan chains:send-heads
```

Los dos primeros recorren su cadena y delatan la fila alterada y la cola
borrada; el tercero manda las cabezas al ancla. Los tres corren con la cuenta de
la app. Una cadena con filas que lleva más de 48 horas sin verificarse es una
falla del diagnóstico.

Cada verificación guarda la cabeza que dio por buena en `chain-heads/`, en el
disco `local`. Esa carpeta se conserva entre despliegues: sin ella, la siguiente
pasada no sabe qué cabeza echar de menos.

## 11. Diagnóstico

El doctor revisa lo que una prueba no ve y dice cómo arreglar cada cosa. Tiene
que terminar en «Sin fallas.». En `production` cualquier falla da un código de
salida distinto de cero; fuera de ahí las fallas salen como avisos.

### En Postgres

```bash
php artisan activity:doctor
```

### En MySQL

La cuenta de la app no puede ver los disparadores de sus tablas. `--owner` le
dice al doctor con qué conexión leerlos:

```bash
php artisan activity:doctor --owner=migra
```

## 12. La batería de aceptación

El paquete trae sus pruebas de aceptación para que corran en tu sistema, con un
modelo tuyo y en tu base de pruebas. Comprueban lo que el doctor no ve: que
crear, editar, borrar y restaurar dejan su registro encadenado, que un cambio
cuya auditoría falla no queda, que los accesos se anotan, que la base rechaza
alterar el registro y que las verificaciones delatan una fila tocada.

**La batería borra todo lo que haya en `audits` y en `activity_log` de la base
contra la que corre.** Lo hace al empezar y al terminar cada prueba: la cuenta
que migra les quita la protección, las vacía y se la vuelve a poner. Corre
contra tu base de pruebas y **nunca contra una base con registros de verdad**:
los perderías sin remedio, y la cadena con ellos. Que el entorno `testing`
apunte a una base de pruebas, la batería no lo puede saber sola: por eso tu
prueba le declara el nombre de esa base, y la batería le pregunta al servidor a
cuál entró y se niega a empezar contra una que se llame distinto. `TRAZA_BASE_DE_PRUEBAS`
es ese nombre: queda escrito en la prueba, y los comandos de este paso que
tocan una base no corren si es la del sistema.

Primero, un modelo auditado con los traits del paquete: `SavesWithItsAudit`, o
`SoftDeletesWithItsAudit` si tiene papelera, guardan el cambio y su auditoría en
una misma transacción. Un atributo secreto se declara con `SecretRedactor`, y a
`audits` llega como `[oculto]`. El comando lo hace en el modelo de usuarios del
boilerplate; en otro sistema, haz el cambio a mano en un modelo que owen-it ya
audite.

```bash
grep -q SoftDeletesWithItsAudit app/Modules/Access/Models/User.php || sed -i -E \
    -e 's/^(    use .*), SoftDeletes\b(.*;)$/\1\2\n    use \\Zygma\\Trace\\Models\\Concerns\\SoftDeletesWithItsAudit { delete as deleteWithItsAudit; }/' \
    -e 's/return parent::delete\(\);/return $this->deleteWithItsAudit();/' \
    -e '/^    protected \$hidden = \[/i\    protected $attributeModifiers = [\x27password\x27 => \\Zygma\\Trace\\Support\\SecretRedactor::class];\n' \
    app/Modules/Access/Models/User.php
```

Si el modelo ya lleva el trait, el comando no cambia nada: se puede repetir.

**Un método de la clase le gana al del trait.** Ese modelo define su propio
`delete()`: por eso el del trait entra con otro nombre y el del modelo lo llama.
Si un modelo tuyo define `save()` o `delete()` y no llama al del trait, el cambio
vuelve a quedar fuera de la transacción y nada lo avisa. La batería sí: «El
borrado quedó sin su auditoría».

Después, la prueba. Usa el `TestCase` de tu sistema y declara cuatro cosas: el
nombre de tu base de pruebas, una instancia válida y sin guardar del modelo, lo
que cambia la edición, y la conexión de la cuenta que migra, que es la del
paso 7.

```bash
: "${TRAZA_BASE_DE_PRUEBAS:?}" && cat > tests/Feature/TrazabilidadTest.php <<PHP
<?php

namespace Tests\Feature;

use App\Modules\Access\Models\User;
use Zygma\Trace\Testing\AcceptanceBattery;
use Illuminate\Database\Eloquent\Model;
use Tests\TestCase;

class TrazabilidadTest extends TestCase
{
    use AcceptanceBattery;

    protected function batteryDatabase(): string
    {
        return '${TRAZA_BASE_DE_PRUEBAS:?}';
    }

    protected function auditedModel(): Model
    {
        return User::factory()->make();
    }

    protected function auditedChange(): array
    {
        return ['username' => 'otro-nombre'];
    }

    protected function ownerConnection(): ?string
    {
        return 'migra';
    }
}
PHP
```

La clase no lleva `RefreshDatabase` ni `DatabaseTransactions`: dentro de una
transacción la batería se niega a empezar.

**`batteryDatabase()` lleva el nombre escrito, no leído de la configuración.**
La prueba se queda en tu sistema y va a correr cada vez que corra tu suite,
desde cualquier terminal. Una variable `DB_DATABASE` exportada, como la que pide
esta guía, le gana a `.env.testing` y al `<env>` de `phpunit.xml`, también con
`force`: con ella a la vista, tu suite entera apunta a la base del sistema. Solo
un `<server name="DB_DATABASE" … force="true"/>` en `phpunit.xml` le gana a la
variable, y es como lo fija el boilerplate. Con el nombre escrito, la batería
ve que entró a otra base y falla ahí, antes de quitar la protección y de borrar
una sola fila. Un método que devolviera `config('database.connections.…')` o
`env('DB_DATABASE')` diría siempre que sí: no lo escribas así.

La base de pruebas queda como la del sistema: migrada por la cuenta que migra,
y con la app entrando con su cuenta y sus permisos. Se migra como en el paso 6,
con la cuenta dueña y antes de que la app tenga permisos ahí:

```bash
[ "${TRAZA_BASE_DE_PRUEBAS:?}" != "${DB_DATABASE:?}" ] &&
    DB_DATABASE="${TRAZA_BASE_DE_PRUEBAS:?}" DB_USERNAME="${TRAZA_MIGRA_USUARIO:?}" DB_PASSWORD="${TRAZA_MIGRA_CLAVE:?}" \
        php artisan migrate
```

Ese `[ … ] &&` va también delante de los permisos: si `TRAZA_BASE_DE_PRUEBAS`
es la base del sistema, ninguno de los tres comandos hace nada, y el último
bloque del paso lo dice.

Si esa base ya traía la tabla `audits` de antes del paso 4, bórrala primero: la
migración del paquete no toca una tabla que ya existe.

### En Postgres

Los permisos del paso 7, ahora en la base de pruebas. La cuenta de la app ya
existe.

```bash
[ "${TRAZA_BASE_DE_PRUEBAS:?}" != "${DB_DATABASE:?}" ] &&
    PGPASSWORD="${TRAZA_ADMIN_CLAVE:?}" psql --host="${DB_HOST:?}" --port="${DB_PORT:?}" --username="${TRAZA_ADMIN_USUARIO:?}" \
        --dbname="${TRAZA_BASE_DE_PRUEBAS:?}" --set=ON_ERROR_STOP=1 <<SQL
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO ${TRAZA_APP_USUARIO:?};
REVOKE UPDATE, DELETE ON audits, activity_log FROM ${TRAZA_APP_USUARIO:?};
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO ${TRAZA_APP_USUARIO:?};
SQL
```

### En MySQL

Los permisos del paso 7, tabla por tabla, ahora en la base de pruebas. En MySQL
la batería pide las dos cuentas también aquí: con una sola no empieza.

```bash
[ "${TRAZA_BASE_DE_PRUEBAS:?}" != "${DB_DATABASE:?}" ] &&
    en_pruebas=(mysql --host="${DB_HOST:?}" --port="${DB_PORT:?}" --user="${TRAZA_ADMIN_USUARIO:?}" --password="${TRAZA_ADMIN_CLAVE:?}" "${TRAZA_BASE_DE_PRUEBAS:?}") &&
    "${en_pruebas[@]}" --skip-column-names --execute='SHOW TABLES' | while read -r tabla; do
    case "$tabla" in
        audits | activity_log) permisos='SELECT, INSERT' ;;
        activity_chain_locks) permisos='SELECT, UPDATE' ;;
        activity_rejections) continue ;;
        *) permisos='SELECT, INSERT, UPDATE, DELETE' ;;
    esac
    echo "GRANT ${permisos} ON \`${tabla}\` TO '${TRAZA_APP_USUARIO:?}'@'%';"
done | "${en_pruebas[@]}"
```

### En los dos motores

Repite el bloque de permisos de tu motor cada vez que la base de pruebas se
vuelva a migrar. Y corre la batería:

```bash
if [ "${TRAZA_BASE_DE_PRUEBAS:?}" = "${DB_DATABASE:?}" ]; then
    echo 'TRAZA_BASE_DE_PRUEBAS es la base del sistema: la batería borraría su registro.' >&2
else
    DB_DATABASE="${TRAZA_BASE_DE_PRUEBAS:?}" php artisan test tests/Feature/TrazabilidadTest.php
fi
```

Tienen que pasar todas sus pruebas, sin ninguna saltada. `DB_DATABASE` va por
delante para que corra contra la base que nombraste aunque tu `phpunit.xml` no
fije ninguna. Si fija otra con `<server>`, gana la suya y la batería se niega.
Con un modelo sin papelera se saltan el borrado definitivo y la restauración, y con uno
sin atributo secreto, la prueba del secreto.

## Después de instalar

Lo que sigue no lo hace un comando: se escribe en el código de tu sistema.

- **Los demás modelos auditados.** El paso 12 deja uno. Cada modelo que owen-it
  audita usa `Models\Concerns\SavesWithItsAudit`, o `SoftDeletesWithItsAudit`
  si tiene papelera: el cambio y su auditoría van en la misma transacción, y si
  la auditoría falla el cambio no queda. Un atributo secreto se declara en
  `$attributeModifiers` con `Support\SecretRedactor`, y a `audits` llega como
  `[oculto]`. Un modelo que define su propio `save()` o `delete()` tiene que
  llamar al del trait, como en el paso 12 (DTR-36).
- **Lo propio de cada módulo.** Desde su provider, cada módulo registra sus
  tipos de hecho con `ActivityCatalog::kinds()` y, si tiene una cadena propia,
  su modelo con `ChainRegistry::register()`. La tabla de esa cadena recibe los
  permisos de una tabla encadenada, como dice el paso 7 para cada motor.
- **Encender el registro de actividad.** La auditoría de los modelos corre desde
  el paso 6. Los accesos y los hechos nacen apagados, porque guardan IP y
  ubicación: se encienden con `ACTIVITY_LOG_ENABLED=true` cuando el aviso de
  privacidad del sistema declara lo que registran.

## Si `audits` ya tiene filas

Es otro trabajo y esta guía no lo resuelve. El paso 4 borra la tabla: con filas
que importan, no lo corras. Lo que esa migración tiene que dejar lo dice el
doctor, columna por columna: `previous_hash` y `hash`, los tipos de las columnas
que entran al hash, y los disparadores, que crea `Engine::protect()`. Las filas
anteriores no tienen eslabón, así que la cadena empieza donde tú decidas, y esa
decisión es tuya.

## Límites conocidos

- **En MySQL, lo que rechaza el permiso no queda anotado.** Un `UPDATE` o un
  `DELETE` de la app sobre el registro falla, pero no deja rastro del intento.
  El doctor lo dice como límite.
- **En MySQL, con GTID encendido el doctor falla en `production`**: los
  disparadores no pueden anotar lo que rechazan. Muchos MySQL administrados lo
  traen encendido.
- **La conexión `migra` deja las credenciales de la cuenta que migra en el
  entorno de la app.** Las dos cuentas protegen de un descuido y de una
  inyección de SQL por la conexión de la app, no de quien ya ejecuta código en
  el servidor. Qué se pierde y cuál es la alternativa lo dice el final del
  paso 7.
- **En MySQL, un respaldo hecho con la cuenta de la app no sirve**: no puede
  volcar, y sin los disparadores una restauración dejaría el registro sin
  protección. Corre con la conexión `migra`. Falta medirlo y que el diagnóstico
  lo revise (DTR-31).
- **Un bloque de cuentas del paso 7 que falla a la mitad no se puede repetir
  tal cual**: la cuenta de la app ya quedó creada, y la segunda vez el bloque se
  detiene ahí. Bórrala antes de repetirlo (DTR-33).
- **La batería reconoce su base de pruebas por el nombre.** Una base que se
  llame igual en otro servidor pasa su guarda: `DB_HOST` y `DB_PORT` exportadas
  llevan tu suite a otro servidor igual que `DB_DATABASE` a otra base. Y si en
  el paso 12 nombras como base de pruebas la del sistema, la prueba queda
  declarando esa: no lo hagas (DTR-38).
- **Con dos cuentas, las pruebas de tu sistema que usan `RefreshDatabase` dejan
  de correr**: borran y crean las tablas de la base de pruebas, y la cuenta de
  la app no puede. Corren con la cuenta que migra, y la batería aparte, con la
  de la app (DTR-35).
- El SQL del paquete no respeta el prefijo de tablas de la conexión (DTR-24).
- `activity:verify` se detiene sin nombrar la fila si un hecho trae un tipo que
  ningún módulo registra, por ejemplo uno retirado (DTR-25).
- El borrado de un modelo sin papelera no lleva el tag `borrado:definitivo`
  (DTR-26).
- **En MySQL, el doctor no ve dos casos de permisos**: un `UPDATE` dado por
  columna sobre el registro, que el disparador rechaza igual, y que a la cuenta
  de la app le falte `UPDATE` sobre `activity_chain_locks`, sin el que ningún
  alta entra (DTR-29).
- **En MySQL, tres comportamientos están leídos en su documentación y no
  medidos**: que una cuenta con `ALL` sobre la base conserva sus permisos sobre
  el registro aunque se le quiten tabla por tabla; que quien espera el candado
  de la cadena más que `innodb_lock_wait_timeout`, 50 s de fábrica, recibe un
  error; y que el binlog viene encendido de fábrica (DTR-22).
