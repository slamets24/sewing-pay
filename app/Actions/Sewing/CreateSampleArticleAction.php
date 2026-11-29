<?php

namespace App\Actions\Sewing;

use App\Enums\ArticleSource;
use App\Models\Article;
use Illuminate\Validation\ValidationException;

/** Artikel sementara untuk mencatat sample sebelum nama dan warna resmi dirilis packing. Tidak muncul di pilihan WO. */
class CreateSampleArticleAction
{
    /**
     * @param  array{name: string, brand_name?: string|null, notes?: string|null}  $data
     */
    public function execute(array $data): Article
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $data['name']));

        $exists = Article::query()
            ->where('source', ArticleSource::Sample->value)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['name' => 'Sudah ada artikel sample dengan nama ini.']);
        }

        return Article::query()->create([
            'source' => ArticleSource::Sample,
            'name' => $name,
            'brand_name' => filled($data['brand_name'] ?? null) ? trim($data['brand_name']) : null,
            'notes' => filled($data['notes'] ?? null) ? trim($data['notes']) : null,
            'sewing_rate' => 0,
            'is_active' => true,
        ]);
    }
}
