<?php

namespace Tests\Feature;

use App\Models\IsuStrategis;
use App\Models\IsuStrategisTracking;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class TrackingControllerTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_pending_freezes_actual_duration_and_resuming_continues_the_same_count(): void
    {
        Carbon::setTestNow('2026-10-12 09:00:00');
        [$issue, $tracking] = $this->createActiveTracking('Tracking Pending');

        Carbon::setTestNow('2026-10-15 12:00:00');
        $this->post(route('tracking.pending', $tracking))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $issue->refresh();
        $tracking->refresh();
        $this->assertSame('PENDING', $issue->status);
        $this->assertSame(3, $issue->durasi_aktual);
        $this->assertSame('PENDING', $tracking->status);
        $this->assertSame(3, $tracking->durasi_aktual_terakumulasi);
        $this->get(route('isu-strategis.data', ['q' => 'Tracking Pending']))
            ->assertOk()
            ->assertSee('Lanjutkan Kegiatan')
            ->assertSee('Durasi aktual dibekukan');

        Carbon::setTestNow('2026-10-19 10:00:00');
        $this->assertSame(3, $issue->fresh()->load('tracking')->durasi_aktual);
        $this->post(route('tracking.resume', $tracking))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        Carbon::setTestNow('2026-10-20 12:00:00');
        $issue = $issue->fresh()->load('tracking');
        $this->assertSame('ON PROGRESS', $issue->status);
        $this->assertSame(4, $issue->durasi_aktual);
    }

    public function test_returned_review_restarts_as_a_new_cycle_with_zero_actual_duration(): void
    {
        Carbon::setTestNow('2026-10-12 09:00:00');
        [$issue, $tracking] = $this->createActiveTracking('Tracking Reviu Ulang');

        Carbon::setTestNow('2026-10-15 12:00:00');
        $this->post(route('tracking.return', $tracking))
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $tracking->refresh();
        $this->assertSame('RETURNED', $tracking->status);
        $this->assertSame(3, $issue->fresh()->durasi_aktual);
        $this->get(route('isu-strategis.data', ['q' => 'Tracking Reviu Ulang']))
            ->assertOk()
            ->assertSee('Selesaikan Kegiatan')
            ->assertSee('Mulai Reviu Ulang · 0 Hari')
            ->assertSee('durasi aktual dimulai dari 0');

        Carbon::setTestNow('2026-10-16 09:00:00');
        $this->post(route('tracking.restart', $tracking))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $activeCycle = IsuStrategisTracking::query()
            ->where('isu_strategis_no', $issue->no)
            ->where('status', 'ACTIVE')
            ->firstOrFail();
        $this->assertSame(2, $activeCycle->siklus_ke);
        $this->assertSame(0, $issue->fresh()->load('tracking')->durasi_aktual);

        Carbon::setTestNow('2026-10-19 12:00:00');
        $this->assertSame(1, $issue->fresh()->load('tracking')->durasi_aktual);
        $this->assertSame(3, $tracking->fresh()->durasi_aktual_terakumulasi);
    }

    public function test_a_returned_review_can_be_completed_without_counting_waiting_days(): void
    {
        Carbon::setTestNow('2026-10-12 09:00:00');
        [$issue, $tracking] = $this->createActiveTracking('Tracking Selesai Saat Dikembalikan');

        Carbon::setTestNow('2026-10-15 12:00:00');
        $this->post(route('tracking.return', $tracking))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        Carbon::setTestNow('2026-10-22 12:00:00');
        $this->post(route('tracking.complete', $tracking))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('SELESAI', $issue->fresh()->status);
        $this->assertSame(3, $issue->fresh()->durasi_aktual);
        $this->assertSame('COMPLETED', $tracking->fresh()->status);
    }

    private function createActiveTracking(string $activity): array
    {
        $issue = IsuStrategis::query()->create([
            'kegiatan' => $activity,
            'status' => 'ON PROGRESS',
            'sla' => 'Reviu & Harmonisasi MoU',
            'sla_hari_kerja' => 5,
            'durasi_aktual' => 0,
        ]);
        $tracking = $issue->tracking()->create([
            'tahap_ke' => 5,
            'nama_tahap' => 'Reviu & Harmonisasi MoU',
            'sla_hari_kerja' => 5,
            'siklus_ke' => 1,
            'status' => 'ACTIVE',
            'mulai_pada' => now(),
            'aktif_mulai_pada' => now(),
            'durasi_aktual_terakumulasi' => 0,
        ]);

        return [$issue, $tracking];
    }
}
