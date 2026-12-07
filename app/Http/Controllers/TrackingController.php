<?php

namespace App\Http\Controllers;

use App\Models\IsuStrategis;
use App\Models\IsuStrategisTracking;
use App\Models\TrackingSlaStage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TrackingController extends Controller
{
    public function index(): View
    {
        $stages = TrackingSlaStage::query()->orderBy('tahap_ke')->get();

        return view('tracking.index', compact('stages'));
    }

    public function storeStage(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'nama_tahap' => ['required', 'string', 'max:255'],
            'sla_hari_kerja' => ['required', 'integer', 'min:0'],
        ]);
        $nextStage = max(
            (int) TrackingSlaStage::query()->max('tahap_ke'),
            (int) IsuStrategisTracking::query()->max('tahap_ke'),
        ) + 1;
        if ($nextStage > 65535) {
            throw ValidationException::withMessages(['nama_tahap' => 'Jumlah tahap SLA sudah mencapai batas.']);
        }

        TrackingSlaStage::query()->create([
            'tahap_ke' => $nextStage,
            ...$data,
        ]);

        return back()->with('success', 'Jenis SLA berhasil ditambahkan.');
    }

    public function updateStage(Request $request, TrackingSlaStage $stage): RedirectResponse
    {
        $data = $request->validate([
            'nama_tahap' => ['required', 'string', 'max:255'],
            'sla_hari_kerja' => ['required', 'integer', 'min:0'],
        ]);

        DB::transaction(function () use ($stage, $data): void {
            $stage->update($data);

            $trackingRows = IsuStrategisTracking::query()
                ->where('tahap_ke', $stage->tahap_ke)
                ->whereIn('status', ['ACTIVE', 'PENDING'])
                ->get();
            foreach ($trackingRows as $tracking) {
                $tracking->update([
                    'nama_tahap' => $data['nama_tahap'],
                    'sla_hari_kerja' => $data['sla_hari_kerja'],
                ]);
            }

            $this->syncIssues($trackingRows->pluck('isu_strategis_no')->unique());
        });

        return back()->with('success', 'Jenis SLA diperbarui untuk kegiatan aktif dan pilihan berikutnya.');
    }

    public function destroyStage(TrackingSlaStage $stage): RedirectResponse
    {
        if (IsuStrategisTracking::query()
            ->where('tahap_ke', $stage->tahap_ke)
            ->whereIn('status', ['ACTIVE', 'PENDING'])
            ->exists()) {
            throw ValidationException::withMessages([
                'stage' => 'Jenis SLA ini sedang dipakai oleh kegiatan aktif atau pending. Selesaikan atau lanjutkan kegiatan tersebut sebelum menghapusnya.',
            ]);
        }

        $stage->delete();

        return back()->with('success', 'Jenis SLA dihapus. Riwayat SLA yang pernah dipakai tetap tersimpan.');
    }

    public function start(Request $request, IsuStrategis $issue): RedirectResponse
    {
        if ($this->isDone($issue->status)) {
            return back()->with('error', 'Kegiatan yang sudah selesai tidak perlu dibuat tracking baru.')
                ->with('tracking_issue_no', $issue->no);
        }

        $data = $request->validate([
            'sla_stage' => ['required', 'integer', 'exists:tracking_sla_stages,tahap_ke'],
        ]);
        $sla = TrackingSlaStage::query()->where('tahap_ke', $data['sla_stage'])->firstOrFail();

        $started = DB::transaction(function () use ($issue, $sla): bool {
            $issue = IsuStrategis::query()->lockForUpdate()->findOrFail($issue->no);
            if ($issue->tracking()->whereIn('status', ['ACTIVE', 'PENDING', 'RETURNED'])->exists()) {
                return false;
            }

            $cycle = (int) IsuStrategisTracking::query()
                ->where('isu_strategis_no', $issue->no)
                ->where('tahap_ke', $sla->tahap_ke)
                ->max('siklus_ke') + 1;
            $now = now();
            IsuStrategisTracking::create([
                'isu_strategis_no' => $issue->no,
                'tahap_ke' => $sla->tahap_ke,
                'siklus_ke' => $cycle,
                'nama_tahap' => $sla->nama_tahap,
                'sla_hari_kerja' => $sla->sla_hari_kerja,
                'status' => 'ACTIVE',
                'mulai_pada' => $now,
                'aktif_mulai_pada' => $now,
                'durasi_aktual_terakumulasi' => 0,
            ]);
            $issue->update([
                'status' => 'ON PROGRESS',
                'sla' => $sla->nama_tahap,
                'sla_hari_kerja' => $sla->sla_hari_kerja,
                'durasi_aktual' => 0,
            ]);

            return true;
        });

        if (!$started) {
            return back()->with('error', 'Tracking masih aktif, pending, atau menunggu dokumen kembali.')
                ->with('tracking_issue_no', $issue->no);
        }

        return back()->with('success', 'Tracking kegiatan berhasil dimulai.')
            ->with('tracking_issue_no', $issue->no);
    }

    public function pending(IsuStrategisTracking $tracking): RedirectResponse
    {
        $issueNo = $tracking->isu_strategis_no;
        if (!$this->pauseActiveTracking($tracking, 'PENDING')) {
            return back()->with('error', 'Hanya tracking aktif yang dapat diubah menjadi pending.')
                ->with('tracking_issue_no', $issueNo);
        }

        return back()->with('success', 'Tracking menjadi pending. Durasi aktual berhenti sementara.')
            ->with('tracking_issue_no', $issueNo);
    }

    public function resume(IsuStrategisTracking $tracking): RedirectResponse
    {
        $issueNo = $tracking->isu_strategis_no;
        $resumed = DB::transaction(function () use ($tracking): bool {
            $paused = IsuStrategisTracking::query()->lockForUpdate()->findOrFail($tracking->id);
            if ($paused->status !== 'PENDING') {
                return false;
            }

            $issue = IsuStrategis::query()->lockForUpdate()->findOrFail($paused->isu_strategis_no);
            if ($this->isDone($issue->status)) {
                return false;
            }

            $now = now();
            $paused->update([
                'status' => 'ACTIVE',
                'aktif_mulai_pada' => $now,
                'pending_pada' => null,
            ]);
            $issue->update([
                'status' => 'ON PROGRESS',
                'durasi_aktual' => $paused->durasi_aktual_terakumulasi,
            ]);

            return true;
        });

        if (!$resumed) {
            return back()->with('error', 'Tracking ini tidak sedang berstatus pending.')
                ->with('tracking_issue_no', $issueNo);
        }

        return back()->with('success', 'Tracking dilanjutkan. Durasi aktual meneruskan hitungan sebelumnya.')
            ->with('tracking_issue_no', $issueNo);
    }

    public function returnToUnit(IsuStrategisTracking $tracking): RedirectResponse
    {
        $issueNo = $tracking->isu_strategis_no;
        if (!$this->pauseActiveTracking($tracking, 'RETURNED')) {
            return back()->with('error', 'Hanya tracking aktif yang dapat dikembalikan ke unit pengusul.')
                ->with('tracking_issue_no', $issueNo);
        }

        return back()->with('success', 'Dokumen ditandai menunggu pengembalian dari unit pengusul.')
            ->with('tracking_issue_no', $issueNo);
    }

    public function restartReview(IsuStrategisTracking $tracking): RedirectResponse
    {
        $issueNo = $tracking->isu_strategis_no;
        $restarted = DB::transaction(function () use ($tracking): bool {
            $returned = IsuStrategisTracking::query()->lockForUpdate()->findOrFail($tracking->id);
            if ($returned->status !== 'RETURNED') {
                return false;
            }

            $issue = IsuStrategis::query()->lockForUpdate()->findOrFail($returned->isu_strategis_no);
            if ($this->isDone($issue->status)
                || $issue->tracking()->whereIn('status', ['ACTIVE', 'PENDING'])->exists()) {
                return false;
            }

            $cycle = (int) IsuStrategisTracking::query()
                ->where('isu_strategis_no', $returned->isu_strategis_no)
                ->where('tahap_ke', $returned->tahap_ke)
                ->max('siklus_ke') + 1;
            $now = now();
            IsuStrategisTracking::query()->create([
                'isu_strategis_no' => $returned->isu_strategis_no,
                'tahap_ke' => $returned->tahap_ke,
                'siklus_ke' => $cycle,
                'nama_tahap' => $returned->nama_tahap,
                'sla_hari_kerja' => $returned->sla_hari_kerja,
                'status' => 'ACTIVE',
                'mulai_pada' => $now,
                'aktif_mulai_pada' => $now,
                'durasi_aktual_terakumulasi' => 0,
            ]);
            $issue->update([
                'status' => 'ON PROGRESS',
                'sla' => $returned->nama_tahap,
                'sla_hari_kerja' => $returned->sla_hari_kerja,
                'durasi_aktual' => 0,
            ]);

            return true;
        });

        if (!$restarted) {
            return back()->with('error', 'Reviu ulang hanya dapat dimulai setelah dokumen dikembalikan dari unit pengusul.')
                ->with('tracking_issue_no', $issueNo);
        }

        return back()->with('success', 'Reviu ulang dimulai dengan durasi aktual dari 0 hari.')
            ->with('tracking_issue_no', $issueNo);
    }

    public function complete(IsuStrategisTracking $tracking): RedirectResponse
    {
        session()->flash('tracking_issue_no', $tracking->isu_strategis_no);
        $issue = IsuStrategis::query()->findOrFail($tracking->isu_strategis_no);
        if ($issue->isSlaUnassigned()) {
            return back()->with('error', 'Jenis SLA kegiatan ini belum ditentukan.')
                ->with('tracking_issue_no', $issue->no);
        }

        $result = DB::transaction(function () use ($tracking): bool {
            $activeTracking = IsuStrategisTracking::query()
                ->lockForUpdate()
                ->findOrFail($tracking->id);
            if (!in_array($activeTracking->status, ['ACTIVE', 'RETURNED'], true)) {
                return false;
            }

            $now = now();
            $actualDuration = $activeTracking->status === 'ACTIVE'
                ? $activeTracking->durasiAktual($now)
                : (int) $activeTracking->durasi_aktual_terakumulasi;
            $activeTracking->update([
                'status' => 'COMPLETED',
                'selesai_pada' => $now,
                'aktif_mulai_pada' => null,
                'pending_pada' => null,
                'durasi_aktual_terakumulasi' => $actualDuration,
            ]);

            IsuStrategisTracking::query()
                ->where('isu_strategis_no', $activeTracking->isu_strategis_no)
                ->where('status', 'PENDING')
                ->update(['status' => 'REMOVED']);

            $issue = IsuStrategis::query()->lockForUpdate()->findOrFail($activeTracking->isu_strategis_no);
            $issue->update([
                'status' => 'SELESAI',
                'progres' => 100,
                'durasi_aktual' => $actualDuration,
            ]);

            return true;
        });

        if (!$result) {
            return back()->with('error', 'SLA ini bukan yang sedang aktif.');
        }

        $issue = IsuStrategis::query()->findOrFail($tracking->isu_strategis_no);

        return back()->with('success', 'SLA selesai dan kegiatan berstatus SELESAI.')
            ->with('tracking_issue_no', $issue->no);
    }

    private function pauseActiveTracking(IsuStrategisTracking $tracking, string $nextStatus): bool
    {
        return DB::transaction(function () use ($tracking, $nextStatus): bool {
            $active = IsuStrategisTracking::query()->lockForUpdate()->findOrFail($tracking->id);
            if ($active->status !== 'ACTIVE') {
                return false;
            }

            $issue = IsuStrategis::query()->lockForUpdate()->findOrFail($active->isu_strategis_no);
            $now = now();
            $duration = $active->durasiAktual($now);
            $active->update([
                'status' => $nextStatus,
                'aktif_mulai_pada' => null,
                'pending_pada' => $now,
                'durasi_aktual_terakumulasi' => $duration,
            ]);
            $issue->update([
                'status' => 'PENDING',
                'durasi_aktual' => $duration,
            ]);

            return true;
        });
    }

    private function syncIssueSla(IsuStrategis $issue): void
    {
        if ($issue->isSlaUnassigned()) {
            return;
        }

        $selected = $issue->tracking->firstWhere('status', 'ACTIVE')
            ?? $issue->tracking->filter(fn (IsuStrategisTracking $tracking): bool => in_array($tracking->status, ['PENDING', 'RETURNED'], true))
                ->sortByDesc('id')
                ->first();
        if ($selected) {
            $issue->update([
                'sla' => $selected->nama_tahap,
                'sla_hari_kerja' => $selected->sla_hari_kerja,
            ]);
        }
    }

    private function isDone(?string $status): bool
    {
        return in_array(strtoupper((string) $status), ['DONE', 'SELESAI', 'COMPLETED'], true);
    }

    private function syncIssues($issueNos): void
    {
        IsuStrategis::query()
            ->whereIn('no', $issueNos)
            ->with('tracking')
            ->get()
            ->each(function (IsuStrategis $issue): void {
                $this->syncIssueSla($issue);
            });
    }

}
