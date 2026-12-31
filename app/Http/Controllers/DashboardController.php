<?php

namespace App\Http\Controllers;

use App\Models\PemeriksaanHolter;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
        public function index(Request $request)
    {
        $now = Carbon::now('Asia/Jakarta');

        $periode = $request->input('periode', 'semua');
        if (!in_array($periode, ['semua', 'hari_ini', '7_hari', 'bulan_ini', 'tahun_ini', 'custom'], true)) {
            $periode = 'semua';
        }

        $sinyal = $request->input('sinyal', 'semua');
        if (!in_array($sinyal, ['semua', 'baik', 'cukup', 'kurang'], true)) {
            $sinyal = 'semua';
        }

        $tanggalMulai = $request->input('tanggal_mulai');
        $tanggalSelesai = $request->input('tanggal_selesai');

        $query = PemeriksaanHolter::query();

        // Filter Periode
        switch ($periode) {
            case 'hari_ini':
                $query->whereDate('tanggal_tes', $now->toDateString());
                $labelPeriode = 'Hari ini (' . $now->translatedFormat('d M Y') . ')';
                break;

            case '7_hari':
                $query->whereBetween('tanggal_tes', [
                    $now->copy()->subDays(6)->startOfDay(),
                    $now->copy()->endOfDay(),
                ]);
                $labelPeriode = '7 hari terakhir';
                break;

            case 'bulan_ini':
                $query->whereMonth('tanggal_tes', $now->month)
                    ->whereYear('tanggal_tes', $now->year);
                $labelPeriode = 'Bulan ' . $now->translatedFormat('F Y');
                break;

            case 'tahun_ini':
                $query->whereYear('tanggal_tes', $now->year);
                $labelPeriode = 'Tahun ' . $now->year;
                break;

            case 'custom':
                if ($tanggalMulai && $tanggalSelesai) {
                    $start = Carbon::parse($tanggalMulai, 'Asia/Jakarta')->startOfDay();
                    $end = Carbon::parse($tanggalSelesai, 'Asia/Jakarta')->endOfDay();

                    if ($start->gt($end)) {
                        [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
                    }

                    $query->whereBetween('tanggal_tes', [$start, $end]);
                    $labelPeriode = $start->format('d M Y') . ' - ' . $end->format('d M Y');
                } elseif ($tanggalMulai) {
                    $start = Carbon::parse($tanggalMulai, 'Asia/Jakarta')->startOfDay();
                    $query->where('tanggal_tes', '>=', $start);
                    $labelPeriode = 'Mulai ' . $start->format('d M Y');
                } elseif ($tanggalSelesai) {
                    $end = Carbon::parse($tanggalSelesai, 'Asia/Jakarta')->endOfDay();
                    $query->where('tanggal_tes', '<=', $end);
                    $labelPeriode = 'Sampai ' . $end->format('d M Y');
                } else {
                    $labelPeriode = 'Rentang tanggal';
                }
                break;

            default:
                $labelPeriode = 'Seluruh arsip';
                break;
        }

        // Filter Kualitas Sinyal
        switch ($sinyal) {
            case 'baik':
                $query->where('kualitas_sinyal', '>=', 90);
                $labelSinyal = 'Sinyal baik (>= 90%)';
                break;

            case 'cukup':
                $query->whereBetween('kualitas_sinyal', [70, 89]);
                $labelSinyal = 'Sinyal cukup (70% - 89%)';
                break;

            case 'kurang':
                $query->where('kualitas_sinyal', '<', 70);
                $labelSinyal = 'Sinyal kurang (< 70%)';
                break;

            default:
                $labelSinyal = 'Semua kualitas sinyal';
                break;
        }

        $totalKeseluruhan = PemeriksaanHolter::count();
        $totalHolter = (clone $query)->count();
        $holterBulanIni = (clone $query)
            ->whereMonth('tanggal_tes', $now->month)
            ->whereYear('tanggal_tes', $now->year)
            ->count();
        $rataSinyal = (clone $query)->avg('kualitas_sinyal');
        $persenPeriode = $totalKeseluruhan > 0
            ? round(($totalHolter / $totalKeseluruhan) * 100)
            : 0;

        $dataHolter = (clone $query)
            ->latest('tanggal_tes')
            ->get();

        return view('kardiologi.dashboard', compact(
            'totalHolter',
            'holterBulanIni',
            'rataSinyal',
            'totalKeseluruhan',
            'persenPeriode',
            'periode',
            'sinyal',
            'tanggalMulai',
            'tanggalSelesai',
            'labelPeriode',
            'labelSinyal',
            'dataHolter'
        ));
    }


    public function statistik()
    {
        $semua = PemeriksaanHolter::select('tanggal_tes', 'jenis_kelamin', 'kualitas_sinyal', 'nama_dokter')->get();

        $totalHolter = $semua->count();
        $lakiLaki = $semua->where('jenis_kelamin', 'L')->count();
        $perempuan = $semua->where('jenis_kelamin', 'P')->count();
        $rataSinyal = $totalHolter > 0 ? round($semua->avg('kualitas_sinyal'), 1) : 0;

        // Tren 6 bulan terakhir
        $perBulan = $semua->groupBy(fn ($row) => $row->tanggal_tes->format('Y-m'));
        $labelBulan = [];
        $dataBulan = [];

        for ($i = 5; $i >= 0; $i--) {
            $bulan = Carbon::now('Asia/Jakarta')->startOfMonth()->subMonths($i);
            $key = $bulan->format('Y-m');
            $labelBulan[] = $bulan->translatedFormat('M Y');
            $dataBulan[] = isset($perBulan[$key]) ? $perBulan[$key]->count() : 0;
        }

        // Distribusi Kualitas Sinyal
        $sinyalOptimal = $semua->where('kualitas_sinyal', '>=', 90)->count();
        $sinyalCukup = $semua->whereBetween('kualitas_sinyal', [70, 89])->count();
        $sinyalRendah = $semua->where('kualitas_sinyal', '<', 70)->count();

        // Rekap per Dokter Pemeriksa (Top 5)
        $rekapDokter = $semua->groupBy('nama_dokter')
            ->map(fn ($items, $dokter) => [
                'nama' => $dokter,
                'jumlah' => $items->count(),
            ])
            ->sortByDesc('jumlah')
            ->take(5)
            ->values();

        return view('kardiologi.statistik', compact(
            'totalHolter',
            'lakiLaki',
            'perempuan',
            'rataSinyal',
            'labelBulan',
            'dataBulan',
            'sinyalOptimal',
            'sinyalCukup',
            'sinyalRendah',
            'rekapDokter'
        ));
    }
}
