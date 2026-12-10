<?php

namespace Tests\Feature\Sewing;

use App\Models\Tailor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TailorSewingCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_sewing_code_is_saved_uppercase_and_must_be_unique(): void
    {
        $admin = User::factory()->superadmin()->create();
        $payload = ['code' => 'PNJ-001', 'name' => 'Budi', 'type' => 'internal', 'sewing_code' => ' j07 '];

        $this->actingAs($admin)->post(route('tailors.store'), $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('tailors', ['code' => 'PNJ-001', 'sewing_code' => 'J07']);

        $this->actingAs($admin)
            ->post(route('tailors.store'), [...$payload, 'code' => 'PNJ-002', 'name' => 'Ani', 'sewing_code' => 'J07'])
            ->assertSessionHasErrors('sewing_code');

        $budi = Tailor::where('code', 'PNJ-001')->firstOrFail();
        $this->actingAs($admin)
            ->patch(route('tailors.update', $budi), [...$payload, 'sewing_code' => ''])
            ->assertSessionHasNoErrors();
        $this->assertNull($budi->fresh()->sewing_code);
    }
}
