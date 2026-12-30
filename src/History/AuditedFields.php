<?php

declare(strict_types=1);

namespace Zygma\Trace\History;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Carbon\CarbonImmutable;
use Zygma\Trace\Support\SecretRedactor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use OwenIt\Auditing\Contracts\AttributeRedactor;
use OwenIt\Auditing\Contracts\Auditable;
use Throwable;

/**
 * Lo que se sabe de un modelo auditado: qué campos se auditan, cuáles no se
 * enseñan, cuándo dos valores guardados son el mismo y qué claves admite.
 *
 * @internal
 */
final class AuditedFields
{
    /** @var array<string, array{type: string, scale: int|null, generated: bool}>|null */
    private ?array $columns = null;

    /** @var array<string, true>|null */
    private ?array $comparable = null;

    public function __construct(private readonly Model $model) {}

    /**
     * Si los valores de un campo no se enseñan.
     *
     * Cuenta lo que el modelo declara hoy, no solo la marca del redactor: las
     * filas de antes de declararlo traen el valor en claro. También lo que
     * esconde en `$hidden`, lo que deja fuera de `$visible` y lo que guarda con hash
     * o cifrado: la fila lo tiene tal como está en su tabla, y leer su historia no
     * es permiso para verlo.
     */
    public function withholds(string $field, mixed ...$values): bool
    {
        return $this->isRedacted($field)
            || in_array(SecretRedactor::MARCA, $values, true)
            || $this->isConcealed($field)
            || $this->cast($field) === 'hashed'
            || $this->isEncrypted($field);
    }

    /** La columna de la papelera, o null si el modelo no tiene. */
    public function trashColumn(): ?string
    {
        return method_exists($this->model, 'getDeletedAtColumn') ? $this->model->getDeletedAtColumn() : null;
    }

    /**
     * Las claves que la columna del modelo puede tener. Postgres da un error al
     * comparar un entero o un `uuid` con otra cosa, y una sola tumbaría la consulta
     * de todas: pasa con las filas de antes de cambiar el tipo de la clave.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function possibleKeys(array $ids): array
    {
        if ($this->model->getKeyType() === 'int') {
            return array_values(array_filter($ids, fn (string $id): bool => (string) (int) $id === $id));
        }

        $uuids = array_values(array_filter($ids, Str::isUuid(...)));

        // Solo se pregunta por la columna si hay alguna que no lo es: cuesta una consulta.
        return $uuids === $ids || ($this->columns()[$this->model->getKeyName()]['type'] ?? null) !== 'uuid' ? $ids : $uuids;
    }

    /**
     * Las filas de negocio en crudo, por su clave. Sin scopes, que las esconderían a
     * otro inquilino o en la papelera, y sin crear el modelo, que dispararía sus
     * eventos.
     *
     * Se buscan ahí por su clave exacta: MySQL devuelve la de `Ab3` al preguntar por
     * `aB3`, y esa es la fila de otro.
     *
     * @param  list<string>  $ids
     * @return array<int|string, array<string, mixed>>
     */
    public function currentRows(array $ids): array
    {
        $posibles = $this->possibleKeys($ids);

        return $posibles === [] ? [] : $this->model->newQueryWithoutScopes()->whereKey($posibles)->toBase()->get()
            ->map(fn (object $fila): array => (array) $fila)
            ->keyBy($this->model->getKeyName())
            ->all();
    }

    /**
     * Los campos que el modelo audita hoy, en el orden de su tabla.
     *
     * @return list<string>
     */
    public function audited(): array
    {
        if (! $this->model instanceof Auditable) {
            return [];
        }

        $incluidos = $this->model->getAuditInclude();
        $excluidos = $this->model->getAuditExclude();

        if (! $this->model->getAuditTimestamps()) {
            $excluidos = [...$excluidos, $this->model->getCreatedAtColumn(), $this->model->getUpdatedAtColumn()];
        }
        // Estar en la papelera es existir o no: lo dicen las filas de borrado y restauración, no un campo.
        $excluidos[] = $this->trashColumn();
        $estricto = $this->model->getAuditStrict();

        return array_values(array_filter(
            array_keys($this->columns()),
            fn (string $campo): bool => ! in_array($campo, $excluidos, true) && ! ($estricto && $this->isConcealed($campo)) && ($incluidos === [] || in_array($campo, $incluidos, true)),
        ));
    }

