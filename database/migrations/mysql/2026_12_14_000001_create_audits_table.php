<?php

declare(strict_types=1);

use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Models\Audit;
use Zygma\Trace\Support\CreatedTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * La auditoría: de solo agregar y encadenada.
 *
 * Vive en la conexión y en la tabla que declara la config de owen-it. Si la tabla ya
 * existe no la vuelve a crear: un sistema que ya la tenía conserva la suya.
 */
return new class extends Migration
{
    public function up(): void
    {
        $esquema = Schema::connection($this->conexion());
        $tabla = $this->tabla();

        $motor = app(Engine::class);
        $conexion = $esquema->getConnection();

        // Repetir la migración sobre una tabla que quedó a medias no la vuelve
        // a crear, pero sí le repone la protección que le falte.
        if (! $esquema->hasTable($tabla)) {
            $motor->assertCanProtect($conexion);
            $this->crear($esquema);
        }

        $motor->registerChain($conexion, $tabla);
        $motor->protect($conexion, $tabla, Audit::PROTECTION_MESSAGE);
    }

    private function crear(Builder $esquema): void
    {
        $tabla = $this->tabla();

        $esquema->create($tabla, function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('user_type')->nullable();
            $table->string('user_id', 36)->nullable();
            $table->string('event');
            $table->string('auditable_type');
            $table->string('auditable_id', 36);
            // `longtext`: `text` tiene tope de 64 KB, y `json` devuelve otro texto del que recibió.
            $table->longText('old_values')->nullable();
            $table->longText('new_values')->nullable();
            $table->text('url')->nullable();
            $table->ipAddress('ip_address')->nullable();
            $table->string('user_agent', 1023)->nullable();
            $table->string('tags')->nullable();
            // `datetime`: `timestamp` cambia la fecha con la zona de la sesión.
            $table->datetimes();
            $table->char('previous_hash', 64)->nullable();
            $table->char('hash', 64)->nullable();

            $table->index(['auditable_type', 'auditable_id']);
            $table->index(['user_id', 'user_type']);

            $table->comment(CreatedTables::MARK);
        });
    }

    public function down(): void
    {
        $esquema = Schema::connection($this->conexion());
        $tabla = $this->tabla();

        if (! $esquema->hasTable($tabla)) {
            return;
        }

        // Deshace lo que hizo `up()`. La protección y la fila de candado se
        // las puso aunque la tabla ya existiera, así que se las quita siempre.
        // Borrarla, solo si la creó esta migración, que es la que lleva la marca.
        $motor = app(Engine::class);
        $motor->unprotect($esquema->getConnection(), $tabla);

        if (CreatedTables::has($esquema, $tabla)) {
            $esquema->drop($tabla);
        }

        $motor->unregisterChain($esquema->getConnection(), $tabla);
    }

    private function conexion(): ?string
    {
        return config('audit.drivers.database.connection');
    }

    /** La tabla donde owen-it guarda la auditoría: el modelo `Audit` lee la misma clave. */
    private function tabla(): string
    {
        return config('audit.drivers.database.table', 'audits');
    }
};
