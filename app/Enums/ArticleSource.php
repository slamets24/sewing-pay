<?php

namespace App\Enums;

enum ArticleSource: string
{
    case Manual = 'manual';
    case Packingv2 = 'packingv2';

    /** Artikel sementara untuk mencatat sample sebelum nama/warna resmi keluar dari packing. Tidak bisa dipakai di WO. */
    case Sample = 'sample';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Manual',
            self::Packingv2 => 'packingv2',
            self::Sample => 'Sample',
        };
    }
}
