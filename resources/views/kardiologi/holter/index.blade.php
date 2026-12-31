@extends('layouts.app')

@section('title', 'BTL Holter ECG - RSPAD Gatot Soebroto')
@section('page-title', 'Pemeriksaan BTL CardioPoint — Holter ECG')

@push('styles')
<style>
    /* Animasi Modal Detail & Preview Cetak */
    .holter-modal-backdrop {
        opacity: 0;
        visibility: hidden;
        pointer-events: none;
        backdrop-filter: blur(0px);
        transition: opacity 200ms ease, backdrop-filter 220ms ease, visibility 200ms ease;
    }
    .holter-modal-backdrop.open {
        opacity: 1;
        visibility: visible;
        pointer-events: auto;
        backdrop-filter: blur(3px);
    }
    .holter-modal-panel {
        opacity: 0;
        transform: translateY(16px) scale(0.97);
        transition: opacity 200ms ease, transform 250ms cubic-bezier(0.16, 1, 0.3, 1);
    }
    .holter-modal-backdrop.open .holter-modal-panel {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
</style>
@endpush

@section('content')
<div class="max-w-7xl mx-auto h-full flex flex-col gap-4">
    {{-- Header Banner & Tombol Utama --}}
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 bg-white p-4 sm:p-5 rounded-2xl border border-slate-200/80 shadow-sm shrink-0">
        <div class="flex items-start gap-3.5">
            <div class="w-11 h-11 rounded-xl bg-slate-100 border border-slate-200 text-medblue flex items-center justify-center shrink-0">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 12h3.5l2.2-6 3.6 12 2.4-6H21"/>
                </svg>
            </div>
            <div>
                <h2 class="text-base font-semibold text-slate-900">Data Pemeriksaan Holter ECG</h2>
                <p class="text-xs text-slate-500 mt-0.5">
                    Rekam hasil pemeriksaan BTL-08 Holter dan cetak laporan standar A4.
                </p>
            </div>
        </div>

        <a href="{{ route('kardiologi.holter.create') }}"
           class="inline-flex items-center justify-center gap-2 px-4 py-2.5 text-sm font-medium bg-gradient-to-r from-[#0f2e22] via-[#14532d] to-[#1e5c40] hover:from-[#0b2319] hover:via-[#114224] hover:to-[#184c35] text-white rounded-xl shadow-sm transition duration-150 shrink-0">
            <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/>
            </svg>
            <span>Tambah Pemeriksaan</span>
        </a>
    </div>

    {{-- Card Tabel Fleksibel (Scroll Internal, Footer Tetap Diam) --}}
    <div class="bg-white rounded-2xl border border-slate-200/80 shadow-sm flex-1 min-h-[280px] flex flex-col overflow-hidden">
        {{-- Search & Info Bar --}}
        <div class="p-4 sm:px-6 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 shrink-0">
            <form method="GET" action="{{ route('kardiologi.holter.index') }}" class="flex items-center gap-2 w-full sm:max-w-md">
                <div class="relative flex-1">
                    <span class="absolute inset-y-0 left-0 pl-3 flex items-center text-slate-400 pointer-events-none">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35m0 0A7.5 7.5 0 104.5 4.5a7.5 7.5 0 0012.15 12.15z"/>
                        </svg>
                    </span>
                    <input type="text"
                           name="search"
                           value="{{ request('search') }}"
                           placeholder="Cari No. RM atau Nama Pasien..."
                           class="w-full pl-9 pr-3 py-2 text-sm bg-slate-50 border border-slate-200 rounded-xl focus:bg-white focus:outline-none focus:ring-2 focus:ring-medblue/25 focus:border-medblue transition">
                </div>

                <button type="submit"
                        class="px-4 py-2 text-sm font-medium bg-gradient-to-r from-[#0f2e22] via-[#14532d] to-[#1e5c40] hover:from-[#0b2319] hover:via-[#114224] hover:to-[#184c35] text-white rounded-xl transition">
                    Cari
                </button>

                @if(request()->filled('search'))
                    <a href="{{ route('kardiologi.holter.index') }}"
                       class="px-3 py-2 text-sm font-medium bg-slate-100 hover:bg-slate-200 text-slate-800 rounded-xl transition">
                        Reset
                    </a>
                @endif
            </form>

            <div class="text-xs text-slate-500">
                @if($dataHolter->total() > 0)
                    Menampilkan <span class="font-semibold text-slate-800">{{ $dataHolter->firstItem() }}–{{ $dataHolter->lastItem() }}</span>
                    dari <span class="font-semibold text-slate-800">{{ $dataHolter->total() }}</span> data
                @else
                    0 data ditemukan
                @endif
            </div>
        </div>

        {{-- Area Tabel (Scroll Vertikal & Horizontal) --}}
        @if($dataHolter->isEmpty())
            <div class="flex-1 flex items-center justify-center px-6 py-10 text-center">
                <div class="max-w-sm mx-auto flex flex-col items-center">
                    <img src="{{ asset('images/undraw_medicine_hqqg.svg') }}"
                         alt="Belum ada data pemeriksaan Holter"
                         class="w-28 sm:w-32 h-auto object-contain mb-3 select-none pointer-events-none"
                         onerror="this.classList.add('hidden'); this.nextElementSibling.classList.remove('hidden');">

                    <div class="hidden w-14 h-14 rounded-2xl bg-slate-100 border border-slate-200 text-medblue items-center justify-center mb-4">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 12h3.5l2.2-6 3.6 12 2.4-6H21"/>
                        </svg>
                    </div>

                    @if(request()->filled('search'))
                        <h3 class="text-sm font-semibold text-slate-800">Data tidak ditemukan</h3>
                        <p class="text-xs text-slate-500 mt-1">
                            Tidak ada pemeriksaan Holter dengan kata kunci "{{ request('search') }}".
                        </p>
                        <a href="{{ route('kardiologi.holter.index') }}"
                           class="mt-4 inline-flex items-center px-4 py-2 text-xs font-medium bg-slate-100 hover:bg-slate-200 text-slate-800 rounded-xl transition">
                            Tampilkan Semua Data
                        </a>
                    @else
                        <h3 class="text-sm font-semibold text-slate-800">Belum ada data pemeriksaan Holter</h3>
                        <p class="text-xs text-slate-500 mt-1">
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
            <div class="flex-1 overflow-auto">
                <table class="w-full min-w-[1440px] text-sm text-left border-separate border-spacing-0">
                    <thead class="text-slate-500 text-[11px] font-semibold uppercase tracking-wider">
                        <tr>
                            <th class="sticky top-0 lg:left-0 z-20 w-14 min-w-[56px] max-w-[56px] bg-slate-50 px-3 py-3.5 text-center whitespace-nowrap border-b border-slate-200/80">
                                No
                            </th>
                            <th class="sticky top-0 lg:left-14 z-20 bg-slate-50 px-4 py-3.5 whitespace-nowrap border-b border-slate-200/80 lg:border-r lg:border-slate-200/70">
                                Pasien
                            </th>
                            <th class="sticky top-0 z-10 bg-slate-50 px-4 py-3.5 whitespace-nowrap border-b border-slate-200/80">
                                No. RM
                            </th>
                            <th class="sticky top-0 z-10 bg-slate-50 px-4 py-3.5 whitespace-nowrap border-b border-slate-200/80">
                                Jenis Kelamin
                            </th>
                            <th class="sticky top-0 z-10 bg-slate-50 px-4 py-3.5 whitespace-nowrap border-b border-slate-200/80">
                                Umur
                            </th>
                            <th class="sticky top-0 z-10 bg-slate-50 px-4 py-3.5 whitespace-nowrap border-b border-slate-200/80">
                                Alasan Pemeriksaan
                            </th>
                            <th class="sticky top-0 z-10 bg-slate-50 px-4 py-3.5 whitespace-nowrap border-b border-slate-200/80">
                                Tanggal Tes
                            </th>
                            <th class="sticky top-0 z-10 bg-slate-50 px-4 py-3.5 whitespace-nowrap border-b border-slate-200/80">
                                Waktu
                            </th>
                            <th class="sticky top-0 z-10 bg-slate-50 px-4 py-3.5 whitespace-nowrap border-b border-slate-200/80">
                                Durasi Rekam
                            </th>
                            <th class="sticky top-0 z-10 bg-slate-50 px-4 py-3.5 whitespace-nowrap border-b border-slate-200/80">
                                Kualitas Sinyal
                            </th>
                            <th class="sticky top-0 z-10 bg-slate-50 px-4 py-3.5 whitespace-nowrap border-b border-slate-200/80">
                                Jumlah Lead
                            </th>
                            <th class="sticky top-0 z-10 bg-slate-50 px-4 py-3.5 whitespace-nowrap border-b border-slate-200/80">
                                Dokter Pemeriksa
                            </th>
                            <th class="sticky top-0 z-10 bg-slate-50 px-4 py-3.5 whitespace-nowrap border-b border-slate-200/80">
                                Jabatan Dokter
                            </th>
                            <th class="sticky top-0 md:right-0 z-20 bg-slate-50 px-5 py-3.5 whitespace-nowrap text-right border-b border-slate-200/80 md:border-l md:border-slate-200/70 md:shadow-[-6px_0_10px_-8px_rgba(15,23,42,0.12)]">
                                Aksi
                            </th>
                        </tr>
                    </thead>

                    <tbody class="[&>tr:last-child>td]:border-b-0">
                        @foreach($dataHolter as $item)
                            @php
                                $nomorUrut = ($dataHolter->firstItem() ?? 1) + $loop->index;
                                $isMale = $item->jenis_kelamin === 'L';
                            @endphp
                            <tr class="group/row hover:bg-slate-50/90 transition-colors duration-150">
                                {{-- Nomor Urut (Sticky Kiri) --}}
                                <td class="lg:sticky lg:left-0 z-10 w-14 min-w-[56px] max-w-[56px] bg-white group-hover/row:bg-slate-50 px-3 py-3.5 text-center text-xs font-semibold text-slate-500 tabular-nums border-b border-slate-100 transition-colors">
                                    {{ $nomorUrut }}
                                </td>

                                {{-- Pasien Tanpa Inisial (Sticky Kiri, Klik untuk Detail) --}}
                                <td class="lg:sticky lg:left-14 z-10 bg-white group-hover/row:bg-slate-50 px-4 py-3.5 whitespace-nowrap border-b border-slate-100 lg:border-r lg:border-slate-100 transition-colors">
                                    <button type="button"
                                            onclick="bukaModalDetail({{ $item->id }})"
                                            class="font-semibold text-slate-900 hover:text-medblue text-left transition-colors">
                                        {{ $item->nama_pasien }}
                                    </button>
                                </td>

                                {{-- No. RM --}}
                                <td class="px-4 py-3.5 whitespace-nowrap border-b border-slate-100">
                                    <span class="inline-flex items-center px-2.5 py-1 rounded-lg bg-slate-100 border border-slate-200 text-slate-800 font-mono text-xs font-semibold">
                                        {{ $item->no_rm }}
                                    </span>
                                </td>

                                {{-- Jenis Kelamin --}}
                                <td class="px-4 py-3.5 whitespace-nowrap text-slate-700 border-b border-slate-100">
                                    {{ $isMale ? 'Laki-laki' : 'Perempuan' }}
                                </td>

                                {{-- Umur --}}
                                <td class="px-4 py-3.5 whitespace-nowrap text-slate-700 tabular-nums border-b border-slate-100">
                                    {{ $item->umur }} th
                                </td>

                                {{-- Alasan Pemeriksaan --}}
                                <td class="px-4 py-3.5 max-w-[240px] border-b border-slate-100">
                                    <span class="block truncate text-slate-600">
                                        {{ $item->alasan_pemeriksaan ?: '-' }}
                                    </span>
                                </td>

                                {{-- Tanggal Tes --}}
                                <td class="px-4 py-3.5 whitespace-nowrap text-slate-800 font-medium border-b border-slate-100">
                                    {{ $item->tanggal_tes->format('d M Y') }}
                                </td>

                                {{-- Waktu --}}
                                <td class="px-4 py-3.5 whitespace-nowrap text-xs text-slate-500 tabular-nums border-b border-slate-100">
                                    {{ $item->tanggal_tes->format('H:i') }} WIB
                                </td>

                                {{-- Durasi Rekam --}}
                                <td class="px-4 py-3.5 whitespace-nowrap font-mono text-xs font-semibold text-slate-800 border-b border-slate-100">
                                    {{ $item->durasi_rekam ?? '-' }}
                                </td>

                                {{-- Kualitas Sinyal --}}
                                <td class="px-4 py-3.5 whitespace-nowrap border-b border-slate-100">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-md text-xs font-semibold bg-slate-100 border border-slate-200 text-slate-800 tabular-nums">
                                        {{ $item->kualitas_sinyal }}%
                                    </span>
                                </td>

                                {{-- Jumlah Lead --}}
                                <td class="px-4 py-3.5 whitespace-nowrap text-slate-700 tabular-nums border-b border-slate-100">
                                    {{ $item->jumlah_lead }} Leads
                                </td>

                                {{-- Dokter Pemeriksa --}}
                                <td class="px-4 py-3.5 whitespace-nowrap text-slate-800 font-medium border-b border-slate-100">
                                    {{ $item->nama_dokter }}
                                </td>

                                {{-- Jabatan Dokter --}}
                                <td class="px-4 py-3.5 max-w-[220px] border-b border-slate-100">
                                    <span class="block truncate text-xs text-slate-500">
                                        {{ $item->jabatan_dokter ?: '-' }}
                                    </span>
                                </td>

                                {{-- Aksi (Sticky Kanan) --}}
                                <td class="md:sticky md:right-0 z-10 bg-white group-hover/row:bg-slate-50 px-5 py-3.5 whitespace-nowrap text-right border-b border-slate-100 md:border-l md:border-slate-100 md:shadow-[-6px_0_10px_-8px_rgba(15,23,42,0.12)] transition-colors">
                                    <div class="inline-flex items-center justify-end gap-1.5">
                                        {{-- Detail Modal --}}
                                        <button type="button"
                                                onclick="bukaModalDetail({{ $item->id }})"
                                                class="group inline-flex items-center gap-1.5 px-2.5 py-1.5 text-xs font-medium bg-slate-100 border border-slate-200 text-slate-800 hover:bg-medblue hover:border-medblue hover:text-white rounded-lg transition">
                                            <svg class="w-3.5 h-3.5 text-slate-600 group-hover:text-white transition" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z"/>
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                                            </svg>
                                            <span>Detail</span>
                                        </button>

                                        {{-- Preview Cetak A4 --}}
                                        <button type="button"
                                                onclick="bukaPreviewCetak({{ $item->id }})"
                                                class="group inline-flex items-center gap-1.5 px-2.5 py-1.5 text-xs font-medium bg-slate-100 border border-slate-200 text-slate-800 hover:bg-medblue hover:border-medblue hover:text-white rounded-lg transition">
                                            <svg class="w-3.5 h-3.5 text-medblue group-hover:text-white transition" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0110.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0l.229 2.523a1.125 1.125 0 01-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0021 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 00-1.913-.247M6.34 18H5.25A2.25 2.25 0 013 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 011.913-.247m10.5 0a48.536 48.536 0 00-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5z"/>
                                            </svg>
                                            <span>Cetak</span>
                                        </button>

                                        {{-- Edit --}}
                                        <a href="{{ route('kardiologi.holter.edit', $item) }}"
                                           class="group inline-flex items-center gap-1.5 px-2.5 py-1.5 text-xs font-medium bg-slate-100 border border-slate-200 text-slate-800 hover:bg-medblue hover:border-medblue hover:text-white rounded-lg transition">
                                            <svg class="w-3.5 h-3.5 text-slate-600 group-hover:text-white transition" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931z"/>
                                            </svg>
                                            <span>Edit</span>
                                        </a>

                                        {{-- Hapus --}}
                                        <form action="{{ route('kardiologi.holter.destroy', $item) }}"
                                              method="POST"
                                              class="inline-block form-hapus">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit"
                                                    class="group inline-flex items-center gap-1.5 px-2.5 py-1.5 text-xs font-medium bg-slate-100 border border-slate-200 text-slate-800 hover:bg-slate-800 hover:border-slate-800 hover:text-white rounded-lg transition">
                                                <svg class="w-3.5 h-3.5 text-slate-600 group-hover:text-white transition" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 01-2.244 2.077H8.084a2.25 2.25 0 01-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 00-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 00-7.5 0"/>
                                                </svg>
                                                <span>Hapus</span>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        {{-- Pagination Tetap di Bawah Card Tabel --}}
        @if($dataHolter->hasPages())
            <div class="px-6 py-3.5 border-t border-slate-100 bg-slate-50/50 shrink-0">
                {{ $dataHolter->links() }}
            </div>
        @endif
    </div>
</div>
@endsection

@push('scripts')
@php
    $holterMap = $dataHolter->getCollection()->mapWithKeys(function ($item) {
        $tglTes = $item->tanggal_tes
            ? \Carbon\Carbon::parse($item->tanggal_tes)->timezone('Asia/Jakarta')
            : null;
        $createdAt = $item->created_at
            ? \Carbon\Carbon::parse($item->created_at)->timezone('Asia/Jakarta')
            : null;
        $updatedAt = $item->updated_at
            ? \Carbon\Carbon::parse($item->updated_at)->timezone('Asia/Jakarta')
            : null;

        return [
            $item->id => [
                'id' => $item->id,
                'attributes' => $item->toArray(),
                'meta' => [
                    'jenis_kelamin_label' => $item->jenis_kelamin === 'L' ? 'Laki-laki' : 'Perempuan',
                    'tanggal_tes_label'   => $tglTes ? $tglTes->translatedFormat('l, d F Y') : '-',
                    'waktu_tes_label'     => $tglTes ? $tglTes->format('H:i') . ' WIB' : '-',
                    'created_at_label'    => $createdAt ? $createdAt->format('d M Y, H:i') . ' WIB' : '-',
                    'updated_at_label'    => $updatedAt ? $updatedAt->format('d M Y, H:i') . ' WIB' : '-',
                    'edit_url'            => route('kardiologi.holter.edit', $item),
                    'cetak_url'           => route('kardiologi.holter.cetak', $item),
                ],
            ],
        ];
    });
@endphp

{{-- MODAL 1: Detail Full Data Pemeriksaan Holter --}}
<div id="detail-holter-modal"
     role="dialog"
     aria-modal="true"
     aria-hidden="true"
     onclick="if (event.target === this) tutupModalDetail()"
     class="holter-modal-backdrop fixed inset-0 z-[9990] bg-slate-900/45 flex items-center justify-center p-4 sm:p-6">

    <div class="holter-modal-panel w-full max-w-3xl max-h-[86vh] bg-white rounded-2xl border border-slate-200/90 shadow-2xl shadow-slate-950/20 flex flex-col overflow-hidden">
        {{-- Header Detail: Logo RSPAD | TNI di Kiri + Judul --}}
        <div class="px-6 py-3.5 bg-white border-b border-slate-100 flex items-center justify-between gap-4 shrink-0">
            <div class="flex items-center gap-3 min-w-0">
                <div class="flex items-center gap-2 pr-3 border-r border-slate-200 shrink-0 select-none">
                    <img src="{{ asset('images/logo.png') }}" alt="RSPAD Gatot Soebroto" class="h-6 w-auto object-contain">
                    <span class="h-4 w-px bg-slate-200" aria-hidden="true"></span>
                    <img src="{{ asset('images/logo-tni.png') }}" alt="TNI" class="h-6 w-auto object-contain" onerror="this.style.display='none'">
                </div>
                <h3 class="text-sm sm:text-base font-semibold text-slate-900 truncate">
                    Detail Pemeriksaan Holter
                </h3>
            </div>

            <button type="button"
                    onclick="tutupModalDetail()"
                    aria-label="Tutup Detail"
                    class="p-1.5 rounded-xl text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition shrink-0">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                </svg>
            </button>
        </div>

        {{-- Body Full Data --}}
        <div id="detail-modal-body" class="flex-1 min-h-0 overflow-y-auto p-6 space-y-4 bg-slate-50/50">
            {{-- Diisi via JS --}}
        </div>

        {{-- Footer --}}
        <div class="px-6 py-3.5 bg-white border-t border-slate-100 flex flex-wrap items-center justify-between gap-2.5 shrink-0">
            <div id="detail-timestamps" class="text-[11px] text-slate-400"></div>

            <div class="flex items-center gap-2 ml-auto">
                {{-- Tombol Preview Cetak: Gradasi Hijau Tua ke Forest Green --}}
                <button type="button"
                        id="detail-btn-cetak"
                        class="group inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-gradient-to-r from-[#0f2e22] via-[#14532d] to-[#1e5c40] hover:from-[#0b2319] hover:via-[#114224] hover:to-[#184c35] text-white text-xs font-semibold shadow-sm transition">
                    <svg class="w-3.5 h-3.5 text-emerald-300 group-hover:text-emerald-200 transition" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0110.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0l.229 2.523a1.125 1.125 0 01-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0021 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 00-1.913-.247M6.34 18H5.25A2.25 2.25 0 013 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 011.913-.247m10.5 0a48.536 48.536 0 00-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5z"/>
                    </svg>
                    <span>Preview Cetak</span>
                </button>

                <a id="detail-btn-edit"
                   href="#"
                   class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-white hover:bg-slate-100 border border-slate-200 text-slate-700 text-xs font-semibold transition">
                    <span>Edit</span>
                </a>

                <button type="button"
                        onclick="tutupModalDetail()"
                        class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold transition">
                    Tutup
                </button>
            </div>
        </div>
    </div>
</div>

{{-- MODAL 2: Preview Cetak Laporan A4 --}}
<div id="preview-cetak-modal"
     role="dialog"
     aria-modal="true"
     aria-hidden="true"
     onclick="if (event.target === this) tutupPreviewCetak()"
     class="holter-modal-backdrop fixed inset-0 z-[9995] bg-slate-900/55 flex items-center justify-center p-3 sm:p-5">

    <div class="holter-modal-panel w-full max-w-5xl h-[90vh] bg-white rounded-2xl border border-slate-200/90 shadow-2xl shadow-slate-950/25 flex flex-col overflow-hidden">
        {{-- Header Preview: Logo RSPAD | TNI di Kiri + Judul & Aksi --}}
        <div class="px-5 py-3.5 bg-white border-b border-slate-200/80 flex items-center justify-between gap-4 shrink-0">
            <div class="flex items-center gap-3 min-w-0">
                <div class="flex items-center gap-2 pr-3 border-r border-slate-200 shrink-0 select-none">
                    <img src="{{ asset('images/logo.png') }}" alt="RSPAD Gatot Soebroto" class="h-6 w-auto object-contain">
                    <span class="h-4 w-px bg-slate-200" aria-hidden="true"></span>
                    <img src="{{ asset('images/logo-tni.png') }}" alt="TNI" class="h-6 w-auto object-contain" onerror="this.style.display='none'">
                </div>
                <div class="min-w-0">
                    <h3 class="text-sm font-semibold text-slate-900 truncate">
                        Preview Laporan Holter ECG
                    </h3>
                    <p id="preview-cetak-subtitle" class="text-[11px] text-slate-500 truncate"></p>
                </div>
            </div>

            <div class="flex items-center gap-2 shrink-0">
                <a id="preview-cetak-newtab"
                   href="#"
                   target="_blank"
                   class="hidden sm:inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-white hover:bg-slate-100 border border-slate-200 text-slate-700 text-xs font-medium transition">
                    <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 6H5.25A2.25 2.25 0 003 8.25v10.5A2.25 2.25 0 005.25 21h10.5A2.25 2.25 0 0018 18.75V10.5m-10.5 6L21 3m0 0h-5.25M21 3v5.25"/>
                    </svg>
                    <span>Tab Baru</span>
                </a>

                <button type="button"
                        id="preview-cetak-print-btn"
                        onclick="cetakDariPreview()"
                        class="group inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-gradient-to-r from-[#0f2e22] via-[#14532d] to-[#1e5c40] hover:from-[#0b2319] hover:via-[#114224] hover:to-[#184c35] text-white text-xs font-semibold shadow-sm transition">
                    <svg class="w-3.5 h-3.5 text-emerald-300 group-hover:text-emerald-200 transition" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0110.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0l.229 2.523a1.125 1.125 0 01-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0021 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 00-1.913-.247M6.34 18H5.25A2.25 2.25 0 013 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 011.913-.247m10.5 0a48.536 48.536 0 00-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5z"/>
                    </svg>
                    <span>Cetak</span>
                </button>

                <button type="button"
                        onclick="tutupPreviewCetak()"
                        aria-label="Tutup Preview"
                        class="p-2 rounded-xl text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>
        </div>

        {{-- Area Canvas Iframe --}}
        <div class="relative flex-1 min-h-0 bg-slate-200/75 p-2 sm:p-4 overflow-hidden">
            <div id="preview-cetak-loader"
                 class="absolute inset-0 z-10 bg-slate-100/85 backdrop-blur-[1px] flex flex-col items-center justify-center gap-2.5">
                <span class="w-8 h-8 rounded-full border-[3px] border-slate-200 border-t-medblue animate-spin"></span>
                <span class="text-xs font-medium text-slate-500">Menyiapkan preview...</span>
            </div>

            <iframe id="preview-cetak-iframe"
                    title="Preview Laporan Holter ECG"
                    class="w-full h-full bg-white rounded-xl border border-slate-300/80 shadow-sm"></iframe>
        </div>
    </div>
</div>

<script>
    const holterRecords = @json($holterMap);

    /* --- Pemetaan Label Parameter JSON BTL Holter --- */
    const HOLTER_GROUP_ORDER = ['hr', 'bradycardia', 'pauses', 've', 'sve', 'af', 'st'];
    const HOLTER_GROUP_META = {
        hr: {
            title: 'Heart Rate (HR)',
            fields: {
                beats_total: 'Total Denyut',
                hr_avg: 'HR Rata-rata',
                hr_min: 'HR Minimum',
                hr_max: 'HR Maksimum',
                avg_awake: 'Rata-rata Terjaga',
                avg_sleep: 'Rata-rata Tidur',
                sinus_min: 'Sinus Minimum',
                sinus_max: 'Sinus Maksimum',
                brady_pct: 'Bradycardia (%)',
                tachy_pct: 'Tachycardia (%)',
                paced_pct: 'Paced (%)',
                circadian_index: 'Circadian Index',
            }
        },
        bradycardia: {
            title: 'Bradycardia',
            fields: {
                slowest_bpm: 'Terlambat (bpm)',
                slowest_time: 'Waktu Terlambat',
                longest_duration: 'Durasi Terlama',
                longest_bpm: 'HR Terlama (bpm)',
            }
        },
        pauses: {
            title: 'Pauses',
            fields: {
                pauses_gt_2000ms: 'Pause > 2000 ms',
                rr_max_ms: 'RR Maksimum (ms)',
            }
        },
        ve: {
            title: 'Ventricular Ectopics (VE)',
            fields: {
                v_total: 'Total VE',
                v_total_pct: 'Persentase VE (%)',
                v_hour_max: 'Maks VE / Jam',
                couplets: 'Couplets',
                triplets_runs: 'Triplets / Runs',
                v_seq_longest: 'Sekuens Terpanjang',
                bigeminy_ep: 'Episode Bigeminy',
                bigeminy_beats: 'Denyut Bigeminy',
                trigeminy_ep: 'Episode Trigeminy',
                trigeminy_beats: 'Denyut Trigeminy',
                vtach_episodes: 'Episode VTach',
                vtach_fastest: 'VTach Tercepat',
            }
        },
        sve: {
            title: 'Supraventricular Ectopics (SVE)',
            fields: {
                s_all: 'Total SVE',
                s_all_pct: 'Persentase SVE (%)',
                couplets: 'Couplets',
                triplets_runs: 'Triplets / Runs',
                s_seq_longest: 'Sekuens Terpanjang',
                svtach_episodes: 'Episode SVT',
                svtach_fastest: 'SVT Tercepat',
            }
        },
        af: {
            title: 'Atrial Fibrillation (AF)',
            fields: {
                af_total: 'Total AF',
                af_longest: 'AF Terlama',
                af_hr_max: 'HR Maks saat AF',
            }
        },
        st: {
            title: 'Segmen ST',
            fields: {
                elevation_max_mv: 'Elevasi Maks (mV)',
                elevation_lead: 'Lead Elevasi',
                depression_max_mv: 'Depresi Maks (mV)',
                depression_lead: 'Lead Depresi',
            }
        }
    };

    function escapeHtml(val) {
        if (val === null || val === undefined || val === '') return '-';
        return String(val)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function isPlainObject(val) {
        return val !== null && typeof val === 'object' && !Array.isArray(val);
    }

    function parsePossibleJson(val) {
        if (val && typeof val === 'object') return val;
        if (typeof val === 'string') {
            const trimmed = val.trim();
            if ((trimmed.startsWith('{') && trimmed.endsWith('}')) || (trimmed.startsWith('[') && trimmed.endsWith(']'))) {
                try {
                    return JSON.parse(trimmed);
                } catch (_) {
                    return val;
                }
            }
        }
        return val;
    }

    function formatFieldLabel(key) {
        const acronyms = {
            rm: 'RM', ecg: 'ECG', hr: 'HR', btl: 'BTL', qt: 'QT', qtc: 'QTc',
            st: 'ST', rr: 'RR', pr: 'PR', qrs: 'QRS', sdnn: 'SDNN', rmssd: 'RMSSD',
            bpm: 'BPM', af: 'AF', ve: 'VE', sve: 'SVE', pvc: 'PVC', pac: 'PAC',
            svt: 'SVT', vt: 'VT', mv: 'mV', ms: 'ms', pct: '(%)',
            min: 'Min', max: 'Maks', avg: 'Rata-rata', gt: '>'
        };
        return key
            .replace(/_/g, ' ')
            .split(' ')
            .filter(Boolean)
            .map((word) => {
                const lower = word.toLowerCase();
                if (acronyms[lower]) return acronyms[lower];
                return lower.charAt(0).toUpperCase() + lower.slice(1);
            })
            .join(' ');
    }

    function formatScalarValue(val) {
        if (val === null || val === undefined || val === '') return '-';
        if (typeof val === 'boolean') return val ? 'Ya' : 'Tidak';
        if (Array.isArray(val)) return val.length ? val.join(', ') : '-';
        return String(val);
    }

    function renderDetailItem(label, value, { full = false, mono = false } = {}) {
        return `
            <div class="${full ? 'sm:col-span-2' : ''}">
                <dt class="text-[11px] font-medium text-slate-400">${escapeHtml(label)}</dt>
                <dd class="text-xs sm:text-[13px] font-medium text-slate-800 mt-0.5 leading-relaxed break-words whitespace-pre-line ${mono ? 'font-mono' : ''}">
                    ${escapeHtml(value)}
                </dd>
            </div>
        `;
    }

    function renderParameterGroupCard(groupKey, groupData) {
        const meta = HOLTER_GROUP_META[groupKey] || null;
        const title = meta ? meta.title : formatFieldLabel(groupKey);
        const fieldMap = meta ? meta.fields : {};

        // Urutkan key sesuai definisi, lalu tambahkan key lain jika ada
        const preferredKeys = Object.keys(fieldMap).filter((k) => Object.prototype.hasOwnProperty.call(groupData, k));
        const otherKeys = Object.keys(groupData).filter((k) => !Object.prototype.hasOwnProperty.call(fieldMap, k));
        const orderedKeys = [...preferredKeys, ...otherKeys];

        if (orderedKeys.length === 0) return '';

        const itemsHtml = orderedKeys.map((fieldKey) => {
            const label = fieldMap[fieldKey] || formatFieldLabel(fieldKey);
            const rawVal = groupData[fieldKey];
            const displayVal = isPlainObject(rawVal)
                ? Object.entries(rawVal).map(([k, v]) => `${formatFieldLabel(k)}: ${formatScalarValue(v)}`).join(', ')
                : formatScalarValue(rawVal);

            return `
                <div class="px-3 py-2 rounded-lg bg-slate-50/80 border border-slate-100">
                    <dt class="text-[11px] text-slate-400 truncate" title="${escapeHtml(label)}">${escapeHtml(label)}</dt>
                    <dd class="text-xs font-semibold text-slate-800 mt-0.5 tabular-nums break-words">${escapeHtml(displayVal)}</dd>
                </div>
            `;
        }).join('');

        return `
            <section class="bg-white rounded-xl border border-slate-200/80 overflow-hidden">
                <div class="px-4 py-2.5 bg-slate-50/70 border-b border-slate-100">
                    <h4 class="text-[11px] font-semibold uppercase tracking-wider text-medblue">
                        ${escapeHtml(title)}
                    </h4>
                </div>
                <dl class="p-4 grid grid-cols-2 sm:grid-cols-3 gap-2.5">
                    ${itemsHtml}
                </dl>
            </section>
        `;
    }

    function renderStructuredJsonSections(columnKey, obj) {
        const entries = Object.entries(obj);
        if (entries.length === 0) return '';

        // Jika isinya objek bersarang per kategori (seperti hr, af, ve, sve, st, pauses, bradycardia)
        const hasNestedGroups = entries.some(([, v]) => isPlainObject(v));
        if (hasNestedGroups) {
            const orderedGroupKeys = [
                ...HOLTER_GROUP_ORDER.filter((k) => Object.prototype.hasOwnProperty.call(obj, k)),
                ...Object.keys(obj).filter((k) => !HOLTER_GROUP_ORDER.includes(k)),
            ];

            return orderedGroupKeys.map((groupKey) => {
                const groupVal = obj[groupKey];
                if (isPlainObject(groupVal)) {
                    return renderParameterGroupCard(groupKey, groupVal);
                }
                return renderParameterGroupCard(groupKey, { [groupKey]: groupVal });
            }).join('');
        }

        // Jika JSON 1 tingkat (flat object)
        return renderParameterGroupCard(columnKey, obj);
    }

    /* --- Modal Detail Full Data --- */
    function bukaModalDetail(id) {
        const record = holterRecords[id];
        if (!record) return;

        const attr = record.attributes || {};
        const meta = record.meta || {};

        document.getElementById('detail-timestamps').textContent = `Diperbarui: ${meta.updated_at_label}`;
        document.getElementById('detail-btn-edit').href = meta.edit_url;
        document.getElementById('detail-btn-cetak').onclick = () => {
            tutupModalDetail();
            bukaPreviewCetak(id);
        };

        const sinyal = Number(attr.kualitas_sinyal);
        const statusSinyal = Number.isFinite(sinyal)
            ? (sinyal >= 90 ? `${sinyal}% (Baik)` : sinyal >= 70 ? `${sinyal}% (Cukup)` : `${sinyal}% (Kurang)`)
            : '-';

        const handledKeys = new Set([
            'id', 'dokter_id', 'nama_pasien', 'no_rm', 'jenis_kelamin', 'umur', 'alasan_pemeriksaan',
            'tanggal_tes', 'durasi_rekam', 'kualitas_sinyal', 'jumlah_lead',
            'nama_dokter', 'jabatan_dokter', 'created_at', 'updated_at', 'deleted_at'
        ]);

        const scalarExtras = [];
        const structuredSections = [];

        Object.entries(attr)
            .filter(([key]) => !handledKeys.has(key))
            .forEach(([key, rawVal]) => {
                const parsed = parsePossibleJson(rawVal);
                if (isPlainObject(parsed)) {
                    structuredSections.push(renderStructuredJsonSections(key, parsed));
                } else {
                    scalarExtras.push([key, formatScalarValue(parsed)]);
                }
            });

        let scalarExtraHtml = '';
        if (scalarExtras.length > 0) {
            const items = scalarExtras.map(([key, val]) => {
                const isLong = val.length > 55 || val.includes('\n');
                return renderDetailItem(formatFieldLabel(key), val, { full: isLong });
            }).join('');

            scalarExtraHtml = `
                <section class="bg-white rounded-xl border border-slate-200/80 p-4">
                    <h4 class="text-[11px] font-semibold uppercase tracking-wider text-medblue mb-3">
                        Catatan &amp; Informasi Tambahan
                    </h4>
                    <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3.5">
                        ${items}
                    </dl>
                </section>
            `;
        }

        document.getElementById('detail-modal-body').innerHTML = `
            <section class="bg-white rounded-xl border border-slate-200/80 p-4">
                <h4 class="text-[11px] font-semibold uppercase tracking-wider text-medblue mb-3">
                    Identitas Pasien
                </h4>
                <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3.5">
                    ${renderDetailItem('Nama Lengkap', attr.nama_pasien)}
                    ${renderDetailItem('Nomor Rekam Medis', attr.no_rm, { mono: true })}
                    ${renderDetailItem('Jenis Kelamin', meta.jenis_kelamin_label)}
                    ${renderDetailItem('Umur', attr.umur !== null && attr.umur !== undefined ? `${attr.umur} tahun` : '-')}
                    ${renderDetailItem('Alasan Pemeriksaan', attr.alasan_pemeriksaan || '-', { full: true })}
                </dl>
            </section>

            <section class="bg-white rounded-xl border border-slate-200/80 p-4">
                <h4 class="text-[11px] font-semibold uppercase tracking-wider text-medblue mb-3">
                    Informasi Perekaman Holter
                </h4>
                <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3.5">
                    ${renderDetailItem('Tanggal Tes', meta.tanggal_tes_label)}
                    ${renderDetailItem('Waktu Tes', meta.waktu_tes_label)}
                    ${renderDetailItem('Durasi Rekam', attr.durasi_rekam || '-', { mono: true })}
                    ${renderDetailItem('Kualitas Sinyal', statusSinyal)}
                    ${renderDetailItem('Jumlah Lead', attr.jumlah_lead ? `${attr.jumlah_lead} Leads` : '-')}
                    ${renderDetailItem('Dicatat Pada', meta.created_at_label)}
                </dl>
            </section>

            <section class="bg-white rounded-xl border border-slate-200/80 p-4">
                <h4 class="text-[11px] font-semibold uppercase tracking-wider text-medblue mb-3">
                    Dokter Pemeriksa
                </h4>
                <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3.5">
                    ${renderDetailItem('Nama Dokter', attr.nama_dokter || '-')}
                    ${renderDetailItem('Jabatan Dokter', attr.jabatan_dokter || '-')}
                </dl>
            </section>

            ${scalarExtraHtml}
            ${structuredSections.join('')}
        `;

        const modal = document.getElementById('detail-holter-modal');
        modal.setAttribute('aria-hidden', 'false');
        requestAnimationFrame(() => modal.classList.add('open'));
    }

    function tutupModalDetail() {
        const modal = document.getElementById('detail-holter-modal');
        if (!modal) return;
        modal.classList.remove('open');
        modal.setAttribute('aria-hidden', 'true');
    }

    /* --- Modal Preview Cetak --- */
    function bukaPreviewCetak(id) {
        const record = holterRecords[id];
        if (!record) return;

        const attr = record.attributes || {};
        const meta = record.meta || {};
        const modal = document.getElementById('preview-cetak-modal');
        const iframe = document.getElementById('preview-cetak-iframe');
        const loader = document.getElementById('preview-cetak-loader');
        const subtitle = document.getElementById('preview-cetak-subtitle');
        const newTabLink = document.getElementById('preview-cetak-newtab');

        subtitle.textContent = attr.nama_pasien || '-';
        newTabLink.href = meta.cetak_url;

        const separator = meta.cetak_url.includes('?') ? '&' : '?';
        const previewUrl = `${meta.cetak_url}${separator}preview=1`;

        loader.classList.remove('hidden');
        iframe.onload = () => {
            loader.classList.add('hidden');
        };
        iframe.src = previewUrl;

        modal.setAttribute('aria-hidden', 'false');
        requestAnimationFrame(() => modal.classList.add('open'));
    }

    function tutupPreviewCetak() {
        const modal = document.getElementById('preview-cetak-modal');
        const iframe = document.getElementById('preview-cetak-iframe');
        if (!modal) return;

        modal.classList.remove('open');
        modal.setAttribute('aria-hidden', 'true');

        setTimeout(() => {
            if (!modal.classList.contains('open') && iframe) {
                iframe.onload = null;
                iframe.src = 'about:blank';
            }
        }, 220);
    }

    function cetakDariPreview() {
        const iframe = document.getElementById('preview-cetak-iframe');
        if (!iframe || !iframe.contentWindow) return;
        iframe.contentWindow.focus();
        iframe.contentWindow.print();
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            tutupPreviewCetak();
            tutupModalDetail();
        }
    });

    /* --- Konfirmasi Hapus --- */
    document.querySelectorAll('.form-hapus').forEach(form => {
        form.addEventListener('submit', function(e) {
            e.preventDefault();
            rspadAlert({
                illustration: 'action',
                tag: 'Konfirmasi Hapus',
                title: 'Hapus Data Pemeriksaan?',
                text: 'Data pemeriksaan BTL Holter ECG yang dihapus tidak dapat dikembalikan.',
                tone: 'danger',
                showCancelButton: true,
                confirmText: 'Ya, Hapus',
                cancelText: 'Batal',
            }).then((result) => {
                if (result.isConfirmed) {
                    if (typeof showPageLoader === 'function') showPageLoader();
                    form.submit();
                }
            });
        });
    });
</script>
@endpush