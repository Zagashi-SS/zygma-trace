<?php

declare(strict_types=1);

namespace Zygma\Trace\Support;

use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Route;

/** Por dónde entró lo que está corriendo: la web, el MCP, la cola o un comando. */
class Channel
{
    /**
     * `web`, `mcp`, el canal que `activity.channels` le dé a la ruta, `worker`
     * o `cli:<comando>`.
     *
     * Una petición con ruta es HTTP aunque corra en consola: así se ven las de
     * los tests, y una petición real al arrancar todavía no tiene ruta. Un
     * worker de la cola o de Horizon es `worker`. Fuera de una petición, el
     * comando se sella solo si parece el nombre de uno, como `cli:migrate`: lo
     * que viene en su lugar puede ser una opción con un secreto, como
     * `--token=…`, y entonces el canal es `cli`.
     */
    public static function current(): string
    {
        if (self::isHttp()) {
            return self::of(Request::instance());
        }

        $comando = (string) ($_SERVER['argv'][1] ?? '');

        return match (true) {
            in_array($comando, ['queue:work', 'queue:listen', 'horizon:work'], true) => 'worker',
            $comando === 'mcp:start' => 'mcp',
            preg_match('/^\w[\w:.-]*\z/', $comando) !== 1 => 'cli',
            default => 'cli:'.$comando,
        };
    }

    /**
     * El canal de una petición, por su ruta: el que le dé `activity.channels`,
     * o `web`. Cada ruta del mapa se compara sin la barra inicial, como la
     * compara `Request::is()`, salvo la raíz, que para `Request::is()` es `/`.
     */
    public static function of(HttpRequest $peticion): string
    {
        // `mcp/*` va al final si el anfitrión no la nombra: su mapa la reemplaza al publicarse.
        foreach ((array) config('activity.channels') + ['mcp/*' => 'mcp'] as $ruta => $canal) {
            $ruta = ltrim((string) $ruta, '/');

            if ($peticion->is($ruta === '' ? '/' : $ruta)) {
                return (string) $canal;
            }
        }

        return 'web';
    }

    public static function isHttp(): bool
    {
        return ! App::runningInConsole() || Route::current() !== null;
    }

    /**
     * Quién está detrás de un comando: el usuario del sistema, si hay terminal y
     * si lo corrió un agente. Fuera de la consola no aplica.
     *
     * Sin terminal no prueba que sea una IA, pero una persona que teclea
     * `ddev exec` sí la tiene. `CLAUDECODE` se lee del proceso y no de la
     * config, porque cambia en cada comando y la config se cachea. Solo van
     * las claves que nombra `activity.operator`.
     *
     * @return array<string, string>
     */
    public static function operator(): array
    {
        if (self::isHttp()) {
            return [];
        }

        $uid = posix_geteuid();

        return array_intersect_key(array_filter([
            'usuario-so' => (string) (posix_getpwuid($uid)['name'] ?? $uid),
            'terminal' => defined('STDIN') && stream_isatty(STDIN) ? 'si' : 'no',
            'agente' => getenv('CLAUDECODE') === '1' ? 'claude-code' : '',
        ]), array_flip((array) (config('activity.operator') ?? ['usuario-so', 'terminal', 'agente'])));
    }
}
