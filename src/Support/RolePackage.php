<?php

declare(strict_types=1);

namespace Zygma\Trace\Support;

use Composer\InstalledVersions;

/** Lo que spatie/laravel-permission necesita para avisar cada cambio de rol y de permiso. */
final class RolePackage
{
    public const string NAME = 'spatie/laravel-permission';

    /** Antes de esta versión `syncPermissions` quita permisos sin avisar, también con los eventos encendidos. */
    public const string SINCE = '8.2.0';

    /** Si el sistema lo usa: el paquete deja su config aunque nadie la publique. */
    public static function isUsed(): bool
    {
        return config('permission.table_names') !== null;
    }

    /** Por qué un cambio no quedaría registrado, y cómo se arregla. Null si no falta nada. */
    public static function missing(?string $version = null): ?string
    {
        $version ??= InstalledVersions::isInstalled(self::NAME) ? InstalledVersions::getPrettyVersion(self::NAME) : null;

        return match (true) {
            // Una rama de desarrollo no dice su número: no se puede afirmar que sea vieja.
            preg_match('/^v?\d/', (string) $version) === 1 && version_compare(ltrim((string) $version, 'v'), self::SINCE, '<') => self::NAME." {$version} quita permisos sin avisar. Súbelo a la ".self::SINCE.' o posterior.',
            config('permission.events_enabled') !== true => 'los eventos de '.self::NAME.' están apagados. En config/permission.php, pon `events_enabled` en true.',
            default => null,
        };
    }
}
