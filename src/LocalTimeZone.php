<?php

declare(strict_types=1);

namespace App;

/**
 * The time zone of this computer. PHP uses UTC unless it is configured, and an installed app is not.
 */
final class LocalTimeZone
{
    public static function get(): \DateTimeZone
    {
        $link = @readlink('/etc/localtime');
        $file = @file_get_contents('/etc/timezone');
        foreach ([getenv('TZ'), false === $link ? false : preg_replace('#^.*/zoneinfo/#', '', $link), $file] as $name) {
            if (false !== $name && null !== $name && \in_array(trim($name, ": \n"), \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
                return new \DateTimeZone(trim($name, ": \n"));
            }
        }

        return new \DateTimeZone(date_default_timezone_get());
    }
}
