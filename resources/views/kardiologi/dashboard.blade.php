@extends('layouts.app')

@section('title', 'Dashboard - RSPAD Gatot Soebroto')
@section('page-title', 'Dashboard')

@push('styles')
<style>
    /* Transisi Dropdown Filter */
    #filter-dropdown-menu {
        opacity: 0;
        transform: translateY(-6px) scale(0.98);
        pointer-events: none;
        transition: opacity 160ms ease, transform 160ms ease;
    }
    #filter-dropdown-menu.open {
        opacity: 1;
        transform: translateY(0) scale(1);
        pointer-events: auto;
    }
    #filter-dropdown-btn.is-open {
        background: linear-gradient(135deg, #0b2319, #0f2e22, #14532d);
    }

    /* Animasi Modal Data Holter (Fade Backdrop + Spring Pop-in + Unblur) */
    #holter-modal {
        opacity: 0;
        visibility: hidden;
        pointer-events: none;
        backdrop-filter: blur(0px);
        transition: opacity 220ms ease, backdrop-filter 240ms ease, visibility 220ms ease;
    }
    #holter-modal.open {
        opacity: 1;
        visibility: visible;
        pointer-events: auto;
        backdrop-filter: blur(3px);
    }
    #holter-modal-panel {
        opacity: 0;
        transform: translateY(20px) scale(0.95);
        filter: blur(3px);
        transition:
            opacity 220ms ease,
            transform 280ms cubic-bezier(0.16, 1, 0.3, 1),
            filter 240ms ease;
    }
    #holter-modal.open #holter-modal-panel {
        opacity: 1;
        transform: translateY(0) scale(1);
        filter: blur(0px);
    }
</style>
@endpush

@section('content')
@php
    $jamSekarang = now('Asia/Jakarta')->hour;
    if ($jamSekarang >= 4 && $jamSekarang < 11) {
        $sapaanAwal = 'Selamat Pagi';
    } elseif ($jamSekarang >= 11 && $jamSekarang < 15) {
        $sapaanAwal = 'Selamat Siang';
    } elseif ($jamSekarang >= 15 && $jamSekarang < 18) {
        $sapaanAwal = 'Selamat Sore';
    } else {
        $sapaanAwal = 'Selamat Malam';
    }

    $periodeAktif      = $periode ?? request('periode', 'semua');
    $sinyalAktif       = $sinyal ?? request('sinyal', 'semua');
    $tanggalMulai      = $tanggalMulai ?? request('tanggal_mulai');
    $tanggalSelesai    = $tanggalSelesai ?? request('tanggal_selesai');
    $activeFilterCount = ($periodeAktif !== 'semua' ? 1 : 0) + ($sinyalAktif !== 'semua' ? 1 : 0);
    $isFiltered        = $activeFilterCount > 0;

    $opsiPeriode = [
        'semua'     => 'Semua',
        'hari_ini'  => 'Hari Ini',
        '7_hari'    => '7 Hari',
        'bulan_ini' => 'Bulan Ini',
        'tahun_ini' => 'Tahun Ini',
        'custom'    => 'Rentang',
    ];
@endphp

