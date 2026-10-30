<?php

namespace App\Enums;

enum MovementType: string
{
    case Sale = 'sale';
    case Purchase = 'purchase';
    case AdjustmentIncrease = 'adjustment_increase';
    case AdjustmentDecrease = 'adjustment_decrease';
    case Waste = 'waste';
    case Correction = 'correction';

    public function label(): string
    {
        return match ($this) {
            self::Sale => 'Penjualan',
            self::Purchase => 'Pembelian',
            self::AdjustmentIncrease => 'Penambahan Manual',
            self::AdjustmentDecrease => 'Pengurangan Manual',
            self::Waste => 'Kedaluwarsa/Rusak',
            self::Correction => 'Koreksi',
        };
    }
}
