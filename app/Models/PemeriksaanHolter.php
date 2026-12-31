<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PemeriksaanHolter extends Model
{
    protected $table = 'pemeriksaan_holter';

    protected $guarded = ['id'];

    protected $casts = [
        'tanggal_lahir' => 'date',
        'tanggal_tes' => 'datetime',
        'waktu_mulai' => 'datetime',
        'waktu_selesai' => 'datetime',
        'ringkasan_mesin' => 'array',
    ];

    public static function hitungDurasi(string $mulai, string $selesai): string
    {
        $totalMenit = Carbon::parse($mulai)->diffInMinutes(Carbon::parse($selesai));
        $jam = intdiv($totalMenit, 60);
        $menit = $totalMenit % 60;

        return sprintf('%02d:%02d', $jam, $menit);
    }

    public static function defaultRingkasanMesin(): array
    {
        return [
            'hr' => [
                'beats_total' => null,
                'paced_pct' => '0%',
                'hr_max' => null,
                'hr_min' => null,
                'hr_avg' => null,
                'sinus_max' => null,
                'sinus_min' => null,
                'avg_awake' => null,
                'avg_sleep' => null,
                'tachy_pct' => null,
                'brady_pct' => null,
                'circadian_index' => null,
            ],
            'pauses' => [
                'rr_max_ms' => null,
                'pauses_gt_2000ms' => 0,
            ],
            'af' => [
                'af_total' => null,
                'af_hr_max' => 0,
                'af_longest' => null,
            ],
            'bradycardia' => [
                'slowest_bpm' => null,
                'slowest_time' => null,
                'longest_bpm' => null,
                'longest_duration' => null,
            ],
            'st' => [
                'elevation_max_mv' => null,
                'elevation_lead' => null,
                'depression_max_mv' => null,
                'depression_lead' => null,
            ],
            've' => [
                'v_total' => null,
                'v_total_pct' => null,
                'v_hour_max' => null,
                'vtach_episodes' => null,
                'vtach_fastest' => null,
                'v_seq_longest' => null,
                'triplets_runs' => null,
                'couplets' => null,
                'bigeminy_ep' => null,
                'bigeminy_beats' => null,
                'trigeminy_ep' => null,
                'trigeminy_beats' => null,
            ],
            'sve' => [
                's_all' => null,
                's_all_pct' => null,
                'svtach_episodes' => null,
                'svtach_fastest' => null,
                's_seq_longest' => null,
                'triplets_runs' => null,
                'couplets' => null,
            ],
        ];
    }

    public function dokter(): BelongsTo
    {
        return $this->belongsTo(Dokter::class, 'dokter_id');
    }

    public function getUmurAttribute(): int
    {
        return Carbon::parse($this->tanggal_lahir)->age;
    }
}
