<?php

namespace Tests\Feature\Sewing;

use App\Models\TailorAttendance;
use App\Services\Sewing\MealAllowancePolicy;
use App\Services\Sewing\OpsewSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TailorAttendanceTest extends TestCase
{
    use RefreshDatabase, SewingTestHelpers;

    public function test_admin_and_superadmin_can_view_attendance_sheet(): void
    {
        $admin = $this->warehouseAdmin();
        $tailor = $this->tailor(name: 'Bu Siti');

        $this->actingAs($admin)
            ->get(route('attendances.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Attendance/Index')
                ->has('rows', 1)
                ->where('rows.0.tailor_name', 'Bu Siti')
                ->has('mealSettings.tiers')
                ->where('workingHourOptions', [9, 10, 11, 12])
                ->where('defaultWorkingHours', 9)
                ->where('canManageSettings', false));
    }

    public function test_admin_can_store_and_update_tailor_attendance(): void
    {
        $admin = $this->warehouseAdmin();
        $tailor = $this->tailor(name: 'Bu Siti');
        $today = today()->toDateString();

        $this->actingAs($admin)
            ->post(route('attendances.store'), [
                'tailor_id' => $tailor->id,
                'date' => $today,
                'status' => 'present',
                'clock_in' => '08:00',
                'clock_out' => '17:00',
                'working_hours' => 9,
                'note' => 'Hadir tepat waktu',
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $attendance = TailorAttendance::query()->where('tailor_id', $tailor->id)->first();
        $this->assertNotNull($attendance);
        $this->assertSame(9, $attendance->working_hours);
        // Tanpa tanggal masuk: tingkat masa kerja pertama (25.000), tidak tergantung jam kerja.
        $this->assertSame(25_000, $attendance->meal_allowance);
        $this->assertSame('present', $attendance->status);
        $this->assertSame('Hadir tepat waktu', $attendance->note);

        // Lembur ke 10 jam: jam kerja berubah, uang makan tetap per masa kerja.
        $this->actingAs($admin)
            ->post(route('attendances.store'), [
                'tailor_id' => $tailor->id,
                'date' => $today,
                'status' => 'present',
                'clock_in' => '08:00',
                'clock_out' => '18:00',
                'working_hours' => 10,
                'note' => 'Lembur 1 jam',
            ])
            ->assertRedirect();

        $attendance->refresh();
        $this->assertSame(10, $attendance->working_hours);
        $this->assertSame(25_000, $attendance->meal_allowance);
    }

    public function test_admin_can_batch_mark_all_internal_tailors_present(): void
    {
        $admin = $this->warehouseAdmin();
        $t1 = $this->tailor(name: 'Bu Siti');
        $t2 = $this->tailor(name: 'Pak Darto');
        $today = today()->toDateString();

        $this->actingAs($admin)
            ->post(route('attendances.batch'), [
                'date' => $today,
                'working_hours' => 9,
            ])
            ->assertRedirect();

        $this->assertSame(2, TailorAttendance::query()->whereDate('date', $today)->where('status', 'present')->count());
        $this->assertSame(25_000, TailorAttendance::query()->where('tailor_id', $t1->id)->value('meal_allowance'));
    }

    public function test_working_hours_follow_the_settings_page(): void
    {
        $admin = $this->warehouseAdmin();
        $tailor = $this->tailor(name: 'Bu Siti');
        $payload = ['tailor_id' => $tailor->id, 'date' => today()->toDateString(), 'status' => 'present', 'working_hours' => 13];

        $this->actingAs($admin)->post(route('attendances.store'), $payload)->assertSessionHasErrors('working_hours');

        app(OpsewSettings::class)->saveWorkHours([
            'options' => [['hours' => 8, 'daily_rate' => 200_000], ['hours' => 13, 'daily_rate' => 340_000]],
            'default_hours' => 8,
        ], $admin->id);
        app()->forgetScopedInstances();

        $this->actingAs($admin)->post(route('attendances.store'), $payload)->assertSessionHasNoErrors();
        $this->assertSame(13, TailorAttendance::query()->where('tailor_id', $tailor->id)->value('working_hours'));

        $this->actingAs($admin)
            ->get(route('attendances.index'))
            ->assertInertia(fn ($page) => $page->where('workingHourOptions', [8, 13])->where('defaultWorkingHours', 8));
    }

    public function test_target_day_needs_clock_times_and_cuts_the_meal_when_missed(): void
    {
        $admin = $this->warehouseAdmin();
        $tailor = $this->tailor(name: 'Bu Siti');
        $today = today()->toDateString();

        app(MealAllowancePolicy::class)->save([
            'tiers' => [['min_years' => 0, 'amount' => 25_000, 'target_deduction' => 0]],
            'target_start' => '07:00',
            'target_end' => '19:00',
        ], $admin->id);
        $this->actingAs($admin)->post(route('attendances.target-day.save'), ['date' => $today, 'start_time' => '07:00', 'end_time' => '19:00'])->assertSessionHasNoErrors();

        $payload = ['tailor_id' => $tailor->id, 'date' => $today, 'status' => 'present', 'working_hours' => 12];

        $this->actingAs($admin)->post(route('attendances.store'), $payload)->assertSessionHasErrors('clock_in');
        $this->assertSame(0, TailorAttendance::query()->count());

        $this->actingAs($admin)->post(route('attendances.store'), $payload + ['clock_in' => '07:00', 'clock_out' => '16:00'])->assertSessionHasNoErrors();
        // Target 12 jam, hadir 9 jam: 25.000 − (25.000 ÷ 12 × 3) = 18.750.
        $this->assertSame(18_750, TailorAttendance::query()->where('tailor_id', $tailor->id)->value('meal_allowance'));
        $this->assertSame(9, TailorAttendance::query()->where('tailor_id', $tailor->id)->value('working_hours'));

        // Contoh dari lapangan: 30.000, target 12 jam, hadir 10 jam → 25.000.
        $policy = app(MealAllowancePolicy::class);
        $targetDay = $policy->targetDayOn($today);
        $this->assertSame(5_000, $policy->targetDeduction(30_000, $targetDay, '07:00', '17:00'));
        $this->assertSame(0, $policy->targetDeduction(30_000, $targetDay, '07:00', '19:00'));

        // Izin tetap boleh tanpa jam.
        $this->actingAs($admin)->post(route('attendances.store'), ['status' => 'permission'] + $payload)->assertSessionHasNoErrors();
    }
}
