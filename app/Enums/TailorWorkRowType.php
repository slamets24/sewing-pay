<?php

namespace App\Enums;

enum TailorWorkRowType: string
{
    case Sewing = 'sewing';
    case Revision = 'revision';
    case Meal = 'meal';

    public function unit(): string
    {
        return $this === self::Meal ? 'hari' : 'pcs';
    }
}