<div class="max-w-7xl mx-auto space-y-6">
    {{-- Ucapan Selamat + Tombol Data Holter (Modal) & Filter --}}
    <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3 pt-1">
        <div>
            <h2 id="greeting-title" class="text-2xl font-bold text-slate-900 tracking-tight">
                {{ $sapaanAwal }}
            </h2>
            <p class="text-xs sm:text-sm text-slate-500 mt-1">
                Ringkasan data pemeriksaan penunjang RSPAD Gatot Soebroto.
            </p>
        </div>

        <div id="filter-dropdown-wrapper" class="relative z-30 flex items-center gap-2.5 shrink-0">
            {{-- Tombol Buka Modal Data Holter --}}
            <button type="button"
                    onclick="bukaModalHolter()"
                    class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-white hover:bg-slate-100 border border-slate-200 text-slate-800 text-xs sm:text-sm font-medium shadow-sm transition">
                <svg class="w-4 h-4 text-medblue" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 12h16.5m-16.5 3.75h16.5M3.75 19.5h16.5M5.625 4.5h12.75a1.875 1.875 0 010 3.75H5.625a1.875 1.875 0 010-3.75z"/>
                </svg>
                <span>Data Holter</span>
                <span class="px-1.5 py-0.5 rounded-md bg-slate-100 border border-slate-200 text-[11px] font-semibold text-slate-700 tabular-nums">
                    {{ $totalHolter }}
                </span>
            </button>

            {{-- Tombol Filter --}}
            <button type="button"
                    id="filter-dropdown-btn"
                    onclick="toggleFilterDropdown()"
                    aria-expanded="false"
                    aria-controls="filter-dropdown-menu"
                    class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-gradient-to-r from-[#0f2e22] via-[#14532d] to-[#1e5c40] hover:from-[#0b2319] hover:via-[#114224] hover:to-[#184c35] text-white text-xs sm:text-sm font-medium shadow-sm transition {{ $isFiltered ? 'ring-2 ring-medblue/30' : '' }}">
                <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 3c2.755 0 5.455.232 8.083.678.533.09.917.556.917 1.096v1.044a2.25 2.25 0 01-.659 1.591l-5.432 5.432a2.25 2.25 0 00-.659 1.591v2.927a2.25 2.25 0 01-1.244 2.013L9.75 21v-6.568a2.25 2.25 0 00-.659-1.591L3.659 7.409A2.25 2.25 0 013 5.818V4.774c0-.54.384-1.006.917-1.096A48.32 48.32 0 0112 3z"/>
                </svg>
                <span>Filter{{ $activeFilterCount > 0 ? ' (' . $activeFilterCount . ')' : '' }}</span>
                <svg id="filter-chevron" class="w-3.5 h-3.5 text-white/90 transition-transform duration-200" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5"/>
                </svg>
            </button>

            {{-- Dropdown Popover Filter --}}
            <form id="filter-dropdown-menu"
                  action="{{ route('kardiologi.dashboard') }}"
                  method="GET"
                  class="absolute left-0 sm:left-auto sm:right-0 top-full mt-2 w-[min(340px,calc(100vw-2rem))] sm:w-[340px] bg-white rounded-2xl border border-slate-200 shadow-xl shadow-slate-900/10 overflow-hidden z-30 origin-top-left sm:origin-top-right">
                <input type="hidden" name="periode" id="filter-periode-input" value="{{ $periodeAktif }}">

                <div class="px-4 py-3 bg-slate-50 border-b border-slate-200/80 flex items-center justify-between">
                    <span class="text-xs font-semibold text-slate-800">Filter Card Statistik</span>
                    @if($isFiltered)
                        <a href="{{ route('kardiologi.dashboard') }}"
                           class="text-[11px] font-medium text-medblue hover:text-mednavy transition">
                            Reset
                        </a>
                    @endif
                </div>

                <div class="p-4 space-y-4">
                    <div>
                        <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-2">
                            Periode
                        </p>
                        <div class="grid grid-cols-3 gap-1.5">
                            @foreach($opsiPeriode as $key => $label)
                                <button type="button"
                                        data-periode-btn="{{ $key }}"
                                        onclick="pilihPeriode('{{ $key }}')"
                                        class="px-2.5 py-2 rounded-xl border text-xs font-medium transition
                                               {{ $periodeAktif === $key
                                                   ? 'bg-medblue/10 border-medblue text-medblue font-semibold'
                                                   : 'bg-white border-slate-200 text-slate-600 hover:bg-slate-50 hover:text-slate-900' }}">
                                    {{ $label }}
                                </button>
                            @endforeach
                        </div>
                    </div>

                    <div id="custom-range-panel"
                         class="{{ $periodeAktif === 'custom' ? 'grid' : 'hidden' }} grid-cols-2 gap-2.5 pt-1">
                        <div>
                            <label for="tanggal_mulai" class="block text-[11px] font-medium text-slate-500 mb-1">
                                Dari Tanggal
                            </label>
                            <input type="date"
                                   id="tanggal_mulai"
                                   name="tanggal_mulai"
                                   value="{{ $tanggalMulai }}"
                                   class="w-full px-2.5 py-2 rounded-xl bg-slate-50 focus:bg-white border border-slate-200 focus:border-medblue text-xs text-slate-800 outline-none transition">
                        </div>

                        <div>
                            <label for="tanggal_selesai" class="block text-[11px] font-medium text-slate-500 mb-1">
                                Sampai Tanggal
                            </label>
                            <input type="date"
                                   id="tanggal_selesai"
                                   name="tanggal_selesai"
                                   value="{{ $tanggalSelesai }}"
                                   class="w-full px-2.5 py-2 rounded-xl bg-slate-50 focus:bg-white border border-slate-200 focus:border-medblue text-xs text-slate-800 outline-none transition">
                        </div>
                    </div>

                    <div>
                        <label for="filter-sinyal-select" class="block text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-2">
                            Kualitas Sinyal
                        </label>
                        <div class="relative">
                            <select name="sinyal"
                                    id="filter-sinyal-select"
                                    class="w-full appearance-none pl-3 pr-9 py-2.5 rounded-xl bg-slate-50 hover:bg-slate-100/80 border border-slate-200 text-xs font-medium text-slate-700 focus:outline-none focus:border-medblue focus:bg-white transition cursor-pointer">
                                <option value="semua"  @selected($sinyalAktif === 'semua')>Semua Kualitas Sinyal</option>
                                <option value="baik"   @selected($sinyalAktif === 'baik')>Sinyal Baik (&ge; 90%)</option>
                                <option value="cukup"  @selected($sinyalAktif === 'cukup')>Sinyal Cukup (70% - 89%)</option>
                                <option value="kurang" @selected($sinyalAktif === 'kurang')>Sinyal Kurang (&lt; 70%)</option>
                            </select>
                            <svg class="w-3.5 h-3.5 text-slate-400 pointer-events-none absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5"/>
                            </svg>
                        </div>
                    </div>
                </div>

                <div class="px-4 py-3 bg-slate-50/80 border-t border-slate-200/80 flex items-center justify-end gap-2">
                    <button type="button"
                            onclick="toggleFilterDropdown(false)"
                            class="px-3.5 py-2 rounded-xl bg-white hover:bg-slate-100 border border-slate-200 text-slate-700 text-xs font-medium transition">
                        Batal
                    </button>
                    <button type="submit"
                            class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-gradient-to-r from-[#0f2e22] via-[#14532d] to-[#1e5c40] hover:from-[#0b2319] hover:via-[#114224] hover:to-[#184c35] text-white text-xs font-semibold shadow-sm transition">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/>
                        </svg>
                        <span>Terapkan</span>
                    </button>
                </div>
            </form>
        </div>
    </div>

    {{-- Statistik Ringkas (Simpel dengan Ikon Besar Blur di Sisi Kanan) --}}
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        {{-- Card 1: Total Pemeriksaan Holter --}}
        <div class="group relative overflow-hidden bg-white px-5 py-5 sm:px-6 sm:py-6 rounded-2xl border border-slate-200/80 shadow-sm hover:border-medblue/30 hover:shadow-md transition-all duration-200">
            <div class="relative z-10 pr-16">
                <p class="text-xs font-medium text-slate-500">Total Pemeriksaan Holter</p>
                <p class="text-3xl font-bold text-slate-900 tracking-tight mt-2 tabular-nums">
                    {{ $totalHolter }}
                </p>
                <p class="text-[11px] font-medium text-slate-400 mt-2 truncate">
                    {{ $labelPeriode ?? 'Seluruh arsip' }}
                </p>
            </div>

            {{-- Ikon Besar Blur di Sisi Kanan --}}
            <svg class="pointer-events-none select-none absolute -right-3 top-1/2 -translate-y-1/2 w-24 h-24 sm:w-28 sm:h-28 text-medblue/[0.15] blur-[2px] group-hover:blur-[1px] group-hover:scale-105 group-hover:text-medblue/[0.22] transition-all duration-300"
                 fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3 12h3.5l2.2-6 3.6 12 2.4-6H21"/>
            </svg>
        </div>

        {{-- Card 2: Pemeriksaan Bulan Ini / Porsi dari Total Arsip --}}
        <div class="group relative overflow-hidden bg-white px-5 py-5 sm:px-6 sm:py-6 rounded-2xl border border-slate-200/80 shadow-sm hover:border-medblue/30 hover:shadow-md transition-all duration-200">
            <div class="relative z-10 pr-16">
                @if($periodeAktif === 'semua')
                    <p class="text-xs font-medium text-slate-500">Pemeriksaan Bulan Ini</p>
                    <p class="text-3xl font-bold text-slate-900 tracking-tight mt-2 tabular-nums">
                        {{ $holterBulanIni }}
                    </p>
                    <p class="text-[11px] font-medium text-slate-400 mt-2 truncate">
                        {{ now('Asia/Jakarta')->translatedFormat('F Y') }}
                    </p>
                @else
                    <p class="text-xs font-medium text-slate-500">Porsi dari Total Arsip</p>
                    <p class="text-3xl font-bold text-slate-900 tracking-tight mt-2 tabular-nums">
                        {{ $persenPeriode ?? 0 }}%
                    </p>
                    <p class="text-[11px] font-medium text-slate-400 mt-2 truncate">
                        Dari {{ $totalKeseluruhan ?? 0 }} total arsip
                    </p>
                @endif
            </div>

            {{-- Ikon Besar Blur di Sisi Kanan --}}
            <svg class="pointer-events-none select-none absolute -right-3 top-1/2 -translate-y-1/2 w-24 h-24 sm:w-28 sm:h-28 text-medblue/[0.15] blur-[2px] group-hover:blur-[1px] group-hover:scale-105 group-hover:text-medblue/[0.22] transition-all duration-300"
                 fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5"/>
            </svg>
        </div>

        {{-- Card 3: Rata-rata Kualitas Sinyal --}}
        <div class="group relative overflow-hidden bg-white px-5 py-5 sm:px-6 sm:py-6 rounded-2xl border border-slate-200/80 shadow-sm hover:border-medblue/30 hover:shadow-md transition-all duration-200">
            <div class="relative z-10 pr-16">
                <p class="text-xs font-medium text-slate-500">Rata-rata Kualitas Sinyal</p>
                <p class="text-3xl font-bold text-slate-900 tracking-tight mt-2 tabular-nums">
                    {{ $rataSinyal !== null ? round($rataSinyal) . '%' : '-' }}
                </p>
                <p class="text-[11px] font-medium text-slate-400 mt-2 truncate">
                    {{ $labelSinyal ?? 'BTL-08 Holter' }}
                </p>
            </div>

            {{-- Ikon Besar Blur di Sisi Kanan --}}
            <svg class="pointer-events-none select-none absolute -right-3 top-1/2 -translate-y-1/2 w-24 h-24 sm:w-28 sm:h-28 text-medblue/[0.15] blur-[2px] group-hover:blur-[1px] group-hover:scale-105 group-hover:text-medblue/[0.22] transition-all duration-300"
                 fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
            </svg>
        </div>
    </div>

    {{-- Panel Pencatatan & Pelaporan + Ilustrasi Dokter Berlatar Gedung Rumah Sakit Minimalis --}}
    <div class="relative overflow-hidden bg-white rounded-2xl border border-slate-200/80 shadow-sm p-6 sm:p-8 flex flex-col-reverse md:flex-row items-center justify-between gap-8">
        {{-- Kolom Teks --}}
        <div class="relative z-10 space-y-3 text-center md:text-left max-w-xl">
            <h3 class="text-lg sm:text-xl font-bold text-slate-900 tracking-tight">
                Pencatatan &amp; Pelaporan Pemeriksaan BTL Holter ECG
            </h3>
            <p class="text-xs sm:text-sm text-slate-500 leading-relaxed">
                Kelola hasil pemeriksaan, pantau kualitas rekaman sinyal, dan cetak laporan pasien dengan standar format RSPAD Gatot Soebroto dalam satu alur kerja yang terpusat.
            </p>
            <div class="pt-2 flex flex-wrap items-center justify-center md:justify-start gap-2.5">
                <a href="{{ route('kardiologi.statistik') }}"
                   class="group inline-flex items-center gap-2.5 px-4 py-2.5 rounded-xl bg-medblue/10 hover:bg-medblue border border-medblue/25 hover:border-medblue text-medblue hover:text-white text-xs sm:text-sm font-semibold shadow-sm transition-all duration-200">
                    <svg class="w-4 h-4 text-medblue group-hover:text-white transition-colors" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z"/>
                    </svg>
                    <span>Lihat Statistik</span>
                    <svg class="w-3.5 h-3.5 text-medblue/80 group-hover:text-white group-hover:translate-x-0.5 transition-all duration-200" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 4.5L21 12m0 0l-7.5 7.5M21 12H3"/>
                    </svg>
                </a>
            </div>
        </div>

        {{-- Area Ilustrasi Dokter + Latar Gedung Rumah Sakit Minimalis --}}
        <div class="relative z-10 shrink-0 w-72 sm:w-80 h-52 sm:h-56 flex items-end justify-center md:mr-2">
            <svg viewBox="0 0 340 220"
                 fill="none"
                 xmlns="http://www.w3.org/2000/svg"
                 aria-hidden="true"
                 class="absolute inset-0 w-full h-full pointer-events-none select-none">
                <rect x="26" y="106" width="64" height="106" rx="4" fill="#f1f5f9" stroke="#cbd5e1" stroke-width="1.2"/>
                <rect x="38" y="120" width="12" height="16" rx="2" fill="#e2e8f0"/>
                <rect x="58" y="120" width="12" height="16" rx="2" fill="#e2e8f0"/>
                <rect x="38" y="146" width="12" height="16" rx="2" fill="#e2e8f0"/>
                <rect x="58" y="146" width="12" height="16" rx="2" fill="#e2e8f0"/>
                <rect x="38" y="172" width="12" height="16" rx="2" fill="#e2e8f0"/>
                <rect x="58" y="172" width="12" height="16" rx="2" fill="#e2e8f0"/>

                <rect x="250" y="106" width="64" height="106" rx="4" fill="#f1f5f9" stroke="#cbd5e1" stroke-width="1.2"/>
                <rect x="270" y="120" width="12" height="16" rx="2" fill="#e2e8f0"/>
                <rect x="290" y="120" width="12" height="16" rx="2" fill="#e2e8f0"/>
                <rect x="270" y="146" width="12" height="16" rx="2" fill="#e2e8f0"/>
                <rect x="290" y="146" width="12" height="16" rx="2" fill="#e2e8f0"/>
                <rect x="270" y="172" width="12" height="16" rx="2" fill="#e2e8f0"/>
                <rect x="290" y="172" width="12" height="16" rx="2" fill="#e2e8f0"/>

                <rect x="86" y="42" width="168" height="170" rx="6" fill="#edf7f2" stroke="#c0decb" stroke-width="1.3"/>
                <rect x="80" y="36" width="180" height="9" rx="3" fill="#daf0e4" stroke="#c0decb" stroke-width="1.2"/>

                <rect x="151" y="16" width="38" height="24" rx="5" fill="#ffffff" stroke="#c0decb" stroke-width="1.2"/>
                <rect x="167.5" y="21.5" width="5" height="13" rx="1" fill="#1e5c40" opacity="0.8"/>
                <rect x="163.5" y="25.5" width="13" height="5" rx="1" fill="#1e5c40" opacity="0.8"/>

                <rect x="104" y="60" width="18" height="20" rx="2.5" fill="#d5ece0"/>
                <rect x="134" y="60" width="18" height="20" rx="2.5" fill="#d5ece0"/>
                <rect x="188" y="60" width="18" height="20" rx="2.5" fill="#d5ece0"/>
                <rect x="218" y="60" width="18" height="20" rx="2.5" fill="#d5ece0"/>

                <rect x="104" y="92" width="18" height="20" rx="2.5" fill="#d5ece0"/>
                <rect x="134" y="92" width="18" height="20" rx="2.5" fill="#d5ece0"/>
                <rect x="188" y="92" width="18" height="20" rx="2.5" fill="#d5ece0"/>
                <rect x="218" y="92" width="18" height="20" rx="2.5" fill="#d5ece0"/>

                <rect x="104" y="124" width="18" height="20" rx="2.5" fill="#d5ece0"/>
                <rect x="134" y="124" width="18" height="20" rx="2.5" fill="#d5ece0"/>
                <rect x="188" y="124" width="18" height="20" rx="2.5" fill="#d5ece0"/>
                <rect x="218" y="124" width="18" height="20" rx="2.5" fill="#d5ece0"/>

                <rect x="142" y="162" width="56" height="50" rx="3" fill="#daf0e4" stroke="#c0decb" stroke-width="1.2"/>
                <line x1="170" y1="162" x2="170" y2="212" stroke="#c0decb" stroke-width="1.2"/>
                <rect x="134" y="156" width="72" height="7" rx="2.5" fill="#c3e2d1"/>

                <line x1="8" y1="212" x2="332" y2="212" stroke="#cbd5e1" stroke-width="1.5" stroke-linecap="round"/>
            </svg>

            <img src="{{ asset('images/undraw_doctors-orders_a8sv.svg') }}"
                 alt="Ilustrasi Pemeriksaan Dokter"
                 class="relative z-10 h-44 sm:h-48 w-auto object-contain mb-1.5 select-none">
        </div>
    </div>
</div>
@endsection

@push('scripts')
@php
    $daftarHolter = $dataHolter ?? collect();
@endphp

{{-- Modal Data Holter (Simpel, Elegan, & Beranimasi Halus) --}}
<div id="holter-modal"
     role="dialog"
     aria-modal="true"
     aria-hidden="true"
     aria-labelledby="holter-modal-title"
     onclick="if (event.target === this) tutupModalHolter()"
     class="fixed inset-0 z-[9990] bg-slate-900/45 flex items-center justify-center p-4 sm:p-6">

    <div id="holter-modal-panel"
         class="w-full max-w-4xl max-h-[84vh] bg-white rounded-2xl border border-slate-200/90 shadow-2xl shadow-slate-950/20 flex flex-col overflow-hidden">

        {{-- Header Modal: Logo RSPAD | TNI di Kiri, Judul, Pencarian, & Tutup --}}
        <div class="px-6 py-3.5 bg-white border-b border-slate-100 flex flex-wrap sm:flex-nowrap items-center justify-between gap-2.5 shrink-0">
            <div class="flex items-center gap-3 min-w-0">
                <div class="flex items-center gap-2 pr-3 border-r border-slate-200 shrink-0 select-none">
                    <img src="{{ asset('images/logo.png') }}" alt="RSPAD Gatot Soebroto" class="h-6 w-auto object-contain">
                    <span class="h-4 w-px bg-slate-200" aria-hidden="true"></span>
                    <img src="{{ asset('images/logo-tni.png') }}" alt="TNI" class="h-6 w-auto object-contain" onerror="this.style.display='none'">
                </div>
                <div class="flex items-center gap-2 min-w-0">
                    <h3 id="holter-modal-title" class="text-sm sm:text-base font-semibold text-slate-900 truncate">
                        Data Holter
                    </h3>
                    @if($daftarHolter->isNotEmpty())
                        <span id="holter-modal-count"
                              class="px-2 py-0.5 rounded-full bg-slate-100 text-[11px] font-semibold text-slate-600 tabular-nums shrink-0">
                            {{ $daftarHolter->count() }}
                        </span>
                    @endif
                </div>
            </div>

            @if($daftarHolter->isNotEmpty())
                <div class="relative order-3 sm:order-2 w-full sm:w-60 sm:ml-auto">
                    <svg class="w-3.5 h-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35m0 0A7.5 7.5 0 104.5 4.5a7.5 7.5 0 0012.15 12.15z"/>
                    </svg>
                    <input type="text"
                           id="holter-modal-search"
                           oninput="cariDataModalHolter(this.value)"
                           placeholder="Cari pasien, No. RM, dokter..."
                           class="w-full pl-8 pr-3 py-1.5 rounded-lg bg-slate-50 focus:bg-white border border-slate-200 focus:border-medblue focus:ring-2 focus:ring-medblue/15 text-xs text-slate-800 outline-none transition">
                </div>
            @endif

            <button type="button"
                    onclick="tutupModalHolter()"
                    aria-label="Tutup Modal"
                    class="order-2 sm:order-3 p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition shrink-0">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                </svg>
            </button>
        </div>

        {{-- Isi Modal --}}
        <div class="flex-1 min-h-0 overflow-y-auto">
            @if($daftarHolter->isEmpty())
                {{-- Empty State dengan Ilustrasi undraw_medicine_hqqg.svg --}}
                <div class="px-6 py-12 text-center">
                    <div class="max-w-sm mx-auto flex flex-col items-center">
                        <img src="{{ asset('images/undraw_medicine_hqqg.svg') }}"
                             alt="Belum ada data pemeriksaan Holter"
                             class="w-28 sm:w-32 h-auto object-contain mb-4 select-none pointer-events-none"
                             onerror="this.classList.add('hidden'); this.nextElementSibling.classList.remove('hidden');">

                        <div class="hidden w-14 h-14 rounded-2xl bg-slate-100 border border-slate-200 text-medblue items-center justify-center mb-4">
                            <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 12h3.5l2.2-6 3.6 12 2.4-6H21"/>
                            </svg>
                        </div>

                        @if($isFiltered)
                            <h4 class="text-sm font-semibold text-slate-800">Data tidak ditemukan</h4>
                            <p class="text-xs text-slate-500 mt-1 leading-relaxed">
                                Tidak ada pemeriksaan Holter ECG yang sesuai dengan filter yang sedang aktif.
                            </p>
                            <a href="{{ route('kardiologi.dashboard') }}"
                               class="mt-4 inline-flex items-center px-4 py-2 text-xs font-medium bg-slate-100 hover:bg-slate-200 text-slate-800 rounded-xl transition">
                                Reset Filter
                            </a>
                        @else
                            <h4 class="text-sm font-semibold text-slate-800">Belum ada data pemeriksaan Holter</h4>
                            <p class="text-xs text-slate-500 mt-1 leading-relaxed">
                                Mulai catat hasil pemeriksaan BTL CardioPoint Holter ECG pertama untuk pasien.
                            </p>
                            <a href="{{ route('kardiologi.holter.create') }}"
                               class="mt-4 inline-flex items-center gap-1.5 px-4 py-2 text-xs font-medium bg-gradient-to-r from-[#0f2e22] via-[#14532d] to-[#1e5c40] hover:from-[#0b2319] hover:via-[#114224] hover:to-[#184c35] text-white rounded-xl shadow-sm transition">
                                <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/>
                                </svg>
                                <span>Input Pemeriksaan Pertama</span>
                            </a>
                        @endif
                    </div>
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse">
                        <thead class="sticky top-0 z-10 bg-white border-b border-slate-200/80 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                            <tr>
                                <th class="py-3 pl-6 pr-3">Pasien</th>
                                <th class="py-3 px-3 whitespace-nowrap">No. RM</th>
                                <th class="py-3 px-3 whitespace-nowrap">Tanggal Tes</th>
                                <th class="py-3 px-3 whitespace-nowrap">Durasi &amp; Sinyal</th>
                                <th class="py-3 pl-3 pr-6 text-right whitespace-nowrap">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="holter-modal-tbody" class="divide-y divide-slate-100 text-xs">
                            @foreach($daftarHolter as $item)
                                @php
                                    $isMale = ($item->jenis_kelamin ?? null) === 'L';
                                    $inisial = collect(explode(' ', trim($item->nama_pasien ?? '')))
                                        ->filter()
                                        ->take(2)
                                        ->map(fn($w) => mb_strtoupper(mb_substr($w, 0, 1)))
                                        ->implode('');
                                    $tglTes = $item->tanggal_tes
                                        ? \Carbon\Carbon::parse($item->tanggal_tes)->timezone('Asia/Jakarta')
                                        : null;
                                    $searchKey = strtolower(trim(implode(' ', [
                                        $item->nama_pasien ?? '',
                                        $item->no_rm ?? '',
                                        $item->nama_dokter ?? '',
                                        $tglTes ? $tglTes->format('d M Y') : '',
                                    ])));
                                @endphp
                                <tr data-holter-row
                                    data-search="{{ $searchKey }}"
                                    class="hover:bg-slate-50/80 transition-colors">
                                    <td class="py-3.5 pl-6 pr-3">
                                        <div class="flex items-center gap-3">
                                            <div class="w-8 h-8 rounded-full bg-slate-100 border border-slate-200 text-medblue flex items-center justify-center text-[11px] font-bold shrink-0">
                                                {{ $inisial ?: 'P' }}
                                            </div>
                                            <div class="min-w-0">
                                                <div class="font-semibold text-slate-900 truncate max-w-[210px]">
                                                    {{ $item->nama_pasien }}
                                                </div>
                                                <div class="text-[11px] text-slate-500 mt-0.5 truncate max-w-[210px]">
                                                    {{ $isMale ? 'Laki-laki' : 'Perempuan' }}, {{ $item->umur }} th
                                                    @if(!empty($item->nama_dokter))
                                                        &bull; {{ $item->nama_dokter }}
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                    </td>

                                    <td class="py-3.5 px-3 whitespace-nowrap">
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-md bg-slate-100 border border-slate-200 text-slate-800 font-mono text-[11px] font-semibold">
                                            {{ $item->no_rm }}
                                        </span>
                                    </td>

                                    <td class="py-3.5 px-3 whitespace-nowrap">
                                        @if($tglTes)
                                            <div class="text-slate-800 font-medium">{{ $tglTes->format('d M Y') }}</div>
                                            <div class="text-[11px] text-slate-400">{{ $tglTes->format('H:i') }} WIB</div>
                                        @else
                                            <span class="text-slate-400">-</span>
                                        @endif
                                    </td>

                                    <td class="py-3.5 px-3 whitespace-nowrap">
                                        <div class="flex items-center gap-1.5">
                                            <span class="font-mono font-semibold text-slate-800">
                                                {{ $item->durasi_rekam ?? '-' }}
                                            </span>
                                            <span class="px-1.5 py-0.5 rounded bg-slate-100 border border-slate-200 text-slate-800 text-[11px] font-semibold tabular-nums">
                                                {{ $item->kualitas_sinyal !== null ? $item->kualitas_sinyal . '%' : '-' }}
                                            </span>
                                        </div>
                                        @if(!empty($item->jumlah_lead))
                                            <div class="text-[11px] text-slate-400 mt-0.5">{{ $item->jumlah_lead }} Leads</div>
                                        @endif
                                    </td>

                                    <td class="py-3.5 pl-3 pr-6 whitespace-nowrap text-right">
                                        <div class="inline-flex items-center gap-1.5">
                                            <a href="{{ route('kardiologi.holter.cetak', $item) }}"
                                               target="_blank"
                                               title="Cetak Laporan A4"
                                               class="group inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-slate-100 border border-slate-200 text-slate-700 hover:bg-medblue hover:border-medblue hover:text-white text-[11px] font-medium transition">
                                                <svg class="w-3.5 h-3.5 text-medblue group-hover:text-white transition" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0110.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0l.229 2.523a1.125 1.125 0 01-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0021 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 00-1.913-.247M6.34 18H5.25A2.25 2.25 0 013 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 011.913-.247m10.5 0a48.536 48.536 0 00-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5z"/>
                                                </svg>
                                                <span>Cetak</span>
                                            </a>

                                            <a href="{{ route('kardiologi.holter.edit', $item) }}"
                                               title="Edit Data"
                                               class="inline-flex items-center px-2.5 py-1.5 rounded-lg bg-white border border-slate-200 text-slate-600 hover:bg-slate-100 hover:text-slate-900 text-[11px] font-medium transition">
                                                Edit
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{-- Empty State Saat Pencarian Modal Tidak Cocok --}}
                <div id="holter-modal-empty-search" class="hidden px-6 py-10 text-center">
                    <div class="max-w-xs mx-auto flex flex-col items-center">
                        <img src="{{ asset('images/undraw_medicine_hqqg.svg') }}"
                             alt="Data tidak ditemukan"
                             class="w-24 h-auto object-contain mb-3 select-none pointer-events-none"
                             onerror="this.style.display='none'">
                        <h4 class="text-sm font-semibold text-slate-800">Data tidak ditemukan</h4>
                        <p class="text-xs text-slate-500 mt-1">
                            Coba kata kunci nama pasien, nomor RM, atau dokter lainnya.
                        </p>
                    </div>
                </div>
            @endif
        </div>

        {{-- Footer Modal Minimalis --}}
        <div class="px-6 py-3.5 bg-white border-t border-slate-100 flex items-center justify-between gap-3 shrink-0">
            <a href="{{ route('kardiologi.holter.index') }}"
               class="inline-flex items-center gap-1.5 text-xs font-medium text-medblue hover:text-mednavy transition">
                <span>Kelola di Halaman Penuh</span>
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 4.5L21 12m0 0l-7.5 7.5M21 12H3"/>
                </svg>
            </a>

            <button type="button"
                    onclick="tutupModalHolter()"
                    class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold transition">
                Tutup
            </button>
        </div>
    </div>
</div>

<script>
    function updateUcapanSelamat() {
        const jamStr = new Intl.DateTimeFormat('en-GB', {
            hour: '2-digit',
            hour12: false,
            timeZone: 'Asia/Jakarta'
        }).format(new Date());
        const jam = parseInt(jamStr, 10);

        const titleEl = document.getElementById('greeting-title');
        if (!titleEl) return;

        if (jam >= 4 && jam < 11) {
            titleEl.textContent = 'Selamat Pagi';
        } else if (jam >= 11 && jam < 15) {
            titleEl.textContent = 'Selamat Siang';
        } else if (jam >= 15 && jam < 18) {
            titleEl.textContent = 'Selamat Sore';
        } else {
            titleEl.textContent = 'Selamat Malam';
        }
    }
    updateUcapanSelamat();
    setInterval(updateUcapanSelamat, 60000);

    /* --- Modal Data Holter --- */
    function bukaModalHolter() {
        toggleFilterDropdown(false);
        const modal = document.getElementById('holter-modal');
        if (!modal) return;
        modal.setAttribute('aria-hidden', 'false');
        requestAnimationFrame(() => {
            modal.classList.add('open');
        });
        setTimeout(() => {
            document.getElementById('holter-modal-search')?.focus();
        }, 180);
    }

    function tutupModalHolter() {
        const modal = document.getElementById('holter-modal');
        if (!modal) return;
        modal.classList.remove('open');
        modal.setAttribute('aria-hidden', 'true');
    }

    function cariDataModalHolter(keyword) {
        const q = keyword.trim().toLowerCase();
        const rows = document.querySelectorAll('[data-holter-row]');
        const emptyBox = document.getElementById('holter-modal-empty-search');
        const countEl = document.getElementById('holter-modal-count');
        let visible = 0;

        rows.forEach((row) => {
            const hay = row.dataset.search || '';
            const match = !q || hay.includes(q);
            row.classList.toggle('hidden', !match);
            if (match) visible++;
        });

        if (countEl) countEl.textContent = visible;
        if (emptyBox) emptyBox.classList.toggle('hidden', visible > 0 || rows.length === 0);
    }

    /* --- Dropdown Filter --- */
    function toggleFilterDropdown(forceState = null) {
        const menu = document.getElementById('filter-dropdown-menu');
        const btn = document.getElementById('filter-dropdown-btn');
        const chevron = document.getElementById('filter-chevron');
        if (!menu || !btn || !chevron) return;

        const isOpen = menu.classList.contains('open');
        const shouldOpen = forceState !== null ? forceState : !isOpen;

        menu.classList.toggle('open', shouldOpen);
        btn.classList.toggle('is-open', shouldOpen);
        btn.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');
        chevron.classList.toggle('rotate-180', shouldOpen);
    }

    document.addEventListener('click', function (e) {
        const wrapper = document.getElementById('filter-dropdown-wrapper');
        if (wrapper && !wrapper.contains(e.target)) {
            toggleFilterDropdown(false);
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            toggleFilterDropdown(false);
            tutupModalHolter();
        }
    });

    function pilihPeriode(periode) {
        const input = document.getElementById('filter-periode-input');
        const customPanel = document.getElementById('custom-range-panel');
        if (!input) return;

        input.value = periode;

        document.querySelectorAll('[data-periode-btn]').forEach((btn) => {
            const isActive = btn.dataset.periodeBtn === periode;
            btn.classList.toggle('bg-medblue/10', isActive);
            btn.classList.toggle('border-medblue', isActive);
            btn.classList.toggle('text-medblue', isActive);
            btn.classList.toggle('font-semibold', isActive);
            btn.classList.toggle('bg-white', !isActive);
            btn.classList.toggle('border-slate-200', !isActive);
            btn.classList.toggle('text-slate-600', !isActive);
            btn.classList.toggle('hover:bg-slate-50', !isActive);
            btn.classList.toggle('hover:text-slate-900', !isActive);
        });

        if (periode === 'custom') {
            customPanel?.classList.remove('hidden');
            customPanel?.classList.add('grid');
            document.getElementById('tanggal_mulai')?.focus();
        } else {
            customPanel?.classList.add('hidden');
            customPanel?.classList.remove('grid');
            const mulai = document.getElementById('tanggal_mulai');
            const selesai = document.getElementById('tanggal_selesai');
            if (mulai) mulai.value = '';
            if (selesai) selesai.value = '';
        }
    }
</script>
@endpush