    /**
     * Los que además se pueden comparar con lo que hay hoy. Uno que se redacta,
     * se cifra o se codifica no está en la fila como está en su tabla.
     *
     * @return array<string, true> por el nombre del campo; se calcula una vez, porque se pregunta en cada fila
     */
    public function comparable(): array
    {
        if ($this->comparable === null) {
            $modificados = $this->model instanceof Auditable ? $this->model->getAttributeModifiers() : [];
            $campos = array_filter($this->audited(), fn (string $campo): bool => ! isset($modificados[$campo]) && ! $this->isEncrypted($campo));
            $this->comparable = array_fill_keys($campos, true);
        }

        return $this->comparable;
    }

    /**
     * Si dos valores guardados son el mismo, aunque estén escritos distinto.
     *
     * `audits` guarda lo que el modelo tenía en memoria y la base lo reescribe a
     * su manera: `10` vuelve como `10.00`, `true` como `1`, el JSON con las claves
     * en otro orden. Manda el tipo de la columna, que es quien reescribe, y
     * después los casts del modelo. Vacío y nulo sí difieren.
     *
     * Si no hay cómo comparar (un tipo que no conoce, como `inet` o un binario, o
     * una columna que calcula la base), contesta que sí: no se afirma una
     * diferencia que no se puede probar. Tampoco con `updated_at`, que Eloquent
     * mueve sin eventos al tocar un padre y antes de anotar un borrado.
     */
    public function same(string $field, mixed $one, mixed $other): bool
    {
        if ($one === $other) {
            return true;
        }
        if (($one === null) !== ($other === null)) {
            return false;
        }

        $columna = $this->columns()[$field] ?? null;

        if ($columna === null || $columna['generated'] || $field === $this->model->getUpdatedAtColumn() || is_resource($one) || is_resource($other)) {
            return true;
        }

        $tipo = $columna['type'];

        return match (true) {
            $this->isJson($field, $tipo) || is_array($one) || is_array($other) => self::json($one) === self::json($other),
            in_array($tipo, ['varchar', 'text', 'tinytext', 'mediumtext', 'longtext', 'citext', 'enum', 'set', 'name'], true) => self::text($one) === self::text($other),
            in_array($tipo, ['char', 'bpchar'], true) => rtrim(self::text($one)) === rtrim(self::text($other)),
            $tipo === 'uuid' => strtolower(self::text($one)) === strtolower(self::text($other)),
            in_array($tipo, ['bool', 'boolean'], true), in_array($this->cast($field), ['bool', 'boolean'], true) => self::truth($one) === self::truth($other),
            in_array($tipo, ['date', 'datetime', 'timestamp', 'timestamptz', 'time', 'timetz'], true) => self::sameMoment($tipo, self::text($one), self::text($other)),
            in_array($tipo, ['numeric', 'decimal'], true) => self::sameNumber($one, $other, $columna['scale']),
            in_array($tipo, ['int2', 'int4', 'int8', 'int', 'integer', 'bigint', 'mediumint', 'smallint', 'tinyint', 'year'], true) => self::sameNumber($one, $other, 0),
            in_array($tipo, ['float8', 'double', 'double precision'], true) => self::closeTo($one, $other, 1e-12),
            in_array($tipo, ['float4', 'float', 'real'], true) => self::closeTo($one, $other, 1e-5),
            default => true,
        };
    }

    /**
     * Las columnas de su tabla, preguntadas una vez.
     *
     * @return array<string, array{type: string, scale: int|null, generated: bool}>
     */
    private function columns(): array
    {
        if ($this->columns === null) {
            $this->columns = [];

            foreach ($this->model->getConnection()->getSchemaBuilder()->getColumns($this->model->getTable()) as $columna) {
                $this->columns[$columna['name']] = [
                    'type' => strtolower($columna['type_name']),
                    'scale' => preg_match('/\(\d+(?:,\s*(\d+))?\)/', $columna['type'], $medida) === 1 ? (int) ($medida[1] ?? 0) : null,
                    'generated' => ($columna['generation'] ?? null) !== null,
                ];
            }
        }

        return $this->columns;
    }

    private function isJson(string $field, string $tipo): bool
    {
        return in_array($tipo, ['json', 'jsonb'], true)
            || in_array(Str::before($this->cast($field), ':'), ['array', 'json', 'object', 'collection'], true)
            || (str_contains($this->cast($field), '\\casts\\as') && Str::contains($this->cast($field), ['array', 'collection', 'fluent']));
    }

