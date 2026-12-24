<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\DspPlan;
use App\Models\User;
use App\Services\LegacyDprExcelImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class WingPeriodDurationAndA4PortraitPdfTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 19, 10, 0, 0, 'Asia/Kolkata'));
        app(LegacyDprExcelImporter::class)->ensureTopologyAndBaseAccounts();
    }

    public function test_global_and_per_wing_default_period_minutes_and_dsp_resolution(): void
    {
        $superAdmin = User::query()->where('email', 'pandey@pcp.edu')->firstOrFail();
        $parc = Campus::query()->where('code', 'PARC')->firstOrFail();
        $pirc = Campus::query()->where('code', 'PIRC')->firstOrFail();

        Sanctum::actingAs($superAdmin);

        // Save global default 75 min and PARC wing override 60 min (PIRC inherits global 75)
        $this->putJson('/api/v1/admin/settings', [
            'lunch_window_start' => '13:00',
            'lunch_window_end' => '13:40',
            'mid_break_max_minutes' => 40,
            'lunch_break_late_alert_minutes' => 5,
            'single_class_late_flag_minutes' => 5,
            'weekly_late_days_threshold' => 3,
            'weekly_late_total_minutes_threshold' => 8,
            'default_period_minutes' => 75,
            'wing_policies' => [
                [
                    'campus_id' => $parc->id,
                    'lunch_window_start' => '13:15',
                    'lunch_window_end' => '13:55',
                    'default_period_minutes' => 60,
                ],
                [
                    'campus_id' => $pirc->id,
                    'lunch_window_start' => null,
                    'lunch_window_end' => null,
                    'default_period_minutes' => null,
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.default_period_minutes', 75);

        // Bootstrap reflects global 75 and wing effective 60 / 75
        $boot = $this->getJson('/api/v1/meta/bootstrap')->assertOk()->json('data');
        $this->assertSame(75, $boot['default_period_minutes']);
        $campusesByCode = collect($boot['campuses'])->keyBy('code');
        $this->assertSame(60, $campusesByCode['PARC']['effective_default_period_minutes']);
        $this->assertSame(75, $campusesByCode['PIRC']['effective_default_period_minutes']);

        // Updating ONLY default_period_minutes via /ocs/wing-lunch preserves existing wing lunch window
        $this->putJson('/api/v1/ocs/wing-lunch', [
            'campus_id' => $parc->id,
            'default_period_minutes' => 50,
        ])
            ->assertOk()
            ->assertJsonPath('data.lunch_window_start', '13:15')
            ->assertJsonPath('data.lunch_window_end', '13:55')
            ->assertJsonPath('data.effective_default_period_minutes', 50);

        // DSP schedule preview uses wing override when no OCS classes exist
        $this->getJson("/api/v1/governance/dsp/schedule-preview?campus_id={$parc->id}&batch_display=NEW-BATCH&subject=Physics&start_date=2026-12-21")
            ->assertOk()
            ->assertJsonPath('data.avg_minutes_per_class', 50)
            ->assertJsonPath('data.configured_default_minutes', 50)
            ->assertJsonPath('data.global_default_minutes', 75)
            ->assertJsonPath('data.is_wing_period_override', true)
            ->assertJsonPath('data.source', 'WING_POLICY_DEFAULT');

        // DSP plan created without explicit default_minutes_per_lecture inherits wing override (50m)
        $planRes = $this->postJson('/api/v1/governance/dsp', [
            'campus_id' => $parc->id,
            'batch_display' => 'NEW-BATCH',
            'subject' => 'Physics',
            'title' => 'Wing Default Period Test',
            'start_date' => '2026-12-21',
            'lectures' => [
                ['lecture_no' => 1, 'topic_name' => 'Kinematics', 'planned_sessions' => 2],
            ],
        ])->assertCreated();

        $plan = DspPlan::query()->with('lectures')->findOrFail((int) $planRes->json('data.id'));
        $this->assertSame(50, (int) $plan->default_minutes_per_lecture);
        $this->assertSame(100, (int) $plan->lectures->first()->planned_minutes);

        // Resetting wing period duration back to null inherits global 75m
        $this->putJson('/api/v1/ocs/wing-lunch', [
            'campus_id' => $parc->id,
            'default_period_minutes' => null,
        ])
            ->assertOk()
            ->assertJsonPath('data.effective_default_period_minutes', 75);
    }

    public function test_key_pdf_endpoints_render_a4_portrait_mediabox(): void
    {
        $superAdmin = User::query()->where('email', 'pandey@pcp.edu')->firstOrFail();
        Sanctum::actingAs($superAdmin);

        $endpoints = [
            '/api/v1/ocs/master-pdf?division_id=ALL&all=1&date=2026-12-19',
            '/api/v1/reports/master-pdf?scope=ALL&date_from=2026-12-19&date_to=2026-12-19',
            '/api/v1/reports/floor-building-pdf?date_from=2026-12-19&date_to=2026-12-19',
        ];

        foreach ($endpoints as $url) {
            $res = $this->get($url)->assertOk();
            $bin = (string) $res->getContent();
            $this->assertStringStartsWith('%PDF-', $bin, "Invalid PDF binary for {$url}");
            $matched = preg_match('/\/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+([0-9.]+)\s+([0-9.]+)\s*\]/', $bin, $m);
            $this->assertSame(1, $matched, "Missing MediaBox for {$url}");
            $this->assertEqualsWithDelta(595.28, (float) $m[1], 0.5, "Expected A4 portrait width for {$url}");
            $this->assertEqualsWithDelta(841.89, (float) $m[2], 0.5, "Expected A4 portrait height for {$url}");
        }
    }
}
