<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support;

/**
 * Los vectores de hash de la app de origen, en `tests/Fixtures`.
 *
 * Cada cadena trae tres, encadenados: el `previo` de cada uno es el `hash` del
 * anterior.
 */
final class Vectores
{
    /** @return array<string, array{array<string, mixed>, ?string, string}> el caso => su fila en bruto, su eslabón previo y su hash */
    public static function casos(string $cadena): array
    {
        $casos = [];

        foreach (self::archivo()[$cadena] as $vector) {
            $casos[$vector['caso']] = [$vector['fila'], $vector['previo'], $vector['hash']];
        }

        return $casos;
    }

    /** La llave de los vectores y la zona de la app con la que se firmaron. */
    public static function fijarLlaveYZona(): void
    {
        $vectores = self::archivo();

        config(['activity.chain.key' => $vectores['llave'], 'app.timezone' => $vectores['zona_de_la_app']]);
        date_default_timezone_set($vectores['zona_de_la_app']);
    }

    /** @return array{llave: string, zona_de_la_app: string, activity_log: list<array{caso: string, fila: array<string, mixed>, previo: ?string, hash: string}>, audits: list<array{caso: string, fila: array<string, mixed>, previo: ?string, hash: string}>} */
    private static function archivo(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/vectores-de-hash.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