    /** Un texto comparable con otro: claves en orden, y `1.0` igual que `1`. Lo que no es JSON se queda como está. */
    private static function json(mixed $valor): string
    {
        $leido = is_string($valor) ? json_decode($valor, true) : $valor;

        if (is_string($valor) && json_last_error() !== JSON_ERROR_NONE) {
            return $valor;
        }

        $ordenar = function (mixed $parte) use (&$ordenar): mixed {
            if (is_float($parte) && floor($parte) === $parte && abs($parte) < 1e15) {
                return (int) $parte;
            }
            if (! is_array($parte)) {
                return $parte;
            }
            if (! array_is_list($parte)) {
                ksort($parte);
            }

            return array_map($ordenar, $parte);
        };

        return (string) json_encode($ordenar($leido));
    }

    private static function text(mixed $valor): string
    {
        return match (true) {
            is_bool($valor) => $valor ? '1' : '0',
            is_float($valor) => (string) json_encode($valor),
            default => (string) $valor,
        };
    }

    private static function truth(mixed $valor): bool
    {
        return ! in_array(strtolower(self::text($valor)), ['', '0', 'f', 'false'], true);
    }

    /**
     * Laravel guarda la hora que marca el reloj y descarta la zona, y una columna
     * con zona la devuelve con la de la sesión. Así que cada texto se lee de dos
     * maneras, con su hora tal cual y pasada a la zona de la app, y basta con que
     * dos coincidan. Lo que se pierde: un cambio por fuera que mueva la hora justo
     * lo que mide la zona no se nota. Entre dos con zona, la misma hora en zonas
     * distintas sí difiere. Las fracciones de segundo cuentan solo si las traen
     * las dos.
     */
    private static function sameMoment(string $tipo, string $uno, string $otro): bool
    {
        try {
            $momentos = [CarbonImmutable::parse($uno), CarbonImmutable::parse($otro)];
        } catch (Throwable) {
            return $uno === $otro;
        }

        $formato = match (true) {
            $tipo === 'date' => 'Y-m-d',
            in_array($tipo, ['time', 'timetz'], true) => 'H:i:s',
            str_contains($uno, '.') && str_contains($otro, '.') => 'Y-m-d H:i:s.u',
            default => 'Y-m-d H:i:s',
        };
        $conZona = array_map(fn (string $texto): bool => preg_match('/(z|[+-]\d{2}(:?\d{2})?)$/i', trim(substr($texto, 10))) === 1, [$uno, $otro]);
        $tal = array_map(fn (CarbonImmutable $momento): string => $momento->format($formato), $momentos);
        $enLaApp = array_map(fn (CarbonImmutable $momento): string => $momento->setTimezone(date_default_timezone_get())->format($formato), $momentos);

        return $enLaApp[0] === $enLaApp[1]
            || $enLaApp[0] === $tal[1]
            || $tal[0] === $enLaApp[1]
            || ($conZona !== [true, true] && $tal[0] === $tal[1]);
    }

    /** Con la escala de la columna: la base redondea lo que no cabe, así que media unidad de diferencia es la misma cifra. */
    private static function sameNumber(mixed $uno, mixed $otro, ?int $escala): bool
    {
        try {
            $diferencia = BigDecimal::of(self::text($uno))->minus(BigDecimal::of(self::text($otro)))->abs();

            return $escala === null
                ? $diferencia->isZero()
                : $diferencia->multipliedBy(2)->isLessThanOrEqualTo(BigDecimal::ofUnscaledValue(1, $escala));
        } catch (MathException) {
            return self::text($uno) === self::text($otro);
        }
    }

    private static function closeTo(mixed $uno, mixed $otro, float $margen): bool
    {
        return is_numeric(self::text($uno)) && is_numeric(self::text($otro))
            ? abs((float) $uno - (float) $otro) <= $margen * max(abs((float) $uno), abs((float) $otro))
            : self::text($uno) === self::text($otro);
    }

    /** Lo que el modelo esconde al serializarse: lo de `$hidden` y, si declara `$visible`, lo que no está ahí. */
    private function isConcealed(string $field): bool
    {
        $visibles = $this->model->getVisible();

        return in_array($field, $this->model->getHidden(), true) || ($visibles !== [] && ! in_array($field, $visibles, true));
    }

    private function isRedacted(string $field): bool
    {
        $modificador = $this->model instanceof Auditable ? ($this->model->getAttributeModifiers()[$field] ?? null) : null;

        return is_string($modificador) && is_subclass_of($modificador, AttributeRedactor::class);
    }

    /** `encrypted`, `encrypted:array` y las clases como `AsEncryptedCollection`. */
    private function isEncrypted(string $field): bool
    {
        return str_contains($this->cast($field), 'encrypted');
    }

    private function cast(string $field): string
    {
        return strtolower($this->model->getCasts()[$field] ?? '');
    }
}
