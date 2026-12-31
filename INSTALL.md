# Instalar ZygmaTrace

Una sola guía para Postgres, MySQL y MariaDB. Lo que es de un solo motor va
dentro de su paso, bajo un apartado con su nombre: haz el de tu motor y salta
los otros. En MariaDB haz los de MySQL, salvo en el paso que traiga el suyo, y
lee [En MariaDB](#en-mariadb) antes del paso 1.

Esta guía se ejecuta. Antes de cada versión, cada bloque `bash` corre tal cual
y en este orden sobre un sistema recién creado, en Postgres 16, en MySQL 8.4 y
en MariaDB 11.4, y cada paso se comprueba al terminar. Un paso que sobra o que falta pone esa prueba en rojo.
Ese sistema es un boilerplate de Laravel con sus módulos en `app/Modules`: donde
la guía dice «el boilerplate», o nombra una ruta como
`app/Modules/Access/Models/User.php`, en tu sistema va lo que haga sus veces.

**Requisitos:** PHP 8.5 y Laravel 13, sobre Postgres 16 o posterior, MySQL 8.4
o MariaDB 10.11, 11.4 u 11.8. `owen-it/laravel-auditing` 14, que Composer trae
con el paquete. Un worker de cola y el cron de `schedule:run`.

**Para qué sistema es.** Para uno sin auditoría que conservar. El paso 1 lo
revisa. Si tu tabla `audits` ya tiene filas que importan, lee antes
[Si `audits` ya tiene filas](#si-audits-ya-tiene-filas): el paso 4 se niega a
borrarla mientras las tenga.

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

## En MariaDB

MariaDB 10.11, 11.4 y 11.8 usan la misma pieza del paquete que MySQL y las
mismas migraciones, con el driver `mysql` de Laravel, que es el que trae un
sistema que nació en MySQL, o con el driver `mariadb`: las tablas salen iguales
con los dos. La guía se ejecuta en la 11.4. En las tres versiones, lo que dice
esta sección está medido con las pruebas del paquete y contra un servidor
configurado como uno de producción: el binlog apagado, `utf8mb4_general_ci` y la
zona fija en `+00:00`.

**Antes de empezar, en la 11.8, apaga `innodb_snapshot_isolation`.** La 10.11 y
la 11.4 lo traen apagado; la 11.8, encendido, y así el diagnóstico del paso 11
da una falla. Quien administra el servidor pone
`innodb_snapshot_isolation = OFF` en la sección `[mariadbd]` de su archivo de
opciones, que es lo que sobrevive a un reinicio. Para no reiniciar, lo pone
además con `SET GLOBAL innodb_snapshot_isolation = OFF`, que vale para las
sesiones que se abran después. Tampoco lo debe encender la conexión de la app.
En DDEV el archivo es uno `.cnf` tuyo en `.ddev/mysql/`, con la sección y esa
línea, y lo lee en el siguiente `ddev restart` (medido).

Encendido, un alta dentro de una transacción de negocio falla con el error 1020
si otra sesión encadenó después de que esa transacción empezó a leer. Con dos
procesos de 500 altas cada uno, dentro de una transacción, se perdieron entre 68
y 499 de las 1000, según la máquina; sueltas, pasaron todas. La cadena queda
íntegra, pero la operación de negocio se revierte.

**El cliente se llama `mariadb`** y el de los respaldos, `mariadb-dump`. Las
imágenes oficiales de la 10.11 traen también `mysql` y `mysqldump`; las de la
11.4 y la 11.8, no (medido). Si en tu terminal no están, cambia `mysql` por
`mariadb` en los bloques de los pasos 7 y 12.

**No hay GTID al estilo de MySQL.** Con el binlog encendido, MariaDB pone su
propio GTID a cada transacción, sin `enforce_gtid_consistency`, y los
disparadores anotan igual cada intento que rechazan. Lo que esta guía dice de
GTID no aplica, tampoco su límite, y el diagnóstico no habla de GTID.

**Las cuentas, en el paso 7.** Los permisos van igual, tabla por tabla, con
tres diferencias medidas:

- Tomar la fila de candado con `FOR UPDATE` pide solo `SELECT` sobre
  `activity_chain_locks`. El bloque le da también `UPDATE`, y no estorba: el
  disparador de esa tabla impide cambiar la fila.
- MariaDB tiene `PUBLIC`: lo que se le da vale para toda cuenta y no aparece
  entre los permisos de ninguna. Un rol dado a `PUBLIC` vale igual, sin
  `SET ROLE`. No le des nada sobre todo el servidor, sobre la base del sistema
  ni sobre sus tablas, ni le des un rol: el diagnóstico lo da por falla, como
  un rol de la cuenta. Lo que le des sobre otra base no cuenta.
- Un rol por defecto se pone con `SET DEFAULT ROLE … FOR` la cuenta, no con
  `TO`, y sigue puesto aunque se borre el rol. La cuenta de la app no lleva
  roles: si tiene uno, quítaselo con `SET DEFAULT ROLE NONE FOR` y `REVOKE`.

**El diagnóstico, en el paso 11.** Corre con `--owner=migra`, como en MySQL. Si
la cuenta de la app ve los disparadores de sus tablas sin el permiso `TRIGGER`
depende de la versión de MariaDB: medido, la 10.11.14 no se los muestra, y la
10.11.20, la 11.4.14 y la 11.8.10 sí. La tabla de rechazos no la ve en ninguna, y el diagnóstico no se
fía de esa vista: decide por el permiso.

**Los respaldos.** `mariadb-dump --single-transaction --triggers --routines`
con la cuenta que migra vuelca los disparadores. Restaurado con esa cuenta en
una base nueva, la cadena verifica y acaba en la misma cabeza, y los
disparadores siguen rechazando. Con la cuenta de la app no vuelca (error 1227:
le falta `TRIGGER`). Los permisos de la app no viajan en el volcado: en una
base restaurada se dan otra vez, como en el paso 7.

**La colación y la zona horaria de la sesión no cambian el hash.** Medido con
las tablas en `utf8mb4_general_ci`, en `utf8mb4_unicode_ci` y, en la 11.4 y la
11.8, en `utf8mb4_uca1400_ai_ci`, el servidor fijo en `+00:00`, la app en `America/Mexico_City` y filas escritas y verificadas con
otras zonas de sesión. La zona de la app sí lo cambia: la fecha de cada
registro de auditoría entra al hash con el desfase de `APP_TIMEZONE`. Con la
primera fila escrita, esa zona ya no cambia, o lo guardado deja de verificar.

**MariaDB con Galera no está medido.** Tómalo como no soportado.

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
`php artisan about --only=ZygmaTrace` lo confirma: dice la versión del paquete y
si acepta el servidor de tu base.

Antes de seguir, reconoce el sistema. El comando solo lee: dice qué historial
ya hay, qué modelos se registran y qué impide instalar.

```bash
php artisan activity:survey
```

Con «Bloqueos: 0.» sigue con el paso 2. Un `BLOQUEO` se resuelve antes, y cada
uno dice cómo: una `activity_log` de otro paquete, usuarios con id de texto o un
servidor que el paquete no acepta. Un `DECIDE` no detiene la guía, pero dos se
deciden ahora, porque después de la primera fila ya no se pueden corregir:

- **La historia que ya hay.** Si `audits` tiene filas que importan, sigue
  [Si `audits` ya tiene filas](#si-audits-ya-tiene-filas) en lugar del paso 4.
- **El alias de cada modelo.** Cada registro sella el nombre completo de la
  clase. Si la clase cambia de carpeta, lo de antes se queda con el nombre viejo
  y deja de salir en su historia. Un alias lo evita. Se declara en el `boot()` de
  un provider con `Relation::morphMap()`, y cuál es depende de si el sistema ya
  tiene datos:
  - **Ya tiene datos:** el nombre que la clase tiene hoy, como texto:
    `Relation::morphMap(['App\Models\Contact' => Contact::class])`. No cambia lo
    que ya está guardado. El día que la mudes solo cambia el lado derecho.
  - **Es nuevo:** puede ser uno corto, como `'contact' => Contact::class`. Es lo
    que hace el boilerplate. Con datos no sirve: las filas que ya guardan el
    nombre completo se quedarían sin su modelo, en la auditoría y en cualquier
    otra relación polimórfica, como los roles de cada usuario.

  Un modelo que vas a excluir en el paso 12 no lo necesita, salvo los usuarios y
  los que tienen roles o permisos: cada fila guarda quién hizo el cambio, y un
  cambio de rol se registra a nombre de quien lo recibe.

Los modelos que no se registran también salen como `DECIDE`, y esos esperan al
paso 12.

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

Si el sistema usa `spatie/laravel-permission`, enciende también sus eventos. Con
ellos queda en la auditoría quién le dio o le quitó a quién un rol o un permiso;
vienen apagados. Hace falta la versión 8.2 o posterior: antes, `syncPermissions`
quita permisos sin avisar.

```bash
test ! -f config/permission.php || sed -i -E 's|(.events_enabled. => ).*|\1true,|' config/permission.php
```

Si nunca publicaste esa configuración, el comando no hace nada: publícala antes
con `php artisan vendor:publish --tag=permission-config`.

## 4. Quitar la tabla `audits` que ya traía el sistema

La migración del paquete crea `audits` con las columnas de la cadena y sus
disparadores, pero no toca una tabla que ya existe: un sistema que ya la tenía
conserva la suya. Quien ya usaba owen-it la trae sin `hash` y sin protección; el
boilerplate, por ejemplo. En un sistema nuevo se quita, para que la cree el
paquete: la tabla, la anotación de que su migración corrió y la migración.

```bash
php artisan tinker --execute '
    Illuminate\Support\Facades\Schema::hasTable("audits")
        && Illuminate\Support\Facades\DB::table("audits")->exists()
        && throw new RuntimeException("audits tiene filas: este paso no la borra. Sigue «Si audits ya tiene filas», al final de la guía.");
    Illuminate\Support\Facades\Schema::dropIfExists("audits");
    Illuminate\Support\Facades\Schema::hasTable("migrations")
        && Illuminate\Support\Facades\DB::table("migrations")->where("migration", "like", "%_create_audits_table")->delete();
' && find app database -name '*_create_audits_table.php' -delete
```

Con filas se detiene sin tocar nada. Si no te importan, vacía la tabla tú y
repite el paso. Si tu sistema no traía esa tabla, este paso no cambia nada.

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

### En MariaDB

MariaDB trae el binlog apagado, y así la cuenta que migra crea los disparadores
sin más permisos: sigue con `migrate`. Con el binlog encendido hace falta el
mismo ajuste que en MySQL, y sin él la migración se detiene antes de crear una
tabla. MariaDB no tiene `SET PERSIST` (error 1064), así que quien administra el
servidor lo pone dos veces: en el servidor que ya corre, con el permiso
`BINLOG ADMIN`, y en su archivo de opciones, porque lo primero se pierde al
reiniciar. En la 10.11 basta también con `SUPER`; en la 11.4 y la 11.8, no
(error 1227, medido).

```bash
mariadb --host="${DB_HOST:?}" --port="${DB_PORT:?}" --user="${TRAZA_ADMIN_USUARIO:?}" --password="${TRAZA_ADMIN_CLAVE:?}" \
    --execute='SET GLOBAL log_bin_trust_function_creators = 1'
```

En el archivo de opciones va `log_bin_trust_function_creators = 1`, en la
sección `[mariadbd]`. En DDEV ese archivo es uno `.cnf` tuyo en `.ddev/mysql/`,
y lo lee en el siguiente `ddev restart`. Ponlo antes del paso 7, que reinicia:
sin él, la migración del paso 12 se detiene.

### En todos los motores

```bash
php artisan migrate
```

Si ya hay una `activity_log` de otro paquete, la migración se detiene sin
tocarla y dice qué hacer con ella. El paso 1 lo avisa antes.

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

### En todos los motores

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

Y `config/database.php` gana dos conexiones: `migra`, la principal con las
credenciales de la cuenta que migra, y `app`, la de la app con nombre propio.
En el entorno `testing` la principal entra con la cuenta que migra.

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

/*
 * La cuenta de la app, con nombre propio. En las pruebas la conexión principal
 * entra con la cuenta que migra, porque `RefreshDatabase` borra y crea tablas,
 * y la batería de aceptación escribe por esta. Donde las pruebas corren sin
 * las credenciales de la que migra, la principal no cambia.
 */
$database['connections']['app'] = $database['connections'][$database['default']];

if (env('APP_ENV') === 'testing' && env('DB_MIGRA_USERNAME')) {
    $database['connections'][$database['default']] = $database['connections']['migra'];
}

return $database;
PHP
```

Desde ahora las migraciones corren con `php artisan migrate --database=migra`.
Si tu sistema guarda la config en caché, rehazla con `php artisan config:cache`.

**Tus pruebas siguen entrando con la cuenta que migra.** Una clase de prueba
con `RefreshDatabase` borra y vuelve a crear las tablas de la base de pruebas,
y la cuenta de la app no puede: con ella, esas pruebas dejan de correr. Por eso
en el entorno `testing`, que es el que fija `phpunit.xml`, la conexión principal
lleva las credenciales de `migra`. Salen de las mismas variables del `.env`:
ninguna contraseña va a `phpunit.xml`. La cuenta de la app queda en la conexión
`app`, y por ella escribe la batería del paso 12. Fuera de las pruebas nada
cambia: la app entra con su cuenta.

El cambio solo ocurre donde las pruebas encuentran `DB_MIGRA_USERNAME`. Un
`.env.testing` reemplaza al `.env`, y un servidor de integración suele armar el
suyo: si ahí faltan las dos variables de la cuenta que migra, la conexión
principal se queda con `DB_USERNAME`, como antes de este paso. Para tener las
dos cuentas también ahí, pon las cuatro variables.

Lo que eso pide de ti: que tu suite no pueda apuntar a la base del sistema.
Entra con una cuenta que borra tablas, y una variable `DB_DATABASE` exportada
le gana al `<env>` de `phpunit.xml`. El paso 12 dice cómo se fija.

**Si las credenciales no viven en el `.env`, cámbialas donde viven.** En un
contenedor suelen ser variables de entorno de verdad, y esas le ganan al `.env`:
el bloque de arriba no cambiaría nada y la app seguiría entrando con la cuenta
dueña. `php artisan db:show` dice con qué cuenta entra la app; tiene que ser la
nueva.

En DDEV son las de `web_environment`, y más de un archivo puede definirlas: DDEV
aplica `.ddev/config.yaml` y después cada `.ddev/config.*.yaml`, o `.yml`, en
orden alfabético, y de cada variable vale la última definición. El boilerplate en
Postgres las trae en `config.yaml`. En MySQL las trae en `config.mysql.yaml` y en
MariaDB en `config.mariadb.yaml`, y ahí lo que pongas en `config.yaml` no cambia
nada. Este bloque deja las cuatro en el último archivo que define alguna, que es
el que gana; en un sistema sin DDEV no hace nada.

```bash
if [ -d .ddev ]; then
    : "${TRAZA_APP_USUARIO:?}" "${TRAZA_APP_CLAVE:?}" "${TRAZA_MIGRA_USUARIO:?}" "${TRAZA_MIGRA_CLAVE:?}" &&
        archivo="$({ grep -lsE "^ *- *['\"]?DB_(MIGRA_)?(USERNAME|PASSWORD)=" .ddev/config.yaml $(find .ddev -maxdepth 1 -name 'config.*.y*ml' | LC_ALL=C sort) || true; } | tail -n 1)" &&
        sangria="$(sed -n -E "0,/^( *- *)['\"]?DB_(MIGRA_)?(USERNAME|PASSWORD)=.*/s//\1/p" "${archivo:?ningún archivo de .ddev define DB_USERNAME ni DB_PASSWORD}")" &&
        printf -- "${sangria}'%s'\n" "DB_USERNAME=${TRAZA_APP_USUARIO:?}" "DB_PASSWORD=${TRAZA_APP_CLAVE:?}" \
            "DB_MIGRA_USERNAME=${TRAZA_MIGRA_USUARIO:?}" "DB_MIGRA_PASSWORD=${TRAZA_MIGRA_CLAVE:?}" |
        sed 's/\$/$$/g' |
        sed -i -E -e "/^ *- *['\"]?DB_(MIGRA_)?(USERNAME|PASSWORD)=/r /dev/stdin" -e "/^ *- *['\"]?DB_(MIGRA_)?(USERNAME|PASSWORD)=/d" "$archivo" &&
        echo "Las cuatro quedaron en $archivo. Falta ddev restart."
fi
```

Después corre `ddev restart`, desde fuera del contenedor: hasta entonces la app
sigue con las variables de antes. Un `$` de una contraseña queda doble en ese
archivo: así lo pide DDEV, y al contenedor llega uno solo. Si el bloque dice que
ningún archivo de `.ddev` define `DB_USERNAME` ni `DB_PASSWORD`, no cambió nada:
en tu DDEV las credenciales no son de `web_environment`.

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
worker (`database`, `redis`). El boilerplate ya viene con `database`.

El worker tiene que estar corriendo siempre, y no en una terminal que alguien
dejó abierta: lo arranca y lo vuelve a levantar quien sostiene los procesos de
tu sistema. En DDEV es un `web_extra_daemons`, que sube y baja con el proyecto.
Este bloque lo declara. Si un `config*.yaml` o un `docker-compose.*.yaml` de
`.ddev` ya declara un `queue:work`, un `queue:listen` o Horizon, en una línea
sin comentar, o en un sistema sin DDEV, no hace nada.

Y la cola de los hechos la atiende un solo worker en todo el sistema, aunque
corra en varios servidores, porque la cadena de hechos aguanta un solo worker.
Con dos a la vez se bifurca, y `activity:verify` la da por rota sin que nadie la
haya alterado (DTR-9). Los hechos van por la cola por defecto, y el límite es de
toda ella: el `php artisan queue:work --tries=3` de este bloque, y ningún otro
`queue:work`, `queue:listen` ni Horizon que la atienda. Un worker que solo
atiende otras colas no cuenta.

Si tu sistema ya tiene varios workers sobre la cola por defecto, dale a los
hechos una cola propia con `ACTIVITY_QUEUE` en el `.env`, por ejemplo
`ACTIVITY_QUEUE=traza`. Desde ahí el límite es solo de esa cola: la atiende un
worker propio, `php artisan queue:work --queue=traza --tries=3`, y ningún otro
la nombra en su `--queue`. Los demás workers siguen como estaban. Un worker sin
`--queue` atiende solo la cola por defecto: sin el propio, los hechos se quedan
en la cola sin escribirse. El doctor del paso 11 dice por qué cola van. Si
cambias `ACTIVITY_QUEUE` con el registro ya encendido, la cola anterior puede
guardar hechos sin escribir. Detén los workers, cambia la variable y vacía la
cola anterior de `RecordActivity` con un solo worker,
`php artisan queue:work --stop-when-empty`, con su `--queue` si no era la por
defecto. Después arranca el worker propio y los demás, y corre
`php artisan queue:restart`. Con hechos en las dos colas a la vez, dos workers
escriben la cadena y se bifurca.

```bash
[ ! -d .ddev ] || grep -qsE '^[^#]*(queue:(work|listen)|artisan horizon)' .ddev/config.yaml $(find .ddev -maxdepth 1 -name 'config.*.y*ml' -o -name 'docker-compose.*.y*ml') || cat > .ddev/config.cola.yaml <<'YAML'
web_extra_daemons:
  - name: cola
    command: "php artisan queue:work --tries=3"
    directory: /var/www/html
YAML
```

Después corre `ddev restart`, desde fuera del contenedor: DDEV arranca el worker
al levantar el proyecto. Que quedó corriendo lo dice
`ddev exec supervisorctl status`, con `webextradaemons:cola` en `RUNNING`.

En un servidor sin DDEV lo sostiene Supervisor o systemd, con ese mismo
`php artisan queue:work`: es la sección
[Supervisor Configuration](https://laravel.com/docs/queues#supervisor-configuration)
de la documentación de colas de Laravel. Su ejemplo levanta ocho procesos: aquí
va `numprocs=1`.

Un worker es un proceso largo: sigue con el código y la configuración que leyó
al arrancar. Después de cambiar el `.env`, o de desplegar, se reinicia con
`php artisan queue:restart`: termina el trabajo que tiene y quien lo sostiene
lo levanta de nuevo.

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

Los dos primeros recorren su cadena y dan con la fila que difiere de lo que se
selló y con la cola que falta; el tercero manda las cabezas al ancla. Los tres corren con la cuenta de
la app. Una cadena con filas que lleva más de 48 horas sin verificarse es una
falla del diagnóstico.

Cada verificación guarda la cabeza que dio por buena en `chain-heads/`, en el
disco `local`. Esa carpeta se conserva entre despliegues: sin ella, la siguiente
pasada no sabe qué cabeza echar de menos.

## 11. Diagnóstico

El doctor revisa lo que una prueba no ve y dice cómo arreglar cada cosa. Tiene
que terminar en «Sin fallas.». En `production` cualquier falla da un código de
salida distinto de cero; fuera de ahí las fallas salen como avisos.

Hasta el paso 12 avisa de los modelos pendientes, los que nadie registra ni
excluye. Ese aviso no cuenta como falla.

Aquí lo logra porque las cadenas siguen vacías, y una cadena vacía no guarda
cabeza. En cuanto entra su primera fila, la cadena tiene filas y ninguna cabeza,
y el doctor lo da por falla hasta que se verifique: en `production`, un
despliegue que corra el doctor antes de la primera verificación programada se
detiene. Esa primera verificación con filas se corre a mano, sin esperar al
schedule: después de los primeros cambios auditados, `php artisan audits:verify`,
y después de los primeros hechos, `php artisan activity:verify`. Desde ahí la
mantiene el schedule.

### En Postgres

```bash
php artisan activity:doctor
```

### En MySQL

La cuenta de la app no puede ver la tabla de rechazos, y en MySQL tampoco los
disparadores de sus tablas: verlos pide el permiso `TRIGGER`, que no tiene. En
MariaDB los ve o no según la versión, y el doctor decide por el permiso.
`--owner` le dice con qué conexión leerlos:

```bash
php artisan activity:doctor --owner=migra
```

## 12. La batería de aceptación

El paquete trae sus pruebas de aceptación para que corran en tu sistema, con un
modelo tuyo y en tu base de pruebas. Comprueban lo que el doctor no ve: que
crear, editar, borrar y restaurar dejan su registro encadenado, que un cambio
cuya auditoría falla no queda, que los accesos se anotan, que la base rechaza
alterar el registro, que las verificaciones delatan una fila tocada y que no
queda un modelo sin decidir.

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
boilerplate. Si no lo encuentra como lo espera, no lo toca, lo dice y termina con
error: haz el cambio a mano, ahí o en otro modelo que owen-it ya audite.

```bash
modelo=app/Modules/Access/Models/User.php
if grep -q SoftDeletesWithItsAudit "$modelo"; then
    echo "$modelo ya lleva el trait."
elif [ "$(grep -cE '^    use Archivable \{$|^        delete as private remove;$| : \$this->remove\(\);$|^    protected \$hidden = \[$' "$modelo")" -eq 4 ]; then
    sed -i -E \
        -e 's/^    use Archivable \{$/    use Archivable, \\Zygma\\Trace\\Models\\Concerns\\SoftDeletesWithItsAudit {\n        \\Zygma\\Trace\\Models\\Concerns\\SoftDeletesWithItsAudit::restore insteadof Archivable;/' \
        -e 's/^        delete as private remove;$/        Archivable::delete as private remove;/' \
        -e 's/ : \$this->remove\(\);$/ : $this->getConnection()->transaction(fn (): ?bool => $this->remove());/' \
        -e '/^    protected \$hidden = \[$/i\    protected $attributeModifiers = [\x27password\x27 => \\Zygma\\Trace\\Support\\SecretRedactor::class];\n' \
        "$modelo"
else
    echo "$modelo no es como lo espera este comando: haz el cambio a mano." >&2
    false
fi
```

Si el modelo ya lleva el trait, el comando no cambia nada: se puede repetir.

**Un método de la clase le gana al del trait.** Ese modelo define su propio
`delete()`, que decide si la fila se borra o se queda en la papelera. El del trait
no llega a correr, así que el del modelo abre la transacción él mismo. Si un modelo
tuyo define `save()` o `delete()`, tiene dos formas de no quedar fuera: abrirla
así, con `$this->getConnection()->transaction(…)`, o traer el del trait con otro
nombre y llamarlo. Si no hace ninguna, el cambio queda fuera de la transacción y
nada lo avisa. La batería sí: «El borrado quedó sin su auditoría».

Después, los demás modelos. Cada uno se registra o se excluye con su motivo, y la
batería sale en rojo si queda alguno pendiente. No hay que registrarlos todos: lo
que se registra ya no se puede borrar. Hay que decidirlos, para que uno sin
registrar no sea un olvido. La exclusión va en el provider de su módulo, con
`ActivityCatalog::exclude([Modelo::class => 'por qué no'])`, y sin motivo no se
acepta.

El comando excluye los dos que el boilerplate no registra. Si en tu sistema
importa quién los cambió, regístralos como el de arriba y quítalos de la lista.

```bash
proveedor=app/Modules/Platform/PlatformServiceProvider.php
if grep -q 'ActivityCatalog::exclude' "$proveedor"; then
    echo "$proveedor ya dice qué modelos excluye."
elif [ "$(grep -cE '^        Relation::morphMap\(\[$' "$proveedor")" -eq 1 ]; then
    sed -i -E '/^        Relation::morphMap\(\[$/i\        \\Zygma\\Trace\\ActivityCatalog::exclude([\n            Models\\DatabaseNotification::class => \x27Es el aviso que recibe cada persona, no un dato del sistema.\x27,\n            Models\\Setting::class => \x27Solo guarda el nombre y las imágenes del sistema.\x27,\n        ]);\n' \
        "$proveedor"
else
    echo "$proveedor no es como lo espera este comando: excluye tus modelos a mano." >&2
    false
fi
```

Excluir no apaga nada: un modelo que owen-it audita se sigue registrando aunque
esté en la lista, y la batería también lo da por falla. Una clase que no carga
cuenta como pendiente, porque no se sabe si es un modelo.

Y la prueba. Usa el `TestCase` de tu sistema y declara cinco cosas: el
nombre de tu base de pruebas, una instancia válida y sin guardar del modelo, lo
que cambia la edición, y las dos conexiones del paso 7: la de la cuenta que
migra y la de la app.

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

    protected function appConnection(): ?string
    {
        return 'app';
    }
}
PHP
```

La clase no lleva `RefreshDatabase` ni `DatabaseTransactions`: dentro de una
transacción la batería se niega a empezar. Tus demás clases sí pueden llevarlos.
Tu suite entra con la cuenta que migra, y la batería abre la conexión `app` y
la deja como principal mientras corre: el modelo, el acceso y las dos cadenas
se escriben con la cuenta de la app, que es lo que se quiere probar.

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
y con la cuenta de la app con sus permisos, que es con la que entra la batería.

Primero, lo del paso 4, ahora en esa base. Si tu suite ya corrió alguna vez,
trae la `audits` que tu sistema tenía antes, sin `hash`, y la migración del
paquete no toca una tabla que ya existe: la batería correría contra la vieja.
El bloque quita la tabla y la anotación de su migración. Con una `audits` que
ya es la del paquete, o sin ninguna, no cambia nada.

```bash
[ "${TRAZA_BASE_DE_PRUEBAS:?}" != "${DB_DATABASE:?}" ] &&
    DB_DATABASE="${TRAZA_BASE_DE_PRUEBAS:?}" DB_USERNAME="${TRAZA_MIGRA_USUARIO:?}" DB_PASSWORD="${TRAZA_MIGRA_CLAVE:?}" \
        php artisan tinker --execute '
            if (Illuminate\Support\Facades\Schema::hasTable("audits") && ! Illuminate\Support\Facades\Schema::hasColumn("audits", "hash")) {
                Illuminate\Support\Facades\Schema::drop("audits");
                Illuminate\Support\Facades\DB::table("migrations")->where("migration", "like", "%_create_audits_table")->delete();
            }
        '
```

Después se migra como en el paso 6, con la cuenta dueña y antes de que la app
tenga permisos ahí:

```bash
[ "${TRAZA_BASE_DE_PRUEBAS:?}" != "${DB_DATABASE:?}" ] &&
    DB_DATABASE="${TRAZA_BASE_DE_PRUEBAS:?}" DB_USERNAME="${TRAZA_MIGRA_USUARIO:?}" DB_PASSWORD="${TRAZA_MIGRA_CLAVE:?}" \
        php artisan migrate
```

Ese `[ … ] &&` va delante de estos dos bloques y también del de los permisos:
si `TRAZA_BASE_DE_PRUEBAS` es la base del sistema, ninguno hace nada, y el
último bloque del paso lo dice.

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
ALTER DEFAULT PRIVILEGES FOR ROLE ${TRAZA_MIGRA_USUARIO:?} IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO ${TRAZA_APP_USUARIO:?};
ALTER DEFAULT PRIVILEGES FOR ROLE ${TRAZA_MIGRA_USUARIO:?} IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO ${TRAZA_APP_USUARIO:?};
SQL
```

Los permisos por defecto son por base, y aquí hacen falta: `RefreshDatabase`
borra y vuelve a crear las tablas, y Postgres se lleva los permisos de una
tabla con ella. Sin ellos la batería deja de leer la base de pruebas en cuanto
otra clase de tu suite la rehace. El `REVOKE` no vuelve solo: en una base
rehecha la app recibe `UPDATE` y `DELETE` también sobre `audits` y
`activity_log`, y ahí la frena el disparador, que es lo que la batería
comprueba. En la base del sistema, que nadie rehace, la frenan los dos.

### En MySQL

Los permisos del paso 7, tabla por tabla, ahora en la base de pruebas. En MySQL
la batería pide las dos cuentas también aquí: con una sola no empieza. MySQL
conserva los permisos de una tabla que se borra: cuando `RefreshDatabase` la
vuelve a crear con el mismo nombre, la app la sigue leyendo, y sobre `audits` y
`activity_log` sigue sin poder editar ni borrar.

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

### En todos los motores

En MySQL, repite el bloque de permisos cuando una migración cree una tabla
nueva: la app no la lee hasta entonces. En Postgres no hace falta. Y corre la
batería:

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

## 13. Tu suite de pruebas, entera

Con las dos cuentas tu suite sigue corriendo con un solo comando, y la batería
va dentro. Las clases con `RefreshDatabase` borran y vuelven a crear las tablas
de la base de pruebas con la cuenta que migra, y la prueba del paso 12 escribe
con la de la app.

```bash
if [ "${TRAZA_BASE_DE_PRUEBAS:?}" = "${DB_DATABASE:?}" ]; then
    echo 'TRAZA_BASE_DE_PRUEBAS es la base del sistema: tu suite borraría sus tablas.' >&2
else
    DB_DATABASE="${TRAZA_BASE_DE_PRUEBAS:?}" php artisan test
fi
```

Tiene que pasar entera, con `Tests\Feature\TrazabilidadTest` entre sus clases.
`DB_DATABASE` va por delante por lo mismo que en el paso 12. Con la base de
pruebas fijada en tu `phpunit.xml` con `<server>`, desde aquí es
`php artisan test` y nada más.

## Después de instalar

Lo que sigue no lo hace un paso de la guía: se escribe en el código de tu
sistema, o espera una decisión tuya.

- **Un modelo nuevo.** Nace pendiente, y la batería sale en rojo hasta que se
  registra o se excluye con su motivo, como en el paso 12. Si se registra, dale
  su alias antes de su primera fila, como en el paso 1: el doctor avisa de los
  que no lo tienen.
- **Mudar un modelo de carpeta.** Su alias no se toca, solo la clase a la que
  apunta. Si no tenía, declara el nombre viejo en el mismo cambio que lo muda:
  `Relation::morphMap(['App\Models\Contact' => \App\Modules\Contacts\Models\Contact::class])`.
  Lo que se guarde entre la mudanza y el alias queda con el nombre nuevo, y no se
  puede corregir.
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
  permisos de una tabla encadenada, como dice el paso 7 para cada motor. En
  MySQL y en MariaDB va en InnoDB y sin llaves foráneas en cascada: lo que
  borra o cambia una llave foránea no pasa por los disparadores, y el doctor lo
  da por falla.
- **Encender el registro de actividad.** La auditoría de los modelos corre desde
  el paso 6. Los accesos y los hechos nacen apagados, porque guardan IP y
  ubicación: se encienden cuando el aviso de privacidad del sistema declara lo
  que registran. Es una línea en el `.env`, `ACTIVITY_LOG_ENABLED=true`. Si tu
  sistema guarda la config en caché, rehazla con `php artisan config:cache`:
  sin eso la línea no llega a nadie. Y después reinicia el worker del paso 9
  con `php artisan queue:restart`: ya leyó la configuración, y hasta entonces
  lo que pase en un job sigue sin anotarse. Mientras esté apagado, el doctor del paso 11 lo dice con un aviso,
  que no cuenta como falla. Con los primeros hechos, la cadena de la actividad
  tiene filas y ninguna cabeza: corre a mano `php artisan activity:verify`, como
  dice el paso 11, o el doctor da falla hasta la verificación programada.
- **La traza en la API.** El paquete pone `AssignTrace` al frente del grupo
  `web`, y solo ahí. Una petición del grupo `api` no abre traza: sus hechos
  salen sin `trace_id`, su auditoría sin el tag `traza:`, y los jobs que
  despacha no llevan la de la petición. Si tu sistema tiene API, ponlo tú al
  frente de ese grupo, en el `withMiddleware()` de `bootstrap/app.php`:
  `$middleware->api(prepend: [\Zygma\Trace\Http\Middleware\AssignTrace::class]);`.
  Para distinguir esas peticiones de las de la web, dales su canal en
  `activity.channels`, en tu `config/activity.php`: por ejemplo
  `'api/*' => 'app'`. Lo llevan la auditoría, en su tag `canal:`, y cada hecho,
  en la clave `canal` de su contexto. Gana la primera ruta que coincide, así
  que las más específicas van antes, y la que no coincide con ninguna es `web`.
  Cada ruta se compara con `Request::is()`, sin la barra inicial, salvo la
  raíz, que se escribe `'/'`: `api/*` no cubre `/api` a secas, que va aparte,
  como `'api' => 'app'`. Y una acción de
  Livewire entra por la ruta de actualización de Livewire, no por la de la
  página donde está el componente: `livewire/update` en Livewire 3, y en
  Livewire 4 una que empieza con `livewire-` y un sufijo que sale de la
  `APP_KEY`. Un mapa que nombra la ruta de una página no alcanza a sus
  acciones: salen con el canal que el mapa le dé a la ruta de Livewire, como
  `'livewire-*/update' => 'panel'` en Livewire 4, o con `web`. Esa ruta es una
  sola para todas las páginas: por ella no se distingue de cuál viene la
  acción. Un hecho anotado desde
  un job con la petición que lo provocó, en el argumento `peticion` de
  `ActivityRecorder::record()`, lleva el canal de esa petición.
- **Los accesos por tokens.** Los accesos se anotan a partir de los eventos
  `Login`, `Failed` y `Logout` de Laravel. El acceso de la web los dispara, y
  también uno que valida con `Auth::attempt()`. Un acceso que entrega un token
  y valida la contraseña con `Hash::check()`, como el ejemplo de Sanctum, no
  dispara ninguno, y Sanctum tampoco al validar el token en cada petición: sin
  más, esos accesos no quedan anotados. Los dispara tu controlador:
  `event(new \Illuminate\Auth\Events\Login('sanctum', $usuario, false))` al
  entregar el token; `Failed('sanctum', $usuario, ['email' => $correo])`, con
  `$usuario` en `null` si el correo no existe, cuando no validan; y
  `Logout('sanctum', $usuario)` al revocarlo. Del intento fallido el paquete
  lee solo `credentials['email']` y guarda su hash y su dominio: pásale el
  correo, no la contraseña. Si tu acceso ya valida con `Auth::attempt()`, no
  repitas `Login` ni `Failed`, o cada acceso quedaría dos veces; `Logout` sí,
  al revocar el token. Sin sesión, esos hechos salen sin `session_hash`.

## Si `audits` ya tiene filas

El paso 4 se niega a borrar una tabla con filas. La historia se
conserva con dos migraciones que el paquete trae y tú copias a las tuyas, y la
del paquete en medio, que crea la `audits` nueva.

**Con la app en mantenimiento y sin la config en caché, del paso 3 al 7.**
Antes del paso 3 corre `php artisan down` y, si tu sistema guarda la config en
caché, `php artisan config:clear`. Con la caché, `migrate` no lee tu
`config/audit.php` ni el `.env`: la llave del paso 5 no le llega, y la copia se
detiene con «Falta AUDIT_CHAIN_KEY» con la tabla vieja ya renombrada. Al cerrar
el paso 7, cuando la cuenta de la app ya tenga sus permisos, rehaz la caché con
`php artisan config:cache` si la usas, reinicia los workers con
`php artisan queue:restart`, que siguen con la configuración y la cuenta de
antes, y solo entonces corre `php artisan up`.

Desde el paso 3 owen-it escribe con el modelo del paquete, y hasta que la
migración termina no hay dónde: un alta auditada que llegue en medio falla con
el error 1146, porque todavía no existe `activity_chain_locks` o porque
`audits` ya cambió de nombre, o entra con `id` 1 en la `audits` nueva, antes
que la historia, y la copia se niega a empezar. En mantenimiento la app no
atiende peticiones, y los workers y el schedule esperan; lo que corras tú con
`php artisan`, como `migrate`, sí corre.

**La copia retiene el candado de la cadena.** Va en una sola transacción, y
cada fila que guarda toma la fila de candado de `audits` hasta que la copia
confirma. Un alta de otra sesión espera: en MySQL y en MariaDB, pasado
`innodb_lock_wait_timeout`, muere con el error 1205; en Postgres espera hasta
que la copia termine. Es otra razón para el mantenimiento.

Las dos están en `database/recetas/audits-con-filas` del paquete, y no corren
solas. Cópialas con
`cp vendor/zygma/trace/database/recetas/audits-con-filas/*.php database/migrations/`
y revisa su fecha con lo que sigue:

1. **La tabla vieja se guarda con otro nombre**, `audits_historicos`, en
   `2026_12_13_000000_guardar_la_audits_vieja.php`. Su fecha va antes de
   `2026_12_14_000001`, la de la migración del paquete que crea `audits`, y
   después de la de la migración que creó tu tabla. Renombra solo si `audits`
   existe sin la columna `hash`: así no hace nada en una base donde ya corrió,
   ni en una nueva. En Postgres los índices no cambian de nombre con su tabla,
   y el paquete crea los suyos con los mismos que owen-it: la migración los
   renombra también, o la del paquete se detiene con «already exists». Si tu
   tabla tiene otros índices con nombre, súmalos a los suyos. En MySQL y en
   MariaDB el nombre de un índice es de su tabla, y no hace falta.

   **Si tu migración de `audits` es posterior a `2026_12_14_000001`**, como en
   un sistema que nació después del paquete, la que renombra va igual antes de
   esa fecha, y el archivo de la que creó tu tabla se va, como en el paso 4: la
   tabla y su fila en `migrations` se quedan. Con ese archivo, en una base
   nueva, como la de tus pruebas, tu migración crearía una `audits` que ya creó
   el paquete, y se detendría. En la base del sistema no cambia nada: Laravel
   corre las migraciones pendientes en el orden de su nombre, aunque ya haya
   corrido otras con fecha posterior.
2. **El paquete crea la suya**, con la cadena y su protección, al correr las
   migraciones.
3. **La historia se copia**, en
   `2026_12_14_000003_copiar_la_historia_de_audits.php`, con fecha posterior a
   `2026_12_14_000002`. Exige la `audits` nueva vacía y, en una sola
   transacción, recorre la vieja en orden de `id`, guarda cada fila con
   `(new \Zygma\Trace\Models\Audit)->setRawAttributes((array) $fila)->save()`,
   con cada columna de owen-it tal cual: `id`, `user_type`, `user_id`,
   `event`, `auditable_type`, `auditable_id`, `old_values`, `new_values`,
   `url`, `ip_address`, `user_agent`, `tags`, `created_at` y `updated_at`, y
   antes de confirmar comprueba la copia. Sin `audits_historicos` no hace
   nada.

Las dos no hacen nada en un motor donde el paquete no corre, como el SQLite de
una suite de pruebas: ahí el paquete no crea su `audits`, y la de owen-it se
queda como está. Lo que eso pide de tu suite lo dice
[Límites conocidos](#límites-conocidos).

Por qué así:

- **Por la conexión del modelo `Audit`.** Es la de
  `audit.drivers.database.connection`, o la principal si tu `config/audit.php`
  no nombra ninguna, y por ella escribe cada `save()`. La transacción, la
  comprobación y `verifyChain()` van por la misma: si la transacción se
  abriera en la conexión de la migración y el modelo escribiera por otra, la
  copia quedaría fuera de ella. Con
  `php artisan migrate --database=migra`, Laravel deja `migra` como principal
  mientras corre cada migración: sin conexión en `config/audit.php`, la copia
  escribe con la cuenta que migra.
- **`setRawAttributes()` y no `create()`.** El cast `json` de owen-it volvería
  a codificar `old_values` y `new_values`, que ya son texto JSON, y el registro
  copiado diría otra cosa. Va con su segundo argumento como viene, en `false`:
  así las fechas cuentan como cambiadas y Laravel no las pisa al guardar.
- **La cadena respeta lo que trae la fila.** `ChainsItsHash` solo pone la hora
  si faltan `created_at` o `updated_at`, y encadena cada fila a la de `id`
  anterior: copiada en orden, la historia queda encadenada en su orden, con su
  `id`, sus fechas y su usuario. Una fila vieja con una de sus fechas en NULL
  sale con la hora de la copia, y la comprobación la rechaza: decide antes qué
  fecha lleva. Las fechas pasan como texto, como las devuelve la conexión: no
  cambies la zona horaria de la sesión antes de copiar. Con la sesión en
  `+00:00` y la app en `America/Mexico_City`, la copia sale igual (medido).
- **Sin `AUDIT_CHAIN_KEY` la copia no empieza.** La busca antes de abrir la
  transacción, y su error dice qué hacer: con la config en caché de antes del
  paso 5, la llave no llega aunque ya esté en el `.env`. La historia queda en
  `audits_historicos`, intacta, y la `audits` nueva vacía: con la llave,
  `php artisan migrate` corre solo la copia.
- **En Postgres, la secuencia se mueve dentro de la misma migración.** Un `id`
  escrito a mano no la mueve: sin el `setval`, el siguiente registro toma el
  `id` 1, se ordena antes que la historia y `audits:verify` da la cadena por
  rota. Va dentro de la transacción de la copia, que todavía tiene el candado
  de la cadena: ningún alta toma un `id` antes de que se mueva. En MySQL y en
  MariaDB el `AUTO_INCREMENT` avanza solo.
- **Se comprueba antes de confirmar**, columna por columna y con NULL: en MySQL
  y en MariaDB con `<=>`, y en Postgres con `IS DISTINCT FROM`, que dan por
  distintos un NULL y un texto vacío. En MySQL y en MariaDB cada valor se
  compara como bytes, para que la colación no dé por iguales `José` y `jose`;
  en Postgres como texto, para comparar el `bigint` de owen-it con el
  `varchar` del paquete. Si algo no cuadra, o si `Audit::verifyChain()` trae
  una fila rota, la migración lanza y la copia se revierte entera.

La copia conserva `auditable_type` como estaba. Por eso el alias de estos modelos
es el nombre que su clase tiene hoy, como dice el paso 1.

Después, la cadena tiene filas y ninguna cabeza: corre a mano
`php artisan audits:verify`, como dice el paso 11. La tabla vieja queda como
respaldo, sin protección y fuera de la cadena.

**Para revertir**, con la app en mantenimiento, `php artisan migrate:rollback`
con la cuenta que migra (desde el paso 7, con `--database=migra`) deshace las
tres en orden. La copia borra de la `audits` nueva lo que copió: para hacerlo
le quita la protección y se la repone, y por eso pide la cuenta dueña. La del
paquete borra la tabla que creó. La primera devuelve `audits_historicos` a
`audits`, con sus filas y, en Postgres, con sus índices, y solo si la `audits`
del paquete ya no está. Con `--step=1` se revierte solo la copia, y la `audits`
nueva queda vacía y protegida. La copia se niega a revertirse si la `audits`
nueva ya tiene registros posteriores a la historia, porque se perderían: en
cuanto la app audita algo nuevo, la receta ya no tiene vuelta atrás. Las
pruebas del paquete lo revierten y lo vuelven a migrar en los tres motores.

## Límites conocidos

- **La cadena de hechos aguanta un solo worker de la cola.** Con dos a la vez,
  el id de un hecho puede quedar antes que el del hecho al que encadena, y
  `activity:verify` reporta rota una cadena que nadie alteró. Por eso el paso 9
  deja uno solo sobre la cola de los hechos: la por defecto, o la que nombre
  `ACTIVITY_QUEUE`. El doctor dice cuál es, pero no ve cuántos la atienden:
  Laravel no lleva cuenta de los workers que corren, y pueden estar en otro
  servidor. Lo quita DTR-9, que decide también qué hacer con una cadena que ya
  se bifurcó.
- **En MySQL y en MariaDB, lo que rechaza el permiso no queda anotado.** Un
  `UPDATE` o un `DELETE` de la app sobre el registro falla, pero no deja rastro
  del intento. El doctor lo dice como límite.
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
  lo revise (DTR-31). En MariaDB está medido: `mariadb-dump` con la cuenta de
  la app se detiene en el primer disparador (error 1227).
- **MariaDB con Galera no está medido**, y se toma como no soportado.
- **El paquete no corre en SQLite.** No carga ahí sus migraciones, y su modelo
  `Audit` no puede encadenar: con el paquete, tu suite de pruebas corre en el
  motor del sistema. Si corre en SQLite, apaga ahí la auditoría con
  `AUDITING_ENABLED=false` en tu `phpunit.xml`, deja apagado el registro de
  actividad y corre la batería del paso 12 contra el motor del sistema.
- **Un bloque de cuentas del paso 7 que falla a la mitad no se puede repetir
  tal cual**: la cuenta de la app ya quedó creada, y la segunda vez el bloque se
  detiene ahí. Bórrala antes de repetirlo (DTR-33).
- **La batería reconoce su base de pruebas por el nombre.** Una base que se
  llame igual en otro servidor pasa su guarda: `DB_HOST` y `DB_PORT` exportadas
  llevan tu suite a otro servidor igual que `DB_DATABASE` a otra base. Y si en
  el paso 12 nombras como base de pruebas la del sistema, la prueba queda
  declarando esa: no lo hagas (DTR-38).
- **Tu suite de pruebas entra con la cuenta que migra**, para que
  `RefreshDatabase` pueda rehacer la base de pruebas. Apuntada por error a la
  base del sistema, la borra, como antes de separar las cuentas: fija la de
  pruebas en `phpunit.xml` con `<server>`, como dice el paso 12.
- **En Postgres, la base de pruebas que tu suite rehace no conserva el
  `REVOKE`**: ahí la app vuelve a tener `UPDATE` y `DELETE` sobre `audits` y
  `activity_log`, y la frena solo el disparador. La base del sistema no cambia.
- El SQL del paquete no respeta el prefijo de tablas de la conexión (DTR-24).
- El borrado de un modelo sin papelera no lleva el tag `borrado:definitivo`
  (DTR-26).
- **En MySQL y en MariaDB, el doctor no ve un `UPDATE` dado por columna**
  sobre el registro, que el disparador rechaza igual (DTR-29). Que a la cuenta
  de la app le falte `UPDATE` sobre `activity_chain_locks`, sin el que en MySQL
  ningún alta entra, sí lo revisa.
- **En MySQL, que el binlog viene encendido de fábrica está leído en su
  documentación y no medido** (DTR-22). Está medido en las pruebas del
  paquete que una cuenta con `ALL` sobre la base conserva sus permisos sobre el
  registro aunque se le quiten tabla por tabla, y, en MySQL y en MariaDB, que
  quien espera el candado de la cadena más que `innodb_lock_wait_timeout`, 50 s
  de fábrica, recibe el error 1205 y su alta no entra.
