<?php

namespace App\Support;

final class JsonValue
{
    // MySQL JSON storage may reorder object keys. Keep list order and scalar types strict.
    public static function equals(mixed $left, mixed $right): bool
    {
        return self::canonical($left) === self::canonical($right);
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
