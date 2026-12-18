<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Unit;

use Zygma\Trace\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Las dos migraciones de la receta «Si `audits` ya tiene filas» en la suite de
 * un sistema que corre en SQLite. Ahí el paquete no carga sus migraciones, así
 * que no hay `audits` nueva adonde copiar: la receta no hace nada y la `audits`
 * de owen-it se queda como está.
 */
class RecetaEnSqliteTest extends TestCase
{
    private const string RECETA = __DIR__.'/../../database/recetas/audits-con-filas';

    public function test_en_sqlite_la_receta_no_hace_nada(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());

        Schema::create('audits', function (Blueprint $tabla): void {
            $tabla->bigIncrements('id');
            $tabla->string('event');
            $tabla->timestamps();
        });
        DB::table('audits')->insert(['id' => 5, 'event' => 'de antes']);

        $this->assertSame(0, $this->artisan('migrate', ['--path' => self::RECETA, '--realpath' => true])->run());
        $this->assertSame(0, $this->artisan('migrate:rollback', ['--path' => self::RECETA, '--realpath' => true])->run());

        $this->assertFalse(Schema::hasTable('audits_historicos'));
        $this->assertSame([5], DB::table('audits')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
    }
}
