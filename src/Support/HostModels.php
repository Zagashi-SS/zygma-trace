<?php

declare(strict_types=1);

namespace Zygma\Trace\Support;

use Illuminate\Database\Eloquent\Model;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * Los modelos que hay en el código del anfitrión, los haya declarado alguien o
 * no. Busca en las carpetas que su `composer.json` carga siempre: ni en sus
 * pruebas ni en sus dependencias.
 *
 * Para saber si una clase es un modelo hay que cargarla. Solo carga un archivo
 * que define la clase de su nombre y con un padre: uno de funciones, cargado
 * dos veces, tumbaría el proceso.
 *
 * Un módulo puede llevar sus pruebas dentro, en `Tests`. En producción no carga
 * ninguna, porque su padre es una dependencia de desarrollo: no se cuentan como
 * ilegibles, o taparían al modelo que de verdad no carga. Un modelo que sí carga
 * se cuenta aunque esté ahí.
 */
final class HostModels
{
    /** @var list<string> las clases que no se dejaron cargar o crear en la última búsqueda */
    public private(set) array $unreadable = [];

    /** @param  array<string, list<string>>  $psr4  el inicio del namespace => sus carpetas */
    public function __construct(private readonly array $psr4) {}

    public static function fromComposer(string $raiz): self
    {
        $composer = is_file("{$raiz}/composer.json") ? json_decode((string) file_get_contents("{$raiz}/composer.json"), true) : [];

        return new self(array_map(
            fn (string|array $carpetas): array => array_map(fn (string $carpeta): string => "{$raiz}/{$carpeta}", array_values((array) $carpetas)),
            $composer['autoload']['psr-4'] ?? [],
        ));
    }

    /** @return list<Model> uno vacío de cada uno, en orden alfabético */
    public function all(): array
    {
        $this->unreadable = [];
        $modelos = [];

        foreach ($this->psr4 as $espacio => $carpetas) {
            foreach (array_filter($carpetas, is_dir(...)) as $carpeta) {
                foreach (Finder::create()->files()->name('*.php')->in($carpeta)->sortByName() as $archivo) {
                    if (! preg_match('/\bclass\s+'.preg_quote($archivo->getFilenameWithoutExtension(), '/').'\s+extends\s/', $archivo->getContents())) {
                        continue;
                    }

                    $clase = $espacio.strtr(substr($archivo->getRelativePathname(), 0, -4), '/', '\\');

                    try {
                        if (is_subclass_of($clase, Model::class) && ! (new ReflectionClass($clase))->isAbstract()) {
                            $modelos[$clase] = new $clase;
                        }
                    } catch (Throwable) {
                        if (! preg_match('#(^|/)tests/#i', $archivo->getRelativePathname())) {
                            $this->unreadable[] = $clase;
                        }
                    }
                }
            }
        }

        ksort($modelos);

        return array_values($modelos);
    }
}
