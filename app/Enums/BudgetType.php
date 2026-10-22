<?php

namespace App\Enums;

enum BudgetType: string
{
    case Fixed = 'fixed';
    case Hourly = 'hourly';

    /**
     * @return array<int, string>
     */
    public function label(): string
    {
        return match ($this) {
            self::Fixed => 'Harga Tetap',
            self::Hourly => 'Per Jam',
        };
    }
}
