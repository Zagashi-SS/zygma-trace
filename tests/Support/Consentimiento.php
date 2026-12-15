<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support;

use Zygma\Trace\Models\Concerns\ChainsItsHash;
use Illuminate\Database\Eloquent\Model;

/**
 * Una cadena que no es del paquete: la que un anfitrión encadena por su
 * cuenta y suma con `ChainRegistry::register()`.
 *
 * @property string $texto
 * @property string|null $hash
 * @property string|null $previous_hash
 */
class Consentimiento extends Model
{
    use ChainsItsHash;

    protected $table = 'consents';

    protected $guarded = [];

    public function computeHash(?string $previous): string
    {
        return hash_hmac('sha256', $this->texto.'|'.$previous, self::chainKey());
    }
}
