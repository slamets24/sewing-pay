<?php

namespace App\Http\Controllers\Sewing;

use App\Actions\Sewing\CreatePayoutAction;
use App\Actions\Sewing\GeneratePayoutAction;
use App\Actions\Sewing\ManagePayoutSlipAction;
use App\Actions\Sewing\SubmitPayoutToHrAction;
use App\Enums\PayoutStatus;
use App\Enums\RevisionStatus;
use App\Enums\RevisionType;
use App\Enums\TailorType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sewing\UpdatePayoutSlipRequest;
use App\Models\Payout;
use App\Models\PayoutSlip;
use App\Models\Revision;
use App\Models\SewingDelivery;
use App\Models\TailorAttendance;
use App\Presenters\PayoutPresenter;
use App\Services\Sewing\OpsewSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class PayoutController extends Controller
{
    public function __construct(private readonly PayoutPresenter $presenter) {}

    public function index(CreatePayoutAction $createPayout, OpsewSettings $settings): Response
    {
        $payouts = Payout::query()
            ->withCount(['slips', 'slips as paid_slips_count' => fn ($query) => $query->where('status', PayoutStatus::Paid->value)])
            ->latest('cutoff_date')
            ->latest('id')
            ->limit(50)
            ->get();

        return Inertia::render('Payouts/Index', [
            'payouts' => $payouts->map(fn (Payout $payout) => $this->presenter->summary($payout)),
            'hasDraft' => $payouts->contains(fn (Payout $payout) => $payout->isDraft()),
            // Usulan rentang gajian berikutnya (dari – sampai), lama periode diatur di Pengaturan.
            'nextPeriod' => $createPayout->nextPeriod($settings->payoutPeriodDays()),
            // Pekerjaan belum dibayar paling lama, supaya tidak tertinggal kalau tanggal mulai digeser.
            'oldestUnpaidDate' => $this->oldestUnpaidDate(),
            'unpaid' => [
                'delivery_amount' => (int) SewingDelivery::query()->where('is_payable', true)->whereDoesntHave('slipLine')->sum('subtotal'),
                'delivery_qty' => (int) SewingDelivery::query()->where('is_payable', true)->whereDoesntHave('slipLine')->sum('qty'),
                'revision_amount' => (int) Revision::query()
                    ->where('type', RevisionType::Material->value)
                    ->where('status', RevisionStatus::Done->value)
                    ->whereDoesntHave('slipLine')
                    ->sum('subtotal'),
            ],
        ]);
    }

    public function store(Request $request, CreatePayoutAction $createPayout): RedirectResponse
    {
        $data = $request->validate([
            // Kosong = semua pekerjaan belum dibayar sampai tanggal batas (cara lama).
            'period_start' => ['nullable', 'date', 'before_or_equal:cutoff_date'],
            'cutoff_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'period_start.before_or_equal' => 'Tanggal mulai harus sebelum atau sama dengan tanggal sampai.',
        ]);

        $payout = $createPayout->execute($data['cutoff_date'], $data['notes'] ?? null, $request->user()->id, $data['period_start'] ?? null);

        return $this->withHrWarnings(
            Redirect::route('payouts.show', $payout)->with('status', "Draft pencairan {$payout->code} dibuat."),
            $createPayout->warnings(),
        );
    }

    private function oldestUnpaidDate(): ?string
    {
        $dates = collect([
            SewingDelivery::query()->where('is_payable', true)->whereDoesntHave('slipLine')
                ->whereHas('tailor', fn ($query) => $query->where('type', TailorType::Internal->value))->min('delivered_at'),
            Revision::query()->where('type', RevisionType::Material->value)->where('status', RevisionStatus::Done->value)->where('subtotal', '>', 0)->whereDoesntHave('slipLine')
                ->whereHas('tailor', fn ($query) => $query->where('type', TailorType::Internal->value))->min('completed_at'),
            TailorAttendance::query()->where('status', 'present')->where('meal_allowance', '>', 0)->whereDoesntHave('slipLine')
                ->whereHas('tailor', fn ($query) => $query->where('type', TailorType::Internal->value))->min('date'),
        ])->filter()->map(fn ($date) => Carbon::parse($date)->toDateString());

        return $dates->min();
    }

    public function show(Payout $payout): Response
    {
        $payout->load(['slips' => fn ($query) => $query->orderBy('invoice_number'), 'slips.tailor', 'slips.lines', 'slips.payout'])
            ->loadCount(['slips', 'slips as paid_slips_count' => fn ($query) => $query->where('status', PayoutStatus::Paid->value)]);

        return Inertia::render('Payouts/Show', [
            'payout' => $this->presenter->summary($payout),
            'slips' => $payout->slips->map(fn (PayoutSlip $slip) => $this->presenter->slip($slip)),
        ]);
    }

    public function regenerate(Payout $payout, GeneratePayoutAction $generate): RedirectResponse
    {
        $generate->execute($payout);

        return $this->withHrWarnings(Redirect::back()->with('status', 'Draft pencairan dihitung ulang.'), $generate->warnings);
    }

    public function submitToHr(Request $request, Payout $payout, SubmitPayoutToHrAction $submit): RedirectResponse
    {
        $submit->execute($payout, $request->user()?->name);

        return Redirect::back()->with('status', "Pencairan {$payout->code} dikirim ke HR. Slip bisa dibayar setelah HR acc.");
    }

    public function markAllPaid(Payout $payout, ManagePayoutSlipAction $slips): RedirectResponse
    {
        $slips->markAllPaid($payout);

        return Redirect::back()->with('status', 'Semua slip ditandai dibayar.');
    }

    public function destroy(Payout $payout, ManagePayoutSlipAction $slips): RedirectResponse
    {
        $slips->deleteDraft($payout);

        return Redirect::route('payouts.index')->with('status', 'Draft pencairan dihapus.');
    }

    public function forceDestroy(Request $request, Payout $payout, ManagePayoutSlipAction $slips): RedirectResponse
    {
        $confirm = (string) $request->validate(['confirm_code' => ['required', 'string']])['confirm_code'];

        $slips->forceDelete($payout, $confirm, $request->user()?->id);

        return Redirect::route('payouts.index')->with('status', "Pencairan {$payout->code} dihapus total. Setoran di dalamnya kembali belum dibayar dan bisa dihitung di pencairan baru.");
    }

    public function updateSlip(UpdatePayoutSlipRequest $request, PayoutSlip $slip, ManagePayoutSlipAction $slips): RedirectResponse
    {
        $slips->adjust($slip, $request->validated());

        return Redirect::back()->with('status', 'Bonus/potongan disimpan.');
    }

    public function markSlipPaid(PayoutSlip $slip, ManagePayoutSlipAction $slips): RedirectResponse
    {
        $slips->markPaid($slip);

        return Redirect::back()->with('status', 'Slip ditandai dibayar.');
    }

    /**
     * @param  list<string>  $warnings
     */
    private function withHrWarnings(RedirectResponse $redirect, array $warnings): RedirectResponse
    {
        return $warnings === [] ? $redirect : $redirect->with('error', implode(' ', $warnings));
    }
}
