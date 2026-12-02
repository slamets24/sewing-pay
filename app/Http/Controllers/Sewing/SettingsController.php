<?php

namespace App\Http\Controllers\Sewing;

use App\Http\Controllers\Controller;
use App\Models\SewingSetting;
use App\Services\Sewing\ArticlePriceBenchmark;
use App\Services\Sewing\MealAllowancePolicy;
use App\Services\Sewing\OpsewSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Menu Pengaturan: aturan yang sering berganti dan diubah admin sendiri, bukan lewat kode.
 * Semua aksi dijaga ability settings.manage.
 */
class SettingsController extends Controller
{
    public function __construct(
        private readonly OpsewSettings $settings,
        private readonly MealAllowancePolicy $mealPolicy,
    ) {}

    public function index(): Response
    {
        return Inertia::render('Settings/Index', [
            'meal' => $this->mealPolicy->settings(),
            'workHours' => $this->settings->workHours(),
            'payoutPeriodDays' => $this->settings->payoutPeriodDays(),
            'makloonPeriodDays' => $this->settings->makloonPeriodDays(),
            'benchmark' => $this->settings->benchmark(),
            'benchmarkMethods' => collect(OpsewSettings::BENCHMARK_METHODS)->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values(),
            'roundingOptions' => OpsewSettings::ROUNDING_OPTIONS,
            'slipMessage' => [
                'text' => $this->settings->slipMessageTemplate(),
                'default' => OpsewSettings::DEFAULT_SLIP_MESSAGE,
                'placeholders' => collect(OpsewSettings::SLIP_PLACEHOLDERS)->map(fn (string $label, string $token) => ['token' => $token, 'label' => $label])->values(),
            ],
            'updatedAt' => SewingSetting::query()->pluck('updated_at', 'key')->map(fn ($date) => $date?->format('Y-m-d H:i')),
        ]);
    }

