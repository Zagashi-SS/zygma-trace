<?php

declare(strict_types=1);

namespace Zygma\Trace\Support;

use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Route;

/** Por dónde entró lo que está corriendo: la web, el MCP, la cola o un comando. */
class Channel
{
    /**
     * `web`, `mcp`, `worker` o `cli:<comando>`.
     *
     * Una petición con ruta es HTTP aunque corra en consola: así se ven las de
     * los tests, y una petición real al arrancar todavía no tiene ruta.
     */
    public static function current(): string
    {
        if (self::isHttp()) {
            return Request::is('mcp/*') ? 'mcp' : 'web';
        }

        $comando = (string) ($_SERVER['argv'][1] ?? '');

        return match (true) {
            in_array($comando, ['queue:work', 'queue:listen'], true) => 'worker',
            $comando === 'mcp:start' => 'mcp',
            $comando === '' => 'cli',
            default => 'cli:'.$comando,
        };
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
     * config, porque cambia en cada comando y la config se cachea.
     *
     * @return array<string, string>
     */
    public static function operator(): array
    {
        if (self::isHttp()) {
            return [];
        }

        $uid = posix_geteuid();

        return array_filter([
            'usuario-so' => (string) (posix_getpwuid($uid)['name'] ?? $uid),
            'terminal' => defined('STDIN') && stream_isatty(STDIN) ? 'si' : 'no',
            'agente' => getenv('CLAUDECODE') === '1' ? 'claude-code' : '',
        ]);
    }
}
