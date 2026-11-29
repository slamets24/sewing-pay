<?php

namespace App\Http\Controllers\Sewing;

use App\Actions\Sewing\ApplyArticleRateAction;
use App\Actions\Sewing\CreateSampleArticleAction;
use App\Actions\Sewing\DeleteArticleSampleAction;
use App\Actions\Sewing\LinkSampleArticleAction;
use App\Actions\Sewing\RecordArticleSampleAction;
use App\Actions\Sewing\SaveArticleAction;
use App\Actions\Sewing\SyncPackingArticlesAction;
use App\Enums\Ability;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sewing\ArticleRequest;
use App\Http\Requests\Sewing\StoreArticleSampleRequest;
use App\Models\Article;
use App\Models\ArticleSewingSample;
use App\Models\ArticleVariant;
use App\Models\Tailor;
use App\Models\TailorAttendance;
use App\Services\Sewing\OpsewSettings;
use App\Services\Sewing\PackingArticleClient;
use App\Services\Sewing\SampleAttendanceRates;
use App\Support\VariantName;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class ArticleController extends Controller
{
    public function index(Request $request, PackingArticleClient $packing, OpsewSettings $settings, SampleAttendanceRates $sampleRates): Response
    {
        // Sample yang menunggu absensi dicek lagi (mis. hari sample sudah lewat).
        $sampleRates->refreshAwaiting();

        $articles = Article::query()
            ->with('priceSuggestion')
            ->withCount(['variants', 'variants as barcode_count' => fn ($query) => $query->whereNotNull('barcode_value')])
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        $colors = ArticleVariant::query()
            ->whereNotNull('color')
            ->where('color', '!=', '')
            ->distinct()
            ->get(['article_id', 'color'])
            ->groupBy('article_id');

        return Inertia::render('Master/Articles', [
            'articles' => $articles->map(fn (Article $article) => [
                'id' => $article->id,
                'source' => $article->source->value,
                'source_label' => $article->source->label(),
                'name' => $article->name,
                'display_name' => $article->displayName(),
                'brand_name' => $article->brand_name,
                'category_name' => $article->category_name,
                'fabric_type' => $article->fabric_type,
                'processes' => $article->processNames(),
                'sewing_rate' => $article->sewing_rate,
                'makloon_sewing_rate' => $article->makloon_sewing_rate,
                'is_active' => $article->is_active,
                'notes' => $article->notes,
                'variants_count' => $article->variants_count,
                'barcode_count' => $article->barcode_count,
                'synced_at' => $article->synced_at?->format('Y-m-d H:i'),
                'colors' => $colors->get($article->id, collect())->pluck('color')->unique()->sort()->values(),
                'benchmark' => $article->priceSuggestion?->payload,
            ]),
            'tailors' => $request->user()->hasAbility(Ability::ArticlesSamples)
                ? Tailor::query()->where('is_active', true)->orderBy('name')->get()->map(fn (Tailor $tailor) => [
                    'id' => $tailor->id,
                    'name' => $tailor->name,
                    'code' => $tailor->code,
                    'type' => $tailor->type->value,
                ])
                : [],
            'benchmarkHourlyRate' => $settings->benchmark()['fallback_hourly_rate'],
            // Pilihan jam kerja + standar harian untuk form sample (diatur di Pengaturan).
            'workHours' => $settings->workHours(),
            // Jam kerja penjahit yang hadir hari ini (dari absensi), untuk mengisi otomatis form sample.
            'todayAttendanceHours' => $request->user()->hasAbility(Ability::ArticlesSamples)
                ? TailorAttendance::query()->whereDate('date', today())->where('status', 'present')->pluck('working_hours', 'tailor_id')
                : [],
            'packingConfigured' => $packing->isConfigured(),
            'lastSyncedAt' => Article::query()->max('synced_at'),
        ]);
    }

    public function storeSample(StoreArticleSampleRequest $request, Article $article, RecordArticleSampleAction $record): RedirectResponse
    {
        $record->execute($article, $request->validated(), $request->user());

        return Redirect::back()->with('status', "Sample {$article->name} dicatat. Tarif resmi tidak berubah.");
    }

    /** Artikel sample sementara: sample bisa dicatat sebelum packing merilis nama dan warna resmi. */
    public function storeSampleArticle(Request $request, CreateSampleArticleAction $create): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'brand_name' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $article = $create->execute($validated);

        return Redirect::back()
            ->with('status', "Artikel sample {$article->name} dibuat. Catat sample-nya, lalu sambungkan ke artikel resmi setelah rilis dari packing.")
            ->with('created_article_id', $article->id);
    }

    /** Pindahkan sample dari artikel sementara ke artikel resmi lalu hapus artikel sementaranya. */
    public function linkSampleArticle(Request $request, Article $article, LinkSampleArticleAction $link): RedirectResponse
    {
        $validated = $request->validate([
            'target_article_id' => ['required', 'integer', 'exists:articles,id'],
        ]);

        $target = Article::query()->findOrFail($validated['target_article_id']);
        $moved = $link->execute($article, $target);

        return Redirect::back()->with('status', "{$moved} sample dari {$article->name} dipindah ke {$target->name}. Saran tarifnya dihitung ulang; tarif resmi tidak berubah.");
    }

    public function destroySample(Article $article, ArticleSewingSample $sample, DeleteArticleSampleAction $delete): RedirectResponse
    {
        abort_unless($sample->article_id === $article->id, 404);

        $delete->execute($sample);

        return Redirect::back()->with('status', 'Sample dihapus. Tarif resmi tidak berubah.');
    }

    public function store(ArticleRequest $request, SaveArticleAction $save): RedirectResponse
    {
        $data = $request->validated();

        if (! $request->user()->hasAbility(Ability::ArticlesUpdate)) {
            unset($data['sewing_rate'], $data['makloon_sewing_rate']);
        }

        $article = $save->execute($data);

        return Redirect::back()
            ->with('status', "Artikel {$article->name} ditambahkan.")
            ->with('created_article_id', $article->id);
    }

    public function update(ArticleRequest $request, Article $article, SaveArticleAction $save, ApplyArticleRateAction $applyRate): RedirectResponse
    {
        $oldInternalRate = (int) $article->sewing_rate;
        $oldMakloonRate = $article->makloonRate();

        $article = $save->execute($request->validated(), $article);
        $pieces = $applyRate->execute($article, $oldInternalRate, $oldMakloonRate);

        return Redirect::back()->with('status', $pieces > 0
            ? "Tarif {$article->name} diperbarui. {$pieces} pcs pekerjaan yang belum dibayar ikut tarif baru."
            : "Artikel {$article->name} diperbarui.");
    }

    public function sync(Request $request, SyncPackingArticlesAction $sync): RedirectResponse
    {
        try {
            $result = $sync->execute();
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['sync' => 'Gagal tarik artikel: '.$exception->getMessage()]);
        }

        return Redirect::back()->with('status', "{$result['articles']} artikel dan {$result['variants']} varian ditarik dari packingv2.");
    }

    public function provisionPacking(Article $article, PackingArticleClient $packing): RedirectResponse
    {
        $variants = $article->variants->map(fn ($v) => [
            'color' => $v->color,
            'size' => $v->size,
            'item_type' => $v->item_type,
        ])->all();

        if (empty($variants)) {
            return Redirect::back()->with('error', 'Artikel belum memiliki varian.');
        }

        try {
            $result = $packing->provisionArticle([
                'article_name' => $article->name,
                'brand_name' => $article->brand_name,
                'category_name' => $article->category_name,
                'variants' => $variants,
            ]);

            $article->update([
                'packing_article_id' => $result['packing_article_id'] ?? $article->packing_article_id,
                'synced_at' => now(),
            ]);

            foreach ($result['variants'] ?? [] as $pv) {
                $color = VariantName::color($pv['color'] ?? null);
                $size = VariantName::size($pv['size'] ?? null);

                $article->variants()
                    ->where('color', $color)
                    ->where('size', $size)
                    ->update([
                        'barcode_value' => $pv['barcode_value'] ?? null,
                        'packing_master_barcode_id' => $pv['packing_master_barcode_id'] ?? null,
                    ]);
            }

            return Redirect::back()->with('status', "Barcode resmi berhasil diterbitkan dari packingv2 untuk {$article->name}.");
        } catch (\Throwable $e) {
            return Redirect::back()->with('error', 'Gagal meminta barcode ke packingv2: '.$e->getMessage());
        }
    }
}
