<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Database;

use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A la cuenta dueña, que no pasa por los modelos y tiene todos los permisos, la
 * frena el disparador con el mensaje del paquete. Que la base se lo rechace a
 * la cuenta de la app lo prueba la batería (`BateriaDeAceptacionTest`).
 */
class TablasProtegidasTest extends DatabaseTestCase
{
    #[DataProvider('tablas')]
    public function test_al_dueno_lo_rechaza_el_disparador_con_el_mensaje_del_paquete(string $tabla, string $mensaje): void
    {
        $this->registro();
        $this->hecho();

        $this->comoDueno(function (Connection $dueno) use ($tabla, $mensaje): void {
            // En MySQL no hay disparador para TRUNCATE: al dueño solo lo frena no tener esa cuenta a mano.
            foreach (array_slice(self::ataques($tabla), 0, self::enMySql() ? 2 : 3) as $sql) {
                $this->assertStringContainsString($mensaje, (string) $this->rechazo($dueno, $sql), "La base dejó pasar: {$sql}");
            }

            $this->assertSame(1, $dueno->table($tabla)->count());
        });
    }

    /** @return array<string, array{string, string}> */
    public static function tablas(): array
    {
        return [
            'audits' => ['audits', 'La auditoría no se modifica ni se borra: rompería la cadena que la acredita.'],
            'activity_log' => ['activity_log', 'activity_log no se edita ni se borra: rompería la cadena que la acredita.'],
        ];
    }

    /** @return list<string> */
    private static function ataques(string $tabla): array
    {
        return ["UPDATE {$tabla} SET event = 'alterado'", "DELETE FROM {$tabla}", "TRUNCATE TABLE {$tabla}"];
    }
}
