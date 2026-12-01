<?php

namespace Tests\Feature\Sewing;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WorkOrderWaReportTest extends TestCase
{
    use RefreshDatabase, SewingTestHelpers;

    public function test_article_lines_carry_the_brand_for_the_per_brand_wa_report(): void
    {
        $article = $this->article('Aviri');
        $article->update(['brand_name' => 'Loka']);
        $item = $this->readyItem(5, $article);

        $this->actingAs($this->owner())->get(route('work-orders.index', ['status' => 'all']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('workOrders.0.id', $item->work_order_id)
                ->where('workOrders.0.article_lines.0.name', 'Aviri')
                ->where('workOrders.0.article_lines.0.brand', 'Loka'));
    }

    public function test_brand_spelled_differently_is_shown_with_its_newest_spelling(): void
    {
        $old = $this->article('Aviri');
        $old->forceFill(['brand_name' => 'Boeboe', 'updated_at' => now()->subMonth()])->saveQuietly();
        $new = $this->article('Arefta');
        $new->forceFill(['brand_name' => ' BoeBoe ', 'updated_at' => now()])->saveQuietly();
        $oldItem = $this->readyItem(5, $old);
        $this->readyItem(5, $new);

        $this->actingAs($this->owner())->get(route('work-orders.index', ['status' => 'all']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('workOrders', fn ($workOrders) => collect($workOrders)
                    ->flatMap(fn ($workOrder) => collect($workOrder['article_lines'])->pluck('brand'))
                    ->unique()->values()->all() === ['BoeBoe'])
                ->where('workOrders', fn ($workOrders) => collect($workOrders)->contains('id', $oldItem->work_order_id)));
    }
}
