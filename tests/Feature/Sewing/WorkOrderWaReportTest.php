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
}
