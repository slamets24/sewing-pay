<?php

namespace Tests\Feature\Sewing;

use App\Enums\TailorType;
use App\Models\MakloonPayment;
use App\Models\MakloonPayout;
use App\Models\Pickup;
use App\Models\PickupItem;
use App\Models\SewingDelivery;
use App\Models\Tailor;
use App\Models\WorkOrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Pencairan makloon per periode (seperti gaji internal, tanpa HR) dan statistik khusus makloon. */
class MakloonPayoutTest extends TestCase
{
    use RefreshDatabase, SewingTestHelpers;

    private function pickup(Tailor $tailor, WorkOrderItem $item, int $qty, string $at): PickupItem
    {
        $this->travelTo($at);
        $this->actingAs($this->owner())->post(route('pickups.store'), [
            'tailor_id' => $tailor->id,
            'items' => [['work_order_item_id' => $item->id, 'qty' => $qty]],
        ])->assertSessionHasNoErrors();
        $this->travelBack();

        $pickupItem = PickupItem::query()->latest('id')->firstOrFail();
        Pickup::query()->whereKey($pickupItem->pickup_id)->update(['picked_at' => $at]);

        return $pickupItem->fresh();
    }

    private function deliver(PickupItem $pickupItem, int $qty, string $at): SewingDelivery
    {
        $this->actingAs($this->owner())->post(route('deliveries.store', $pickupItem), ['qty' => $qty])->assertSessionHasNoErrors();
        $delivery = SewingDelivery::query()->latest('id')->firstOrFail();
        $delivery->forceFill(['delivered_at' => $at])->save();

        return $delivery;
    }

    public function test_weekly_payout_has_one_slip_per_makloon_with_setoran_ambilan_and_sisa_di_tangan(): void
    {
        $rinto = $this->tailor(TailorType::Makloon, 'Rinto');
        $internal = $this->tailor(TailorType::Internal, 'Bu Siti');
        $article = $this->article('Arefta', 5000);
        $article->update(['makloon_sewing_rate' => 8000]);
        $item = $this->readyItem(40, $article);

        $pickup = $this->pickup($rinto, $item, 20, '2026-11-28 09:00');
        $this->deliver($pickup, 5, '2026-11-27 10:00');   // sebelum periode: tidak ikut
        $this->deliver($pickup, 10, '2026-11-30 10:00');  // dalam periode
        $internalPickup = $this->pickup($internal, $item, 5, '2026-11-30 09:00');
        $this->deliver($internalPickup, 5, '2026-11-30 11:00'); // penjahit internal: tidak ikut

        $this->actingAs($this->owner())
            ->post(route('makloon-payouts.store'), ['period_start' => '2026-11-29', 'cutoff_date' => '2026-12-05'])
            ->assertRedirect();

        $payout = MakloonPayout::query()->sole();
        $this->assertSame('MK-20261205', $payout->code);
        $slip = $payout->slips()->with('lines')->sole();

        $this->assertSame($rinto->id, $slip->tailor_id);
        $this->assertSame(10, $slip->total_qty);
        $this->assertSame(80000, $slip->gross_amount);
        $this->assertSame(0, $slip->picked_qty); // diambil 28 Nov, di luar periode
        $this->assertSame(5, $slip->holding_qty); // 20 diambil - 15 disetor
        $this->assertCount(1, $slip->lines);
        $this->assertSame('Arefta', $slip->summary['holding'][0]['article']);
        $this->assertSame(80000, $payout->total_amount);

        $this->actingAs($this->owner())->get(route('makloon-payouts.show', $payout))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('MakloonPayouts/Show')
                ->where('slips.0.tailor.name', 'Rinto')
                ->where('slips.0.delivered_qty', 10)
                ->where('slips.0.holding.0.qty', 5));

        // Potongan disimpan dan tetap ada saat dihitung ulang.
        $this->actingAs($this->owner())->patch(route('makloon-slips.update', $slip), ['adjustment_amount' => -5000, 'notes' => 'kancing'])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->owner())->post(route('makloon-payouts.regenerate', $payout))->assertSessionHasNoErrors();
        $slip = $payout->slips()->sole();
        $this->assertSame(75000, $slip->net_amount);
        $this->assertSame('kancing', $slip->notes);

        $this->actingAs($this->owner())->post(route('makloon-slips.paid', $slip))->assertSessionHasNoErrors();
        $this->assertTrue($slip->fresh()->isPaid());
        $this->assertFalse($payout->fresh()->isDraft());

        // Setoran yang sudah dibayar tidak muncul lagi; periode berikutnya mulai sehari setelahnya, 7 hari.
        $this->actingAs($this->owner())->get(route('makloon-payouts.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('MakloonPayouts/Index')
                ->where('nextPeriod.start', '2026-12-06')
                ->where('nextPeriod.end', '2026-12-12')
                ->where('unpaid.amount', 40000) // 5 pcs setoran 27 Nov yang di luar periode
                ->where('unpaid.holding_qty', 5));
    }

    public function test_only_one_draft_and_draft_can_be_deleted_freeing_the_setoran(): void
    {
        $rinto = $this->tailor(TailorType::Makloon, 'Rinto');
        $item = $this->readyItem(10);
        $pickup = $this->pickup($rinto, $item, 10, '2026-12-01 08:00');
        $this->deliver($pickup, 4, '2026-12-01 15:00');

        $this->actingAs($this->owner())->post(route('makloon-payouts.store'), ['period_start' => '2026-11-30', 'cutoff_date' => '2026-12-06']);
        $this->actingAs($this->owner())->post(route('makloon-payouts.store'), ['period_start' => '2026-11-30', 'cutoff_date' => '2026-12-06'])
            ->assertSessionHasErrors('cutoff_date');

        $payout = MakloonPayout::query()->sole();
        $this->actingAs($this->owner())->delete(route('makloon-payouts.destroy', $payout))->assertRedirect(route('makloon-payouts.index'));

        $this->assertSame(0, MakloonPayout::query()->count());
        $this->assertSame(0, MakloonPayment::query()->count());
        $this->assertFalse(SewingDelivery::query()->sole()->makloonPaymentLine()->exists());
    }

    public function test_makloon_period_length_comes_from_settings(): void
    {
        $this->actingAs($this->owner())->put(route('settings.payout-period'), ['days' => 14, 'makloon_days' => 10])->assertSessionHasNoErrors();

        $this->actingAs($this->owner())->get(route('makloon-payouts.index'))
            ->assertInertia(fn (Assert $page) => $page->where('nextPeriod.days', 10));
        $this->actingAs($this->owner())->get(route('payouts.index'))
            ->assertInertia(fn (Assert $page) => $page->where('nextPeriod.days', 14));
    }

    public function test_makloon_statistics_page(): void
    {
        $rinto = $this->tailor(TailorType::Makloon, 'Rinto');
        $article = $this->article('Arefta', 5000);
        $article->update(['makloon_sewing_rate' => 8000]);
        $item = $this->readyItem(20, $article);
        $pickup = $this->pickup($rinto, $item, 12, now()->subDays(3)->toDateTimeString());
        $this->deliver($pickup, 8, now()->subDay()->toDateTimeString());

        $this->actingAs($this->owner())->get(route('makloon-stats.index', ['preset' => '7_days']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('MakloonStats/Index')
                ->where('stats.delivered_qty', 8)
                ->where('stats.delivered_amount', 64000)
                ->where('stats.picked_qty', 12)
                ->where('stats.holding_qty', 4)
                ->where('stats.avg_days', 2)
                ->where('tailors.0.name', 'Rinto')
                ->where('tailors.0.holding.0.qty', 4));
    }
}
