@extends('layouts.app')

@section('title', 'Statistik - RSPAD Gatot Soebroto')
@section('page-title', 'Statistik Pemeriksaan')

@section('content')
<div class="max-w-7xl mx-auto space-y-6">
    {{-- Header Ringkas --}}
    <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-2">
        <div>
            <h2 class="text-xl font-bold text-slate-900 tracking-tight">Ringkasan Statistik Holter ECG</h2>
            <p class="text-xs sm:text-sm text-slate-500 mt-0.5">
                Rekapitulasi jumlah pemeriksaan, demografi pasien, dan kualitas sinyal perekaman.
            </p>
        </div>
        <span class="inline-block self-start sm:self-auto px-3 py-1 rounded-lg bg-white border border-slate-200 text-xs font-medium text-slate-700">
            Periode 6 Bulan Terakhir
        </span>
    </div>

    {{-- Kartu Metrik Utama --}}
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-sm">
            <p class="text-xs font-medium text-slate-500">Total Pemeriksaan</p>
            <p class="text-2xl font-bold text-slate-900 mt-1">{{ $totalHolter }}</p>
            <p class="text-[11px] text-slate-400 mt-1">Seluruh data tercatat</p>
        </div>

        <div class="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-sm">
            <p class="text-xs font-medium text-slate-500">Pasien Laki-laki</p>
            <p class="text-2xl font-bold text-slate-900 mt-1">{{ $lakiLaki }}</p>
            <p class="text-[11px] text-slate-400 mt-1">
                {{ $totalHolter > 0 ? round(($lakiLaki / $totalHolter) * 100) : 0 }}% dari total
            </p>
        </div>

        <div class="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-sm">
            <p class="text-xs font-medium text-slate-500">Pasien Perempuan</p>
            <p class="text-2xl font-bold text-slate-900 mt-1">{{ $perempuan }}</p>
            <p class="text-[11px] text-slate-400 mt-1">
                {{ $totalHolter > 0 ? round(($perempuan / $totalHolter) * 100) : 0 }}% dari total
            </p>
        </div>

        <div class="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-sm">
            <p class="text-xs font-medium text-slate-500">Rata-rata Sinyal</p>
            <p class="text-2xl font-bold text-slate-900 mt-1">{{ $totalHolter > 0 ? $rataSinyal . '%' : '-' }}</p>
            <p class="text-[11px] text-slate-400 mt-1">Kualitas rekaman BTL-08</p>
        </div>
    </div>

    {{-- Baris Grafik & Distribusi --}}
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
        {{-- Grafik Tren 6 Bulan --}}
        <div class="lg:col-span-2 bg-white p-5 sm:p-6 rounded-2xl border border-slate-200/80 shadow-sm">
            <div class="flex items-center justify-between mb-4">
                <div>
                    <h3 class="text-sm font-semibold text-slate-900">Tren Pemeriksaan per Bulan</h3>
                    <p class="text-xs text-slate-500">Jumlah pemeriksaan Holter ECG dalam 6 bulan terakhir</p>
                </div>
                <span class="px-2.5 py-1 rounded-md bg-slate-100 border border-slate-200 text-slate-800 text-[11px] font-medium">
                    BTL Holter
                </span>
            </div>
            <div class="h-64">
                <canvas id="chartBulanan"></canvas>
            </div>
        </div>

        {{-- Kualitas Sinyal & Dokter --}}
        <div class="space-y-5">
            {{-- Kualitas Sinyal --}}
            <div class="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-sm">
                <h3 class="text-sm font-semibold text-slate-900 mb-3.5">Distribusi Kualitas Sinyal</h3>
                <div class="space-y-3 text-xs">
                    @php
                        $pctOptimal = $totalHolter > 0 ? round(($sinyalOptimal / $totalHolter) * 100) : 0;
                        $pctCukup = $totalHolter > 0 ? round(($sinyalCukup / $totalHolter) * 100) : 0;
                        $pctRendah = $totalHolter > 0 ? round(($sinyalRendah / $totalHolter) * 100) : 0;
                    @endphp

                    <div>
                        <div class="flex justify-between mb-1">
                            <span class="text-slate-600 font-medium">Optimal (&ge; 90%)</span>
                            <span class="font-semibold text-slate-900">{{ $sinyalOptimal }} ({{ $pctOptimal }}%)</span>
                        </div>
                        <div class="w-full h-2 bg-slate-100 rounded-full overflow-hidden">
                            <div class="h-full bg-gradient-to-r from-[#0f2e22] via-[#14532d] to-[#1e5c40] rounded-full" style="width: {{ $pctOptimal }}%"></div>
                        </div>
                    </div>

                    <div>
                        <div class="flex justify-between mb-1">
                            <span class="text-slate-600 font-medium">Cukup (70% – 89%)</span>
                            <span class="font-semibold text-slate-900">{{ $sinyalCukup }} ({{ $pctCukup }}%)</span>
                        </div>
                        <div class="w-full h-2 bg-slate-100 rounded-full overflow-hidden">
                            <div class="h-full bg-emerald-600/70 rounded-full" style="width: {{ $pctCukup }}%"></div>
                        </div>
                    </div>

                    <div>
                        <div class="flex justify-between mb-1">
                            <span class="text-slate-600 font-medium">Perlu Evaluasi (&lt; 70%)</span>
                            <span class="font-semibold text-slate-900">{{ $sinyalRendah }} ({{ $pctRendah }}%)</span>
                        </div>
                        <div class="w-full h-2 bg-slate-100 rounded-full overflow-hidden">
                            <div class="h-full bg-slate-400 rounded-full" style="width: {{ $pctRendah }}%"></div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Rekap per Dokter --}}
            <div class="bg-white p-5 rounded-2xl border border-slate-200/80 shadow-sm">
                <h3 class="text-sm font-semibold text-slate-900 mb-3">Pemeriksaan per Dokter</h3>
                <div class="divide-y divide-slate-100 text-xs">
                    @forelse($rekapDokter as $dok)
                        <div class="py-2.5 flex items-center justify-between gap-3">
                            <span class="text-slate-700 font-medium truncate">{{ $dok['nama'] }}</span>
                            <span class="px-2 py-0.5 rounded-md bg-slate-100 border border-slate-200 text-slate-800 font-semibold shrink-0">
                                {{ $dok['jumlah'] }}
                            </span>
                        </div>
                    @empty
                        <p class="py-4 text-center text-slate-400">Belum ada data pemeriksaan.</p>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script>
    const ctx = document.getElementById('chartBulanan');
    if (ctx) {
        new Chart(ctx, {
            type: 'bar',
            data: {
                labels: @json($labelBulan),
                datasets: [{
                    label: 'Jumlah Pemeriksaan',
                    data: @json($dataBulan),
                    backgroundColor: '#1e5c40',
                    hoverBackgroundColor: '#14532d',
                    borderRadius: 8,
                    maxBarThickness: 38
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: {
                            color: '#64748b',
                            font: { family: 'Poppins', size: 11 }
                        }
                    },
                    y: {
                        beginAtZero: true,
                        ticks: {
                            stepSize: 1,
                            precision: 0,
                            color: '#64748b',
                            font: { family: 'Poppins', size: 11 }
                        },
                        grid: { color: '#f1f5f9' }
                    }
                }
            }
        });
    }
</script>
@endpush
