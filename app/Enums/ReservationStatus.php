<?php

namespace App\Enums;

enum ReservationStatus: string
{
    case Active = 'active';
    case Consumed = 'consumed';
    case Released = 'released';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Aktif',
            self::Consumed => 'Terpakai',
            self::Released => 'Dilepas',
        };
    }
}