    /** Uang makan per masa kerja + potongan hari target, lalu hitung ulang absensi yang belum dibayar. */
    public function updateMeal(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'tiers' => ['required', 'array', 'min:1', 'max:10'],
            'tiers.*.min_years' => ['required', 'numeric', 'min:0', 'max:50', 'distinct'],
            'tiers.*.amount' => ['required', 'integer', 'min:0', 'max:1000000'],
            'tiers.*.target_deduction' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'target_start' => ['required', 'date_format:H:i'],
            'target_end' => ['required', 'date_format:H:i', 'after:target_start'],
        ], [
            'tiers.*.min_years.distinct' => 'Batas masa kerja tidak boleh sama.',
            'target_end.after' => 'Jam selesai hari target harus setelah jam mulai.',
        ]);

        $tiers = collect($validated['tiers'])
            ->map(fn (array $tier): array => [
                'min_years' => (float) $tier['min_years'],
                'amount' => (int) $tier['amount'],
                // Potongan hari target sekarang proporsional terhadap jam yang kurang, bukan nominal tetap.
                'target_deduction' => 0,
            ])
            ->sortBy('min_years')
            ->values();

        if ($tiers->first()['min_years'] > 0) {
            throw ValidationException::withMessages(['tiers' => 'Tingkat pertama harus mulai dari 0 tahun.']);
        }

        $this->mealPolicy->save([
            'tiers' => $tiers->all(),
            'target_start' => $validated['target_start'],
            'target_end' => $validated['target_end'],
        ], $request->user()->id);

        $result = $this->mealPolicy->recalculateUnpaid();
        $draftNote = $result['on_draft_slip'] > 0 ? " {$result['on_draft_slip']} di antaranya ada di draft gaji, tekan \"Hitung ulang\" di draft itu." : '';

        return back()->with('status', "Aturan uang makan disimpan. Uang makan {$result['updated']} absensi yang belum dibayar ikut disesuaikan.{$draftNote}");
    }

    /** Pilihan jam kerja absensi + standar nilai harian (dipakai patokan tarif sample). */
    public function updateWorkHours(Request $request, ArticlePriceBenchmark $benchmark): RedirectResponse
    {
        $validated = $request->validate([
            'options' => ['required', 'array', 'min:1', 'max:12'],
            'options.*.hours' => ['required', 'integer', 'min:1', 'max:24', 'distinct'],
            'options.*.daily_rate' => ['required', 'integer', 'min:1', 'max:10000000'],
            'default_hours' => ['required', 'integer'],
        ], [
            'options.*.hours.distinct' => 'Jam kerja tidak boleh sama.',
        ]);

        $options = collect($validated['options'])
            ->map(fn (array $option): array => ['hours' => (int) $option['hours'], 'daily_rate' => (int) $option['daily_rate']])
            ->sortBy('hours')
            ->values();

        if (! $options->pluck('hours')->contains((int) $validated['default_hours'])) {
            throw ValidationException::withMessages(['default_hours' => 'Jam kerja bawaan harus salah satu dari daftar jam kerja.']);
        }

        $this->settings->saveWorkHours(['options' => $options->all(), 'default_hours' => (int) $validated['default_hours']], $request->user()->id);

        return back()->with('status', 'Jam kerja & standar harian disimpan. Sample baru memakai standar ini; tekan "Hitung ulang saran tarif" untuk menerapkannya ke sample lama.');
    }

    /** Cara menghitung saran tarif dari sample. */
    public function updateBenchmark(Request $request, ArticlePriceBenchmark $benchmark): RedirectResponse
    {
        $validated = $request->validate([
            'min_samples' => ['required', 'integer', 'min:1', 'max:20'],
            'method' => ['required', 'string', Rule::in(array_keys(OpsewSettings::BENCHMARK_METHODS))],
            'rounding' => ['required', 'integer', Rule::in(OpsewSettings::ROUNDING_OPTIONS)],
            'adjustment_percent' => ['required', 'numeric', 'min:-50', 'max:100'],
            'fallback_hourly_rate' => ['required', 'integer', 'min:1', 'max:10000000'],
        ]);

        $this->settings->saveBenchmark([
            'min_samples' => (int) $validated['min_samples'],
            'method' => $validated['method'],
            'rounding' => (int) $validated['rounding'],
            'adjustment_percent' => (float) $validated['adjustment_percent'],
            'fallback_hourly_rate' => (int) $validated['fallback_hourly_rate'],
        ], $request->user()->id);

        $count = $benchmark->resyncAll();

        return back()->with('status', "Aturan patokan tarif disimpan. Saran tarif {$count} artikel dihitung ulang (tarif resmi tidak berubah).");
    }

    /** Hitung ulang saran tarif semua artikel yang punya sample, mis. setelah standar harian berubah. */
    public function recalculateBenchmarks(Request $request, ArticlePriceBenchmark $benchmark): RedirectResponse
    {
        $count = $benchmark->resyncAll(refreshDailyRates: true);

        return back()->with('status', "Saran tarif {$count} artikel dihitung ulang dengan standar harian terbaru (tarif resmi tidak berubah).");
    }

    /** Lama satu periode gajian (dipakai sebagai usulan rentang saat membuat pencairan). */
    public function updatePayoutPeriod(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'days' => ['required', 'integer', 'min:1', 'max:62'],
            // Periode pencairan makloon (opsional, form lama hanya mengirim periode gaji internal).
            'makloon_days' => ['nullable', 'integer', 'min:1', 'max:62'],
        ]);

        $this->settings->savePayoutPeriodDays((int) $validated['days'], $request->user()->id);

        if (isset($validated['makloon_days'])) {
            $this->settings->saveMakloonPeriodDays((int) $validated['makloon_days'], $request->user()->id);

            return back()->with('status', "Periode disimpan: gaji internal {$validated['days']} hari, makloon {$validated['makloon_days']} hari.");
        }

        return back()->with('status', "Periode gajian disimpan: {$validated['days']} hari.");
    }

    public function updateSlipMessage(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:2000'],
        ]);

        if (! str_contains($validated['text'], '{link}')) {
            throw ValidationException::withMessages(['text' => 'Template harus memuat {link} supaya penjahit bisa membuka slipnya.']);
        }

        $this->settings->saveSlipMessageTemplate($validated['text'], $request->user()->id);

        return back()->with('status', 'Template pesan WA slip gaji disimpan.');
    }
}
