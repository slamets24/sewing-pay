<?php

namespace App\Actions\Sewing;

use App\Models\Article;
use App\Models\ArticleAlias;
use App\Models\ArticleSewingSample;
use App\Services\Sewing\ArticlePriceBenchmark;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Artikel sample sementara sudah punya artikel resmi (rilis dari packing):
 * pindahkan semua sample ke artikel resmi, ingat nama sample sebagai alias, lalu hapus artikel sementaranya.
 * Tarif resmi artikel tujuan tidak berubah; hanya saran tarifnya yang dihitung ulang.
 */
class LinkSampleArticleAction
{
    public function __construct(private ArticlePriceBenchmark $benchmark) {}

    /**
     * @return int jumlah sample yang dipindahkan
     */
    public function execute(Article $sample, Article $target): int
    {
        if (! $sample->isSample()) {
            throw ValidationException::withMessages(['target_article_id' => 'Hanya artikel sample sementara yang bisa disambungkan.']);
        }

        if ($target->isSample() || $target->is($sample)) {
            throw ValidationException::withMessages(['target_article_id' => 'Pilih artikel resmi (dari packing atau manual) sebagai tujuan.']);
        }

        $moved = DB::transaction(function () use ($sample, $target): int {
            $used = $target->sewingSamples()->pluck('color')->map(fn ($value) => mb_strtolower((string) $value))->all();
            $moved = 0;

            foreach ($sample->sewingSamples()->orderBy('id')->get() as $row) {
                /** @var ArticleSewingSample $row */
                $label = $row->color;

                // "Sample 1" di artikel sementara bisa bentrok dengan "Sample 1" di artikel tujuan: beri nomor berikutnya.
                if (preg_match('/^Sample \d+$/i', $label) && in_array(mb_strtolower($label), $used, true)) {
                    $number = count($used) + 1;
                    while (in_array(mb_strtolower("Sample {$number}"), $used, true)) {
                        $number++;
                    }
                    $label = "Sample {$number}";
                }

                $used[] = mb_strtolower($label);
                $row->update(['article_id' => $target->id, 'color' => $label]);
                $moved++;
            }

            $alias = ArticleAlias::normalize($sample->name);
            if ($alias !== '' && mb_strtolower($target->name) !== $alias && ! ArticleAlias::query()->where('alias', $alias)->exists()) {
                ArticleAlias::query()->create(['article_id' => $target->id, 'alias' => $alias]);
            }

            ArticleAlias::query()->where('article_id', $sample->id)->update(['article_id' => $target->id]);

            $notes = trim((string) $target->notes);
            if (filled($sample->notes)) {
                $target->update(['notes' => trim($notes."\nSample: ".$sample->notes)]);
            }

            $sample->delete();

            return $moved;
        });

        $this->benchmark->sync($target->refresh());

        return $moved;
    }
}
