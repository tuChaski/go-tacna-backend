<?php

namespace App\Support;

class PeruvianPhone
{
    /** Conserva los registros antiguos; normaliza únicamente valores recibidos. */
    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = trim($value);
        $value = preg_replace('/^\+51[\s-]*/', '', $value);

        return preg_replace('/[\s-]/', '', $value);
    }
}
