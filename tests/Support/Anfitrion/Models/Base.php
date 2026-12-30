<?php

declare(strict_types=1);

namespace Zygma\Trace\Tests\Support\Anfitrion\Models;

use Illuminate\Database\Eloquent\Model;

/** La clase de la que heredan los modelos de un anfitrión: no es un modelo que alguien guarde. */
abstract class Base extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}
