<?php

namespace App\Http\Controllers\Sewing;

use App\Actions\Sewing\PullHrAttendancesAction;
use App\Enums\Ability;
use App\Enums\TailorType;
use App\Http\Controllers\Controller;
use App\Models\Tailor;
use App\Models\TailorAttendance;
use App\Models\TargetDay;
use App\Services\Sewing\MealAllowancePolicy;
use App\Services\Sewing\OpsewSettings;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TailorAttendanceController extends Controller
{
    public function __construct(
        private readonly MealAllowancePolicy $mealPolicy,
        private readonly OpsewSettings $settings,
    ) {}

    public function index(Request $request): Response
    {
        $date = $this->safeDate($request->query('date'));
        $targetDay = $this->mealPolicy->targetDayOn($date);

        $internalTailors = Tailor::query()
            ->where('is_active', true)
            ->where('type', 'internal')
            ->orderBy('name')
            ->get();

        $attendances = TailorAttendance::query()
            ->whereDate('date', $date)
            ->get()
            ->keyBy('tailor_id');

        $rows = $internalTailors->map(function (Tailor $tailor) use ($attendances, $date, $targetDay) {
            /** @var TailorAttendance|null $attendance */
            $attendance = $attendances->get($tailor->id);
            $tier = $this->mealPolicy->tierFor($tailor, $date);

            return [
                'id' => $attendance?->id,
                'tailor_id' => $tailor->id,
                'tailor_name' => $tailor->name,
                'tailor_code' => $tailor->code,
                'date' => $date,
                'clock_in' => $attendance?->clock_in ? substr($attendance->clock_in, 0, 5) : null,
                'clock_out' => $attendance?->clock_out ? substr($attendance->clock_out, 0, 5) : null,
                'working_hours' => $attendance?->working_hours ?? $this->settings->defaultWorkingHours(),
                'meal_allowance' => $attendance?->meal_allowance
                    ?? $this->mealPolicy->amountFor($tailor, $date, 'present', $targetDay?->startClock(), $targetDay?->endClock(), $targetDay),
                'meal_rule' => [
                    'amount' => $tier['amount'],
                    'target_deduction' => $tier['target_deduction'],
                    'tenure_label' => $tailor->joined_at ? $tailor->tenureLabel() : null,
                ],
                'status' => $attendance?->status ?? 'present',
                'is_self_clocked' => $attendance?->is_self_clocked ?? false,
                'is_recorded' => $attendance !== null,
                'note' => $attendance?->note ?? '',
            ];
        });

        $recordedPresent = $rows->where('is_recorded', true)->where('status', 'present');
        $recordedCount = $recordedPresent->count();
        $totalAllowance = $recordedPresent->sum('meal_allowance');
        $permissionCount = $rows->where('is_recorded', true)->whereIn('status', ['permission', 'sick'])->count();
        $unrecordedCount = $rows->where('is_recorded', false)->count();

        return Inertia::render('Attendance/Index', [
            'date' => $date,
            'rows' => $rows->values()->all(),
            'summary' => [
                'present_count' => $recordedCount,
                'total_allowance' => $totalAllowance,
                'permission_count' => $permissionCount,
                'unrecorded_count' => $unrecordedCount,
                'total_internal' => $internalTailors->count(),
            ],
            'mealSettings' => $this->mealPolicy->settings(),
            'targetDay' => $targetDay ? [
                'start' => $targetDay->startClock(),
                'end' => $targetDay->endClock(),
                'note' => $targetDay->note,
            ] : null,
            // Aturan uang makan & jam kerja diubah dari menu Pengaturan (ability settings.manage).
            'canManageSettings' => (bool) $request->user()?->can(Ability::SettingsManage->value),
            'workingHourOptions' => $this->settings->workHourValues(),
            'defaultWorkingHours' => $this->settings->defaultWorkingHours(),
        ]);
    }

    public function storeOrUpdate(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'tailor_id' => ['required', 'integer', Rule::exists('tailors', 'id')->where('type', TailorType::Internal->value)],
            'date' => ['required', 'date'],
            'clock_in' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'clock_out' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'working_hours' => ['required', 'integer', Rule::in($this->settings->workHourValues())],
            'meal_allowance' => ['nullable', 'integer', 'min:0'],
            'status' => ['required', 'string', 'in:present,permission,sick,alpha,off'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'tailor_id.exists' => 'Absensi hanya untuk penjahit internal.',
        ]);

        $date = Carbon::parse($validated['date'])->toDateString();
        // Jam masuk & pulang diisi: jam kerja aktual dihitung dari situ (dipakai harga sample).
        $workingHours = filled($validated['clock_in'] ?? null) && filled($validated['clock_out'] ?? null)
            ? TailorAttendance::determineWorkingHours($validated['clock_in'], $validated['clock_out'])
            : (int) $validated['working_hours'];
        $targetDay = $this->mealPolicy->targetDayOn($date);

        // Hari target: potongan uang makan dihitung dari jam masuk/pulang, jadi keduanya wajib diisi.
        if ($targetDay && $validated['status'] === 'present' && (blank($validated['clock_in'] ?? null) || blank($validated['clock_out'] ?? null))) {
            throw ValidationException::withMessages([
                'clock_in' => "Hari target {$targetDay->startClock()}–{$targetDay->endClock()}: isi jam masuk dan jam pulang dulu.",
            ]);
        }

        if ($validated['status'] !== 'present') {
            $mealAllowance = 0;
        } elseif (isset($validated['meal_allowance']) && $validated['meal_allowance'] !== null) {
            $mealAllowance = (int) $validated['meal_allowance'];
        } else {
            $mealAllowance = $this->mealPolicy->amountFor(
                Tailor::query()->findOrFail($validated['tailor_id']),
                $date,
                'present',
                ($validated['clock_in'] ?? null) ?: null,
                ($validated['clock_out'] ?? null) ?: null,
                $targetDay,
            );
        }

        $attendance = TailorAttendance::query()
            ->where('tailor_id', $validated['tailor_id'])
            ->whereDate('date', $date)
            ->first();

        $wasOnDraftSlip = false;
        if ($attendance) {
            $slip = $attendance->slipLine?->slip;
            if ($slip?->isPaid()) {
                throw ValidationException::withMessages([
                    'attendance' => 'Absensi ini sudah dibayar di slip '.$slip->invoice_number.', jadi tidak bisa diubah lagi.',
                ]);
            }
            $wasOnDraftSlip = $slip !== null;

            $attendance->update([
                'clock_in' => ($validated['clock_in'] ?? null) ?: null,
                'clock_out' => ($validated['clock_out'] ?? null) ?: null,
                'working_hours' => $workingHours,
                'meal_allowance' => $mealAllowance,
                'status' => $validated['status'],
                'note' => ($validated['note'] ?? null) ?: null,
                'created_by' => $request->user()->id,
            ]);
        } else {
            TailorAttendance::query()->create([
                'tailor_id' => $validated['tailor_id'],
                'date' => $date,
                'clock_in' => ($validated['clock_in'] ?? null) ?: null,
                'clock_out' => ($validated['clock_out'] ?? null) ?: null,
                'working_hours' => $workingHours,
                'meal_allowance' => $mealAllowance,
                'status' => $validated['status'],
                'note' => ($validated['note'] ?? null) ?: null,
                'created_by' => $request->user()->id,
            ]);
        }

        if ($wasOnDraftSlip) {
            return back()->with('status', 'Absensi disimpan. Absensi ini sudah ada di draft gaji, jadi tekan "Hitung ulang" di draft itu supaya nominalnya ikut berubah.');
        }

        // The attendance page saves on every tap and shows "Tersimpan" inline, so it asks for no toast.
        return $request->boolean('quiet') ? back() : back()->with('status', 'Absensi berhasil disimpan.');
    }

    public function batchPresent(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date'],
            'working_hours' => ['nullable', 'integer', Rule::in($this->settings->workHourValues())],
        ]);

        $date = Carbon::parse($validated['date'])->toDateString();
        $hours = (int) ($validated['working_hours'] ?? $this->settings->defaultWorkingHours());
        $targetDay = $this->mealPolicy->targetDayOn($date);
        $clockIn = $targetDay?->startClock() ?? '08:00';
        // Jam pulang bawaan = jam masuk 08:00 + jam kerja (9 jam -> 17:00).
        $clockOut = $targetDay?->endClock() ?? Carbon::parse('08:00')->addHours($hours)->format('H:i');

        $tailors = Tailor::query()->where('is_active', true)->where('type', 'internal')->get();

        foreach ($tailors as $tailor) {
            TailorAttendance::query()->firstOrCreate(
                ['tailor_id' => $tailor->id, 'date' => $date],
                [
                    'clock_in' => $clockIn,
                    'clock_out' => $clockOut,
                    'working_hours' => $targetDay ? TailorAttendance::determineWorkingHours($clockIn, $clockOut) : $hours,
                    'meal_allowance' => $this->mealPolicy->amountFor($tailor, $date, 'present', $clockIn, $clockOut, $targetDay),
                    'status' => 'present',
                    'is_self_clocked' => false,
                    'created_by' => $request->user()->id,
                ]
            );
        }

        return back()->with('status', "Semua penjahit internal ditandai hadir {$clockIn}–{$clockOut}. Uang makan mengikuti masa kerja masing-masing.");
    }

    /**
     * Tombol "Tarik dari HR": ambil absensi penjahit dari hr-azzahra untuk rentang tanggal, langsung saat diklik.
     */
    public function pullFromHr(Request $request, PullHrAttendancesAction $pull): RedirectResponse
    {
        $validated = $request->validate([
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
        ]);

        $dateFrom = Carbon::parse($validated['date_from'])->toDateString();
        $dateTo = Carbon::parse($validated['date_to'])->toDateString();

        if (Carbon::parse($dateFrom)->diffInDays(Carbon::parse($dateTo)) > 62) {
            throw ValidationException::withMessages(['date_from' => 'Rentang tarik absensi maksimal 62 hari.']);
        }

        try {
            $result = $pull->execute($dateFrom, $dateTo, $request->user()->id);
        } catch (\Throwable $exception) {
            return back()->with('error', 'Gagal menarik absensi dari HR: '.$exception->getMessage());
        }

        $notes = array_filter([
            $result['skipped_paid'] > 0 ? "{$result['skipped_paid']} sudah dibayar jadi tidak diubah" : null,
            $result['unmatched'] > 0 ? "{$result['unmatched']} karyawan HR belum terhubung ke penjahit (jalankan Sinkron HR)" : null,
            $result['on_draft_slip'] > 0 ? "{$result['on_draft_slip']} ada di draft gaji, tekan \"Hitung ulang\" di draft itu" : null,
        ]);

        return back()->with('status', "Absensi HR ditarik: {$result['created']} baru, {$result['updated']} diperbarui".($notes !== [] ? ' · '.implode(' · ', $notes) : '').'.');
    }

    /**
     * Tandai tanggal sebagai hari target (atau ubah jamnya), lalu hitung ulang uang makan tanggal itu.
     */
    public function saveTargetDay(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'end_time.after' => 'Jam selesai harus setelah jam mulai.',
        ]);

        $date = Carbon::parse($validated['date'])->toDateString();

        TargetDay::query()->updateOrCreate(['date' => $date], [
            'start_time' => $validated['start_time'],
            'end_time' => $validated['end_time'],
            'note' => $validated['note'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        return back()->with('status', $this->recalculatedMessage("Tanggal {$date} ditandai hari target {$validated['start_time']}–{$validated['end_time']}", $this->mealPolicy->recalculateUnpaid($date)));
    }

    public function removeTargetDay(Request $request): RedirectResponse
    {
        $date = Carbon::parse((string) $request->validate(['date' => ['required', 'date']])['date'])->toDateString();

        TargetDay::query()->whereDate('date', $date)->delete();

        return back()->with('status', $this->recalculatedMessage("Hari target {$date} dibatalkan", $this->mealPolicy->recalculateUnpaid($date)));
    }

    /**
     * @param  array{updated: int, on_draft_slip: int}  $result
     */
    private function recalculatedMessage(string $prefix, array $result): string
    {
        $draftNote = $result['on_draft_slip'] > 0 ? " {$result['on_draft_slip']} di antaranya ada di draft gaji, tekan \"Hitung ulang\" di draft itu." : '';

        return "{$prefix}. Uang makan {$result['updated']} absensi yang belum dibayar ikut disesuaikan.{$draftNote}";
    }

    public function destroy(TailorAttendance $attendance): RedirectResponse
    {
        $slip = $attendance->slipLine?->slip;
        if ($slip) {
            throw ValidationException::withMessages([
                'attendance' => $slip->isPaid()
                    ? 'Absensi ini sudah dibayar di slip '.$slip->invoice_number.', jadi tidak bisa dihapus.'
                    : 'Absensi ini sudah masuk draft gaji. Hapus draft gaji itu dulu.',
            ]);
        }

        $attendance->delete();

        return back()->with('status', 'Catatan absensi dihapus.');
    }

    private function safeDate(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return today()->toDateString();
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return today()->toDateString();
        }
    }
}
