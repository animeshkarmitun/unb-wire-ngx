<?php

namespace App\Enums;

enum MediaKind: string
{
    case Photo = 'photo';
    case Video = 'video';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c) => $c->value, self::cases());
    }
}
