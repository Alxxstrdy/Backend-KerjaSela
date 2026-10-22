<?php

namespace App\Enums;

enum WorkMode: string
{
    case Online = 'online';
    case Onsite = 'onsite';
    case Hybrid = 'hybrid';

    /**
     * @return array<int, string>
     */
    public function label(): string
    {
        return match ($this) {
            self::Online => 'Online',
            self::Onsite => 'Di Lokasi',
            self::Hybrid => 'Online & Di Lokasi',
        };
    }
}
