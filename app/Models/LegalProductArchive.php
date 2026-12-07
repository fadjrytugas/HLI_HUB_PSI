<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LegalProductArchive extends Model
{
    protected $fillable = [
        'type',
        'nama_dokumen',
        'document_path',
        'document_original_name',
        'tanggal_mulai',
        'tanggal_berakhir',
        'jangka_waktu',
        'stakeholder',
        'unit_pelaksana',
        'pic_unit',
        'pic_whatsapp',
        'ruang_lingkup',
        'penandatangan_pihak_pertama',
        'penandatangan_pihak_kedua',
        'korespondensi_pihak_pertama',
        'korespondensi_pihak_kedua',
    ];

    protected $casts = [
        'tanggal_mulai' => 'date',
        'tanggal_berakhir' => 'date',
    ];

    public function getJangkaWaktuAttribute(?string $value): ?string
    {
        if ($value !== null && trim($value) !== '') {
            return $value;
        }

        if ($this->tanggal_mulai === null || $this->tanggal_berakhir === null) {
            return null;
        }

        $duration = $this->tanggal_mulai->diff($this->tanggal_berakhir);
        $parts = [];

        foreach ([
            'y' => 'tahun',
            'm' => 'bulan',
            'd' => 'hari',
        ] as $unit => $label) {
            if ($duration->{$unit} > 0) {
                $parts[] = $duration->{$unit}.' '.$label;
            }
        }

        return $parts === [] ? 'Kurang dari 1 hari' : implode(' ', $parts);
    }

    public function isExpired(?Carbon $today = null): bool
    {
        if ($this->tanggal_berakhir === null) {
            return false;
        }

        $today = ($today ?? Carbon::today())->copy()->startOfDay();

        return $this->tanggal_berakhir->copy()->startOfDay()->lessThan($today);
    }

    public function isExpiringWithinThreeMonths(?Carbon $today = null): bool
    {
        if ($this->tanggal_berakhir === null || $this->isExpired($today)) {
            return false;
        }

        $today = ($today ?? Carbon::today())->copy()->startOfDay();

        return $this->tanggal_berakhir->copy()->startOfDay()
            ->lessThanOrEqualTo($today->addMonthsNoOverflow(3));
    }

    public function reminderMessage(string $documentType): string
    {
        $status = $this->isExpired()
            ? 'telah berakhir masa berlakunya'
            : 'akan segera berakhir masa berlakunya';
        $period = $this->tanggal_mulai->locale('id')->translatedFormat('d F Y')
            .' – '.$this->tanggal_berakhir->locale('id')->translatedFormat('d F Y');

        return implode("\n", [
            '*PENGINGAT MASA BERLAKU DOKUMEN KERJA SAMA*',
            '',
            'Yth. Bapak/Ibu '.($this->pic_unit ?: 'PIC Unit').',',
            '',
            'Dengan hormat,',
            '',
            'Berdasarkan data arsip pada Subdivision Legal Strategic Relations, bersama ini kami sampaikan informasi mengenai dokumen kerja sama yang '.$status.', dengan rincian sebagai berikut:',
            '',
            '*INFORMASI DOKUMEN*',
            '',
            '- *Jenis Dokumen:* '.$documentType,
            '- *Nama Dokumen:* '.$this->nama_dokumen,
            '- *Stakeholder:* '.$this->stakeholder,
            '- *Unit Pengusul:* '.$this->unit_pelaksana,
            '- *PIC Unit:* '.($this->pic_unit ?: 'Belum dicantumkan'),
            '- *Periode:* '.$period,
            '- *Ruang Lingkup:* '.($this->ruang_lingkup ?: 'Belum dicantumkan'),
            '',
            '*INFORMASI KORESPONDENSI*',
            '',
            '- *Pihak Pertama:* '.$this->penandatangan_pihak_pertama,
            $this->korespondensi_pihak_pertama ?: 'Belum dicantumkan.',
            '- *Pihak Kedua:* '.$this->penandatangan_pihak_kedua,
            $this->korespondensi_pihak_kedua ?: 'Belum dicantumkan.',
            '',
            'Mohon agar informasi ini dapat menjadi perhatian dan bahan pertimbangan bagi unit terkait untuk melakukan tindak lanjut sesuai kebutuhan dan ketentuan yang berlaku.',
            '',
            '*CATATAN PENTING:*',
            'Pesan ini disampaikan semata-mata sebagai pengingat atas masa berlaku dokumen kerja sama. Pengajuan perpanjangan atau pembaruan MoU/PKS tetap dapat dilakukan sesuai prosedur dan mekanisme resmi yang berlaku di perusahaan.',
            '',
            'Demikian disampaikan. Atas perhatian dan kerja sama Bapak/Ibu, kami ucapkan terima kasih.',
            '',
            'Salam,',
            '',
            '*Subdivision of Legal Strategic Relations*',
            'PT Kereta Api Indonesia (Persero)',
        ]);
    }

    public function addenda(): HasMany
    {
        return $this->hasMany(LegalProductAddendum::class)->orderBy('tanggal_adendum')->orderBy('id');
    }
}
