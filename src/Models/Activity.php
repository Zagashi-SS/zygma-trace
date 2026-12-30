<?php

declare(strict_types=1);

namespace Zygma\Trace\Models;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Zygma\Trace\ActivityCatalog;
use Zygma\Trace\Contracts\ActivityKind;
use Zygma\Trace\Database\Factories\ActivityFactory;
use Zygma\Trace\Engines\Engine;
use Zygma\Trace\Models\Concerns\ChainsItsHash;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Un hecho de un usuario: un acceso, una baja, una importación.
 *
 * Vive en la conexión de `activity.connection`, que puede no ser la principal:
 * no tiene relaciones con los modelos del sistema, y el usuario va por id y
 * por nombre copiado.
 *
 * Va encadenado como la auditoría (`activity:verify`). Las visitas a páginas
 * no son hechos: van a `activity_intents`.
 *
 * @property string $id
 * @property int|null $user_id
 * @property string|null $user_name
 * @property ActivityKind $event
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property array<string, mixed>|null $context
 * @property string|null $ip
 * @property string|null $user_agent
 * @property string|null $session_hash
 * @property string|null $trace_id
 * @property CarbonImmutable $occurred_at
 * @property string|null $hash
 * @property string|null $previous_hash
 */
class Activity extends Model
{
    // ponytail: la cadena se ordena por el UUIDv7, que solo es monotónico dentro de
    // un proceso; vale con un solo worker. Con varios, ordenar por una secuencia.
    /** @use HasFactory<ActivityFactory> */
    use ChainsItsHash, HasFactory, HasUuids;

    /** Con lo que la base rechaza editar o borrar una fila: lo pone la migración y lo repone la batería. */
    public const string PROTECTION_MESSAGE = 'activity_log no se edita ni se borra: rompería la cadena que la acredita.';

    protected $table = 'activity_log';

    /** La fábrica viaja con el paquete: Laravel la buscaría en `Database\Factories` del anfitrión. */
    protected static function newFactory(): ActivityFactory
    {
        return ActivityFactory::new();
    }

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'user_name',
        'event',
        'subject_type',
        'subject_id',
        'context',
        'ip',
        'user_agent',
        'session_hash',
        'trace_id',
        'occurred_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'context' => 'array',
        ];
    }

    /**
     * El tipo de hecho, del módulo que lo trae: se guarda como texto. Al ponerlo
     * se exige que alguno lo registre: la fila ya no se podría corregir.
     *
     * @return Attribute<ActivityKind, ActivityKind|string>
     */
    protected function event(): Attribute
    {
        return Attribute::make(
            get: fn (string $valor): ActivityKind => ActivityCatalog::find($valor),
            set: fn (ActivityKind|string $valor): string => (string) ActivityCatalog::find($valor instanceof ActivityKind ? (string) $valor->value : $valor)->value,
        );
    }

    /**
     * Cuándo pasó, con microsegundos: sin ellos, un hecho del mismo segundo se
     * ordena antes que la visita que lo precedió.
     *
     * Cómo se guarda y cómo se lee un instante es de cada motor.
     *
     * @return Attribute<CarbonImmutable, DateTimeInterface|string>
     */
    protected function occurredAt(): Attribute
    {
        return Attribute::make(
            get: fn (string $valor): CarbonImmutable => app(Engine::class)->instantFromStorage($valor),
            set: fn (DateTimeInterface|string $valor): string => app(Engine::class)->instantToStorage(
                $valor instanceof DateTimeInterface ? $valor : CarbonImmutable::parse($valor),
            ),
        )->withoutObjectCaching();
    }

    /** La conexión de la actividad, o la principal si el sistema no declara otra. */
    public function getConnectionName(): ?string
    {
        return $this->connection ?? config('activity.connection');
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException('La actividad no se modifica: rompería la cadena que la acredita.');
        });

        static::deleting(function (): never {
            throw new RuntimeException('La actividad no se borra desde la aplicación.');
        });
    }

    /**
     * HMAC sobre todo lo que dice la fila más el eslabón previo.
     *
     * El contexto va con las claves ordenadas y la fecha en UTC: `jsonb`
     * reordena las claves al guardar y la conexión devuelve la hora en su zona.
     */
    public function computeHash(?string $previous): string
    {
        $crudo = $this->getAttributes();

        return hash_hmac('sha256', implode('|', [
            (string) ($crudo['id'] ?? ''),
            (string) ($crudo['user_id'] ?? ''),
            (string) ($crudo['user_name'] ?? ''),
            // En crudo: un tipo que ningún módulo registra es una fila alterada o de un módulo que se quitó, no un error.
            (string) ($crudo['event'] ?? ''),
            (string) ($crudo['subject_type'] ?? ''),
            (string) ($crudo['subject_id'] ?? ''),
            $this->context === null ? '' : (string) json_encode(self::sortKeys($this->context)),
            (string) ($crudo['ip'] ?? ''),
            (string) ($crudo['user_agent'] ?? ''),
            (string) ($crudo['session_hash'] ?? ''),
            (string) ($crudo['trace_id'] ?? ''),
            $this->occurred_at->utc()->toIso8601String(),
            (string) $previous,
        ]), static::chainKey());
    }

    /**
     * @param  array<mixed>  $valor
     * @return array<mixed>
     */
    private static function sortKeys(array $valor): array
    {
        ksort($valor);

        return array_map(fn (mixed $v): mixed => is_array($v) ? self::sortKeys($v) : $v, $valor);
    }
}
