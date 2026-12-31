<?php

namespace Database\Seeders;

use App\Models\Dokter;
use Illuminate\Database\Seeder;

class DokterSeeder extends Seeder
{
    public function run(): void
    {
        $daftarDokter = [
            [
                'nama' => 'dr. Budi Santoso, Sp.JP(K), FIHA',
                'jabatan' => 'Konsultan Intervensi dan Aritmia',
                'sip' => 'SIP. 012/RSPAD-KARDIO/2026',
                'is_aktif' => true,
            ],
            [
                'nama' => 'dr. Hendra Wijaya, Sp.JP, Subsp. Ar (K), FIHA',
                'jabatan' => 'Konsultan Aritmia dan Elektrofisiologi',
                'sip' => 'SIP. 018/RSPAD-KARDIO/2026',
                'is_aktif' => true,
            ],
            [
                'nama' => 'dr. Ratna Dewi, Sp.JP(K), FIHA',
                'jabatan' => 'Konsultan Ekokardiografi',
                'sip' => 'SIP. 024/RSPAD-KARDIO/2026',
                'is_aktif' => true,
            ],
            [
                'nama' => 'dr. Ahmad Fauzi, Sp.JP, FIHA',
                'jabatan' => 'Spesialis Jantung dan Pembuluh Darah',
                'sip' => 'SIP. 031/RSPAD-KARDIO/2026',
                'is_aktif' => true,
            ],
        ];

        foreach ($daftarDokter as $dokter) {
            Dokter::updateOrCreate(
                ['nama' => $dokter['nama']],
                $dokter
            );
        }
    }
}
