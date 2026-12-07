<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class IsuStrategisTracking extends Model
{
    protected $table = 'isu_strategis_trackings';

    protected $fillable = [
        'isu_strategis_no',
        'tahap_ke',
        'nama_tahap',
        'sla_hari_kerja',
        'siklus_ke',
        'status',
        'mulai_pada',
        'aktif_mulai_pada',
        'pending_pada',
        'selesai_pada',
        'durasi_aktual_terakumulasi',
    ];

    protected $casts = [
        'mulai_pada' => 'datetime',
        'aktif_mulai_pada' => 'datetime',
        'pending_pada' => 'datetime',
        'selesai_pada' => 'datetime',
        'sla_hari_kerja' => 'integer',
        'siklus_ke' => 'integer',
        'durasi_aktual_terakumulasi' => 'integer',
    ];

    public function isuStrategis()
    {
        return $this->belongsTo(IsuStrategis::class, 'isu_strategis_no', 'no');
    }

    public function getDeadlinePadaAttribute(): ?Carbon
    {
        if (!$this->mulai_pada) {
            return null;
        }

        $date = $this->mulai_pada->copy();
        $remaining = (int) $this->sla_hari_kerja;
        while ($remaining > 0) {
            $date->addDay();
            if ($date->isWeekday()) {
                $remaining--;
            }
        }

        return $date;
    }

    public function durasiAktual(?Carbon $at = null): int
    {
        $elapsed = (int) $this->durasi_aktual_terakumulasi;
        if ($this->status === 'ACTIVE') {
            return $elapsed + self::businessDaysElapsed(
                $this->aktif_mulai_pada ?? $this->mulai_pada,
                $at,
            );
        }

        if ($this->status === 'COMPLETED' && $elapsed === 0) {
            return self::businessDaysElapsed($this->mulai_pada, $this->selesai_pada);
        }

        return $elapsed;
    }

    public static function businessDaysElapsed(?Carbon $startedAt, ?Carbon $endedAt = null): int
    {
        if (!$startedAt) {
            return 0;
        }

        $cursor = $startedAt->copy()->startOfDay()->addDay();
        $end = ($endedAt ?? now())->copy()->startOfDay();
        $days = 0;

        while ($cursor->lte($end)) {
            if ($cursor->isWeekday()) {
                $days++;
            }
            $cursor->addDay();
        }

        return $days;
    }
}
