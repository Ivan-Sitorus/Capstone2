<?php

namespace App\Enums;

enum OrderStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Unpaid = 'unpaid';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Belum Dikonfirmasi',
            self::Submitted => 'Menunggu Kasir',
            self::Pending => 'Pending',
            self::Processing => 'Diproses',
            self::Completed => 'Selesai',
            self::Cancelled => 'Dibatalkan',
            self::Unpaid => 'Belum Lunas',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Submitted => 'warning',
            self::Pending => 'warning',
            self::Processing => 'info',
            self::Completed => 'success',
            self::Cancelled => 'danger',
            self::Unpaid => 'danger',
        };
    }
}
