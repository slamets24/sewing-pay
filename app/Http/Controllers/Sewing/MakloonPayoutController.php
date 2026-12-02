<?php

namespace App\Http\Controllers\Sewing;

use App\Actions\Sewing\GenerateMakloonPayoutAction;
use App\Actions\Sewing\ManageMakloonPayoutAction;
use App\Enums\PickupItemStatus;
use App\Enums\TailorType;
use App\Http\Controllers\Controller;
use App\Models\MakloonPayment;
use App\Models\MakloonPayout;
use App\Models\PickupItem;
use App\Models\SewingDelivery;
use App\Presenters\MakloonPayoutPresenter;
use App\Services\Sewing\OpsewSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pencairan makloon per periode, dibuat seperti Gaji Penjahit internal: pilih dari – sampai, sistem menghitung slip
 * per makloon (setoran = bayaran, plus rekap ambilan dan sisa di tangan), lalu tandai dibayar. Tidak lewat hr-azzahra.
 */
class MakloonPayoutController extends Controller
{
    public function __construct(
        private readonly MakloonPayoutPresenter $presenter,
        private readonly ManageMakloonPayoutAction $manage,
    ) {}

    public function index(OpsewSettings $settings): Response
    {
        $payouts = MakloonPayout::query()
            ->withCount(['slips', 'slips as paid_slips_count' => fn ($query) => $query->where('status', MakloonPayment::PAID)])
            ->latest('cutoff_date')
            ->latest('id')
            ->limit(50)
            ->get();

        $unpaid = $this->unpaidDeliveries();

        return Inertia::render('MakloonPayouts/Index', [
            'payouts' => $payouts->map(fn (MakloonPayout $payout) => $this->presenter->summary($payout)),
            'hasDraft' => $payouts->contains(fn (MakloonPayout $payout) => $payout->isDraft()),
            'nextPeriod' => $this->manage->nextPeriod($settings->makloonPeriodDays()),
            'oldestUnpaidDate' => ($oldest = (clone $unpaid)->min('delivered_at')) ? Carbon::parse($oldest)->toDateString() : null,
            'unpaid' => [
                'amount' => (int) (clone $unpaid)->sum('subtotal'),
                'qty' => (int) (clone $unpaid)->sum('qty'),
                'holding_qty' => $this->holdingQty(),
            ],
            'legacyPaymentsCount' => MakloonPayment::query()->whereNull('makloon_payout_id')->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'period_start' => ['nullable', 'date', 'before_or_equal:cutoff_date'],
            'cutoff_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'period_start.before_or_equal' => 'Tanggal mulai harus sebelum atau sama dengan tanggal sampai.',
        ]);

        $payout = $this->manage->create($data['cutoff_date'], $data['period_start'] ?? null, $data['notes'] ?? null, $request->user()->id);

        return Redirect::route('makloon-payouts.show', $payout)->with('status', "Draft pencairan makloon {$payout->code} dibuat.");
    }

    public function show(MakloonPayout $makloonPayout): Response
    {
        $makloonPayout->load(['slips' => fn ($query) => $query->with(['tailor', 'lines'])->orderBy('id')])
            ->loadCount(['slips', 'slips as paid_slips_count' => fn ($query) => $query->where('status', MakloonPayment::PAID)]);

        return Inertia::render('MakloonPayouts/Show', [
            'payout' => $this->presenter->summary($makloonPayout),
            'slips' => $makloonPayout->slips
                ->sortBy(fn (MakloonPayment $slip) => $slip->tailor->name)
                ->values()
                ->map(fn (MakloonPayment $slip) => $this->presenter->slip($slip)),
        ]);
    }

    public function regenerate(MakloonPayout $makloonPayout, GenerateMakloonPayoutAction $generate): RedirectResponse
    {
        $generate->execute($makloonPayout);

        return Redirect::back()->with('status', 'Draft pencairan makloon dihitung ulang.');
    }

    public function markAllPaid(MakloonPayout $makloonPayout): RedirectResponse
    {
        $this->manage->markAllPaid($makloonPayout);

        return Redirect::back()->with('status', 'Semua slip makloon ditandai dibayar.');
    }

    public function destroy(MakloonPayout $makloonPayout): RedirectResponse
    {
        $this->manage->deleteDraft($makloonPayout);

        return Redirect::route('makloon-payouts.index')->with('status', 'Draft pencairan makloon dihapus.');
    }

    public function updateSlip(Request $request, MakloonPayment $makloonPayment): RedirectResponse
    {
        $data = $request->validate([
            'adjustment_amount' => ['nullable', 'integer', 'min:-100000000', 'max:100000000'],
            'notes' => ['nullable', 'string', 'max:500'],
            'payment_method' => ['nullable', 'string', 'in:transfer,cash'],
        ]);

        $this->manage->adjust($makloonPayment, $data);

        return Redirect::back()->with('status', 'Penyesuaian slip disimpan.');
    }

    public function markSlipPaid(MakloonPayment $makloonPayment): RedirectResponse
    {
        $this->manage->markPaid($makloonPayment);

        return Redirect::back()->with('status', "Slip {$makloonPayment->tailor->name} ditandai dibayar.");
    }

    /** @return Builder<SewingDelivery> */
    private function unpaidDeliveries(): Builder
    {
        return SewingDelivery::query()
            ->where('is_payable', true)
            ->whereDoesntHave('makloonPaymentLine')
            ->whereHas('tailor', fn ($query) => $query->where('type', TailorType::Makloon->value));
    }

    private function holdingQty(): int
    {
        return (int) PickupItem::query()
            ->where('status', PickupItemStatus::Open->value)
            ->whereHas('tailor', fn ($query) => $query->where('type', TailorType::Makloon->value))
            ->selectRaw('COALESCE(SUM(CASE WHEN qty > delivered_qty THEN qty - delivered_qty ELSE 0 END), 0) as holding')
            ->value('holding');
    }
}
