<?php

namespace App\Support\Catalog;

use App\Models\Article;

/**
 * One spelling per brand. Brands are compared case- and space-insensitively ("Azzahra" = "AZZAHRA"),
 * and shown as written on the most recently updated article — which follows the latest rename in packingv2.
 */
class BrandNames
{
    /** @var array<string, string>|null */
    private ?array $spellings = null;

    public static function key(?string $brand): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $brand)) ?? '');
    }

    public function display(?string $brand): ?string
    {
        $key = self::key($brand);

        if ($key === '') {
            return null;
        }

        return $this->spellings()[$key] ?? preg_replace('/\s+/u', ' ', trim((string) $brand));
    }

    /** @return array<string, string> */
    private function spellings(): array
    {
        if ($this->spellings !== null) {
            return $this->spellings;
        }

        $this->spellings = [];

        Article::query()
            ->whereNotNull('brand_name')
            ->where('brand_name', '!=', '')
            ->orderBy('updated_at')
            ->orderBy('id')
            ->pluck('brand_name')
            // Later rows overwrite earlier ones, so the newest spelling wins.
            ->each(function (string $name): void {
                $this->spellings[self::key($name)] = preg_replace('/\s+/u', ' ', trim($name));
            });

        return $this->spellings;
    }
}
