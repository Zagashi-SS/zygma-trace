<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Carbon\CarbonImmutable;
use Zygma\Trace\Diagnostics\Severity;
use Zygma\Trace\Engines\MySqlEngine;
use Zygma\Trace\Engines\PostgresEngine;
use Zygma\Trace\Models\Audit;
use Illuminate\Database\Connection;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * Cómo guarda y cómo lee un instante cada motor. La ida y vuelta por una base
 * de verdad está en las pruebas con base de datos.
 */
class EnginesTest extends TestCase
{
    private const string INSTANTE = '2026-12-14 10:32:45.654321';

    private const string ZONA = 'America/Mexico_City';

    public function test_postgres_guarda_el_instante_con_su_desfase_y_lo_lee_con_el_que_traiga(): void
    {
        $instante = CarbonImmutable::parse(self::INSTANTE, self::ZONA);
        $motor = new PostgresEngine;

        $this->assertSame('2026-12-14 10:32:45.654321-06:00', $motor->instantToStorage($instante));
        $this->assertTrue($instante->equalTo($motor->instantFromStorage('2026-12-14 16:32:45.654321+00')));
    }

    public function test_mysql_guarda_el_instante_en_utc_sin_desfase_y_lo_lee_como_utc(): void
    {
        $instante = CarbonImmutable::parse(self::INSTANTE, self::ZONA);
        $motor = new MySqlEngine;
        $zona = date_default_timezone_get();
        date_default_timezone_set(self::ZONA);

        try {
            $this->assertSame('2026-12-14 16:32:45.654321', $motor->instantToStorage($instante));
            $this->assertTrue($instante->equalTo($motor->instantFromStorage('2026-12-14 16:32:45.654321')));
        } finally {
            date_default_timezone_set($zona);
        }
    }

    public function test_mysql_solo_se_acepta_en_la_8_4(): void
    {
        $this->assertTrue(MySqlEngine::accepts('8.4.5'));
        $this->assertFalse(MySqlEngine::accepts('8.0.36'));
        $this->assertFalse(MySqlEngine::accepts('9.1.0'));
        $this->assertFalse(MySqlEngine::accepts('18.4.1'));
        // Una 10.11 que no dice MariaDB no es MariaDB.
        $this->assertFalse(MySqlEngine::accepts('10.11.6'));
    }

    public function test_mariadb_solo_se_acepta_en_las_versiones_medidas(): void
    {
        $this->assertTrue(MySqlEngine::accepts('10.11.6-MariaDB-1:10.11.6+maria~ubu2204'));
        $this->assertTrue(MySqlEngine::accepts('10.11.14-MariaDB-log'));
        $this->assertFalse(MySqlEngine::accepts('10.6.20-MariaDB'));
        $this->assertTrue(MySqlEngine::accepts('11.4.4-MariaDB-ubu2404'));
        $this->assertTrue(MySqlEngine::accepts('11.8.10-MariaDB-ubu2404-log'));
        $this->assertFalse(MySqlEngine::accepts('11.7.2-MariaDB'));
        $this->assertFalse(MySqlEngine::accepts('12.3.1-MariaDB'));
        $this->assertFalse(MySqlEngine::accepts('110.11.1-MariaDB'));
        $this->assertFalse(MySqlEngine::accepts('11.40.1-MariaDB'));
        // Una 8.4 que dice MariaDB no es MySQL.
        $this->assertFalse(MySqlEngine::accepts('8.4.5-MariaDB'));
    }

    public function test_postgres_se_acepta_desde_la_16(): void
    {
        $this->assertTrue(PostgresEngine::accepts('16.4 (Debian 16.4-1.pgdg120+1)'));
        $this->assertTrue(PostgresEngine::accepts('17.2'));
        $this->assertFalse(PostgresEngine::accepts('15.8'));
        $this->assertFalse(PostgresEngine::accepts('9.6.24'));
    }

    public function test_con_una_version_que_no_sirve_el_motor_solo_dice_eso(): void
    {
        $casos = [
            [new PostgresEngine, ['server_version' => '15.8'], 'Postgres 15.8'],
            [new MySqlEngine, ['version' => '8.0.36'], '8.0.36'],
            [new MySqlEngine, ['version' => '12.3.1-MariaDB'], 'MariaDB 10.11, 11.4 y 11.8'],
        ];

        foreach ($casos as [$motor, $fila, $dice]) {
            // Cualquier otra consulta haría fallar la prueba: un servidor así puede no entender las que siguen.
            $conexion = Mockery::mock(Connection::class);
            $conexion->shouldReceive('selectOne')->once()->andReturn((object) $fila);

            $hallazgos = $motor->diagnose($conexion, null, ['audits' => Audit::class]);

            $this->assertCount(1, $hallazgos);
            $this->assertSame(Severity::Failure, $hallazgos[0]->severity);
            $this->assertStringContainsString($dice, $hallazgos[0]->message);
        }

        Mockery::close();
    }
}
