<?php

declare(strict_types=1);

use Zygma\Trace\Diagnostics\TableShape;
use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Models\Activity;
use Zygma\Trace\Support\CreatedTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Los hechos de la actividad: de solo agregar y encadenados, como la auditoría.
 *
 * Sin claves foráneas: la tabla puede vivir en otra base que la de los
 * usuarios. Por eso el nombre del usuario se copia junto a su id, para que la
 * fila se lea sola aunque el usuario cambie o desaparezca. Si la tabla ya
 * existe no la vuelve a crear, y si es de otro paquete se detiene sin tocarla.
 */
return new class extends Migration
{
    public function up(): void
    {
        $esquema = Schema::connection($this->conexion());

        $motor = app(Engine::class);
        $conexion = $esquema->getConnection();

        if (($ajena = TableShape::foreign($conexion, 'activity_log')) !== null) {
            throw new RuntimeException($ajena->message);
        }

        // Repetir la migración sobre una tabla que quedó a medias no la vuelve
        // a crear, pero sí le repone la protección que le falte.
        if (! $esquema->hasTable('activity_log')) {
            $motor->assertCanProtect($conexion);
            $this->crear($esquema);
        }

        $motor->registerChain($conexion, 'activity_log');
        $motor->protect($conexion, 'activity_log', Activity::PROTECTION_MESSAGE);
    }

    private function crear(Builder $esquema): void
    {
        $esquema->create('activity_log', function (Blueprint $table): void {
            // `char` y no `uuid`: con el driver `mariadb`, `uuid()` crea el tipo
            // nativo de MariaDB. Así la tabla es la misma con los dos drivers.
            $table->char('id', 36)->primary();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->string('event', 64);
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            // `longtext`: `json` guarda los decimales como DOUBLE y no siempre devuelve el mismo.
            $table->longText('context')->nullable();
            $table->string('ip', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->char('session_hash', 64)->nullable();
            // `datetime`, en UTC: `timestamp` cambia la fecha con la zona de la sesión.
            $table->dateTime('occurred_at', 6);
            $table->char('trace_id', 36)->nullable()->index();
            $table->char('previous_hash', 64)->nullable();
            $table->char('hash', 64)->nullable();

            $table->index(['user_id', 'occurred_at']);
            $table->index(['event', 'occurred_at']);
            $table->index('session_hash');

            $table->comment(CreatedTables::MARK);
        });
    }

    public function down(): void
    {
        $esquema = Schema::connection($this->conexion());

        if (! $esquema->hasTable('activity_log')) {
            return;
        }

        // Deshace lo que hizo `up()`. La protección y la fila de candado se
        // las puso aunque la tabla ya existiera, así que se las quita siempre.
        // Borrarla, solo si la creó esta migración, que es la que lleva la marca.
        $motor = app(Engine::class);
        $motor->unprotect($esquema->getConnection(), 'activity_log');

        if (CreatedTables::has($esquema, 'activity_log')) {
            $esquema->drop('activity_log');
        }

        $motor->unregisterChain($esquema->getConnection(), 'activity_log');
    }

    private function conexion(): ?string
    {
        return config('activity.connection');
    }
};
