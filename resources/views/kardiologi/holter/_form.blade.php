@php
    $h = $holter ?? null;
    $val = fn($key, $default = '') => old($key, $h?->{$key} ?? $default);
    $m = fn($group, $field, $default = '') => old("ringkasan_mesin.{$group}.{$field}", $metrik[$group][$field] ?? $default);

    $tglLahirVal = old('tanggal_lahir', $h?->tanggal_lahir?->format('Y-m-d') ?? '');
    $tglTesVal = old('tanggal_tes', $h?->tanggal_tes?->format('Y-m-d H:i') ?? now('Asia/Jakarta')->format('Y-m-d H:i'));
    $waktuMulaiVal = old('waktu_mulai', $h?->waktu_mulai?->format('Y-m-d H:i') ?? now('Asia/Jakarta')->subDay()->format('Y-m-d H:i'));
    $waktuSelesaiVal = old('waktu_selesai', $h?->waktu_selesai?->format('Y-m-d H:i') ?? now('Asia/Jakarta')->format('Y-m-d H:i'));

    $jkVal = $val('jenis_kelamin');
    $jkLabels = ['L' => 'Laki-laki (Male)', 'P' => 'Perempuan (Female)'];
    $perokokVal = $val('perokok', 'Tidak Diketahui');

    $daftarDokter = $daftarDokter ?? collect();
    $dokterIdVal = (string) old('dokter_id', $h?->dokter_id ?? '');
    $namaDokterVal = $val('nama_dokter');
    if ($dokterIdVal === '' && $namaDokterVal !== '') {
        $matchedDokter = $daftarDokter->firstWhere('nama', $namaDokterVal);
        if ($matchedDokter) {
            $dokterIdVal = (string) $matchedDokter->id;
        }
    }
    $geminiKeys = array_filter(array_merge(
        (array) config('services.gemini.api_keys', []),
        [(string) config('services.gemini.api_key', '')]
    ));
    $geminiReady = (bool) config('services.gemini.enabled', true) && !empty($geminiKeys);
    $groqReady = (bool) config('services.groq.enabled', true)
        && filled(config('services.groq.api_key'))
        && !empty((array) config('services.groq.models', []));
    $openRouterReady = (bool) config('services.openrouter.enabled', true)
        && filled(config('services.openrouter.api_key'))
        && !empty((array) config('services.openrouter.models', []));
    $fallbackAiReady = filled(config('services.ai_fallback.base_url'))
        && filled(config('services.ai_fallback.api_key'))
        && filled(config('services.ai_fallback.model'));
    $cloudAiReady = $geminiReady || $groqReady || $openRouterReady || $fallbackAiReady;
    $localPythonOcrReady = (bool) config('services.local_ocr.enabled', true)
        && (filled(config('services.local_ocr.http_url')) || is_file((string) config('services.local_ocr.script', '')));
    $aiScanEnabled = $cloudAiReady || $localPythonOcrReady;
@endphp

@push('styles')
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<style>
    /* Google Material Outlined Floating Label */
    .g-field {
        position: relative;
    }
    .g-input {
        width: 100%;
        padding: 0.72rem 0.9rem;
        font-size: 0.85rem;
        line-height: 1.35;
        color: #0f172a;
        background-color: #ffffff;
        border: 1.5px solid #cbd5e1;
        border-radius: 0.65rem;
        outline: none;
        transition: border-color 160ms ease, box-shadow 160ms ease, background-color 160ms ease;
    }
    .g-input-sm {
        padding: 0.58rem 0.78rem;
        font-size: 0.8rem;
        border-radius: 0.55rem;
    }
    .g-input:hover:not(:disabled):not([readonly]) {
        border-color: #94a3b8;
    }
    .g-input:focus,
    .g-field.is-open .g-input {
        border-color: #1769aa;
        box-shadow: 0 0 0 3px rgba(23, 105, 170, 0.12);
    }
    .g-input::placeholder {
        color: #94a3b8;
        transition: opacity 140ms ease;
    }
    .g-input:not(:focus)::placeholder {
        opacity: 0;
    }
    .g-input-readonly {
        background-color: #f8fafc;
        border-color: #e2e8f0;
        color: #334155;
        cursor: default;
    }

    .g-label {
        position: absolute;
        left: 0.75rem;
        top: 50%;
        transform: translateY(-50%);
        padding: 0 0.32rem;
        font-size: 0.8rem;
        color: #64748b;
        background-color: #ffffff;
        pointer-events: none;
        transition: top 150ms ease, transform 150ms ease, font-size 150ms ease, color 150ms ease;
        line-height: 1.15;
        max-width: calc(100% - 2.2rem);
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        z-index: 5;
    }
    .g-label-sm {
        left: 0.65rem;
        font-size: 0.74rem;
    }
    .g-textarea + .g-label {
        top: 1.18rem;
    }

    /* Kondisi Label Naik ke Garis Border */
    .g-input:focus + .g-label,
    .g-input:not(:placeholder-shown) + .g-label,
    .g-field.has-value .g-label,
    .g-field.is-open .g-label {
        top: 0;
        transform: translateY(-50%);
        font-size: 0.69rem;
        font-weight: 500;
        color: #475569;
    }
    .g-input-sm:focus + .g-label-sm,
    .g-input-sm:not(:placeholder-shown) + .g-label-sm,
    .g-field.has-value .g-label-sm {
        font-size: 0.66rem;
    }
    .g-input:focus + .g-label,
    .g-field.is-open .g-label {
        color: #1769aa;
    }
    .g-field.is-readonly .g-label {
        background: linear-gradient(to bottom, #ffffff 50%, #f8fafc 50%);
    }
    .g-field.is-invalid .g-input {
        border-color: #dc2626;
        box-shadow: 0 0 0 3px rgba(220, 38, 38, 0.12);
    }
    .g-field.is-invalid .g-label {
        color: #dc2626;
    }

    /* Custom Select Dropdown */
    .cselect-menu {
        opacity: 0;
        transform: translateY(-4px) scale(0.99);
        pointer-events: none;
        transition: opacity 150ms ease, transform 150ms ease;
    }
    .g-field.is-open .cselect-menu {
        opacity: 1;
        transform: translateY(0) scale(1);
        pointer-events: auto;
    }
    .g-field.is-open .cselect-chevron {
        transform: rotate(180deg);
        color: #1769aa;
    }

    /* Flatpickr Tema Biru Medis RSPAD */
    .flatpickr-calendar {
        font-family: 'Poppins', sans-serif !important;
        border: 1px solid #e2e8f0 !important;
        border-radius: 14px !important;
        box-shadow: 0 14px 32px rgba(15, 23, 42, 0.12) !important;
        padding: 6px !important;
    }
    .flatpickr-months {
        padding: 4px 0 8px 0;
    }
    .flatpickr-current-month {
        font-size: 0.9rem !important;
        font-weight: 600 !important;
        color: #0f172a !important;
    }
    .flatpickr-months .flatpickr-prev-month:hover svg,
    .flatpickr-months .flatpickr-next-month:hover svg {
        fill: #1769aa !important;
    }
    span.flatpickr-weekday {
        font-size: 0.72rem !important;
        font-weight: 600 !important;
        color: #64748b !important;
    }
    .flatpickr-day {
        border-radius: 9px !important;
        font-size: 0.8rem !important;
        color: #1e293b !important;
    }
    .flatpickr-day:hover {
        background: #e8f2fa !important;
        border-color: #e8f2fa !important;
        color: #1769aa !important;
    }
    .flatpickr-day.today {
        border-color: #1769aa !important;
        color: #1769aa !important;
        font-weight: 600;
    }
    .flatpickr-day.selected,
    .flatpickr-day.selected:hover {
        background: #1769aa !important;
        border-color: #1769aa !important;
        color: #ffffff !important;
        font-weight: 600;
    }
    .flatpickr-time {
        border-top: 1px solid #e2e8f0 !important;
        margin-top: 4px;
        padding-top: 4px;
    }
    .flatpickr-time input {
        font-weight: 600 !important;
        color: #0f172a !important;
    }
    .flatpickr-time input:hover,
    .flatpickr-time input:focus {
        background: #f1f5f9 !important;
    }

    /* Animasi Loading Realtime & Lightbox Pratinjau Scan */
    @keyframes scanShimmer {
        0% { transform: translateX(-100%); }
        100% { transform: translateX(220%); }
    }
    .scan-progress-shimmer::after {
        content: '';
        position: absolute;
        inset: 0;
        width: 45%;
        background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.55), transparent);
        animation: scanShimmer 1.35s ease-in-out infinite;
    }
    @keyframes geminiSparklePulse {
        0%, 100% { transform: scale(1) rotate(0deg); opacity: 1; }
        50% { transform: scale(1.16) rotate(12deg); opacity: 0.78; }
    }
    .gemini-sparkle-anim {
        animation: geminiSparklePulse 1.6s ease-in-out infinite;
    }
    #holter-preview-modal,
    #holter-camera-modal {
        opacity: 0;
        visibility: hidden;
        pointer-events: none;
        transition: opacity 180ms ease, visibility 180ms ease;
    }
    #holter-preview-modal.open,
    #holter-camera-modal.open {
        opacity: 1;
        visibility: visible;
        pointer-events: auto;
    }
    @keyframes cameraFlash {
        0% { opacity: 0.85; }
        100% { opacity: 0; }
    }
    .camera-shutter-flash {
        animation: cameraFlash 260ms ease-out forwards;
    }
    @keyframes cameraScanline {
        0% { top: 4%; opacity: 0; }
        12% { opacity: 0.9; }
        88% { opacity: 0.9; }
        100% { top: 94%; opacity: 0; }
    }
    .camera-scanline-anim {
        animation: cameraScanline 2.2s ease-in-out infinite;
    }
    #holter-camera-guide[data-state="idle"] .cam-corner { border-color: rgba(255, 255, 255, 0.78); }
    #holter-camera-guide[data-state="adjust"] .cam-corner { border-color: #fbbf24; }
    #holter-camera-guide[data-state="ready"] .cam-corner { border-color: #34d399; }
    #holter-camera-guide[data-state="ready"] {
        box-shadow: 0 0 0 1px rgba(52, 211, 153, 0.45), inset 0 0 28px rgba(52, 211, 153, 0.14);
    }
    #holter-camera-guide[data-state="adjust"] {
        box-shadow: 0 0 0 1px rgba(251, 191, 36, 0.35);
    }
    #holter-camera-guide[data-state="idle"] {
        box-shadow: 0 0 0 1px rgba(255, 255, 255, 0.18);
    }
</style>
@endpush

@if ($errors->any())
    <div class="mb-5 p-4 rounded-2xl bg-red-50 border border-red-200 text-sm text-red-700">
        <div class="font-semibold mb-1">Periksa kembali input berikut:</div>
        <ul class="list-disc list-inside space-y-0.5 text-xs">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

<div class="max-w-7xl mx-auto space-y-6 pb-4">
    {{-- SCAN / UPLOAD PDF & FOTO HASIL HOLTER (SIMPEL & MODERN) --}}
    <div id="holter-scan-box"
         data-scan-url="{{ route('kardiologi.holter.scan', [], false) }}"
         data-csrf="{{ csrf_token() }}"
         data-ai-enabled="{{ $aiScanEnabled ? '1' : '0' }}"
         data-cloud-ai-ready="{{ $cloudAiReady ? '1' : '0' }}"
         data-local-python-ready="{{ $localPythonOcrReady ? '1' : '0' }}"
         class="bg-white rounded-2xl border border-slate-200/90 shadow-sm overflow-hidden transition-all">

        <div id="holter-scan-dropzone"
             class="px-5 py-4 sm:px-6 flex flex-col md:flex-row md:items-center justify-between gap-4 transition-colors">
            <div class="flex items-center gap-4 min-w-0">
                <img src="{{ asset('images/undraw_upload_cucu.png') }}"
                     alt="Ilustrasi Upload Hasil Holter"
                     class="w-20 sm:w-24 h-auto object-contain shrink-0 select-none pointer-events-none">

                <div class="min-w-0">
                    <h2 class="text-sm font-semibold text-slate-900">
                        Scan / Upload Hasil Holter
                    </h2>
                    <p class="text-xs text-slate-500 mt-0.5 leading-relaxed">
                        Tarik file ke area ini atau pilih <span class="font-medium text-slate-700">PDF / Foto</span> kertas BTL Holter untuk mengisi formulir otomatis.
                    </p>
                </div>
            </div>

            <div class="flex items-center gap-2 shrink-0">
                <input type="file" id="holter-scan-file" accept=".pdf,image/jpeg,image/png,image/webp" class="hidden">
                <input type="file" id="holter-scan-camera" accept="image/*" capture="environment" class="hidden">

                <label for="holter-scan-file"
                       class="cursor-pointer inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-medblue hover:bg-mednavy text-white text-xs font-semibold shadow-sm transition">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5m-13.5-9L12 3m0 0l4.5 4.5M12 3v13.5"/>
                    </svg>
                    <span>Upload PDF / Foto</span>
                </label>

                <button type="button"
                        id="holter-open-camera-btn"
                        title="Ambil Foto dengan Kamera HP / Laptop"
                        class="cursor-pointer inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 text-xs font-medium transition">
                    <svg class="w-3.5 h-3.5 text-slate-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.827 6.175A2.31 2.31 0 015.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 002.25 2.25h15A2.25 2.25 0 0021.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 00-1.134-.175 2.31 2.31 0 01-1.64-1.055l-.822-1.316a2.192 2.192 0 00-1.736-1.039 48.774 48.774 0 00-5.232 0 2.192 2.192 0 00-1.736 1.039l-.821 1.316z"/>
                        <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 12.75a4.5 4.5 0 11-9 0 4.5 4.5 0 019 0z"/>
                    </svg>
                    <span>Kamera</span>
                </button>
            </div>
        </div>

        {{-- Bar Info Tipis & Toggle Mode Minimalis (Vision AI Utama vs Lokal) --}}
        <div class="px-5 sm:px-6 py-2 bg-slate-50/70 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-400">
            <span id="holter-scan-mode-hint">
                PDF, JPG, PNG, WEBP &bull; Maks. 15 MB
            </span>

            <div class="inline-flex items-center p-0.5 rounded-lg bg-slate-200/60 shrink-0"
                 role="radiogroup"
                 aria-label="Pilih metode pembacaan dokumen">
                <button type="button"
                        data-scan-mode-btn="vision"
                        role="radio"
                        aria-checked="{{ $cloudAiReady ? 'true' : 'false' }}"
                        @disabled(!$cloudAiReady)
                        title="{{ $cloudAiReady ? 'Utama: Vision AI — paling akurat untuk tabel, stempel & tulisan tangan dokter' : 'API Key Vision AI belum dikonfigurasi' }}"
                        class="inline-flex items-center gap-1 px-2.5 py-1 rounded-md text-[11px] font-medium transition-all cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed {{ $cloudAiReady ? 'bg-white text-slate-800 shadow-xs' : 'text-slate-500 hover:text-slate-700' }}">
                    <svg class="w-3 h-3 shrink-0 text-medblue" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                        <path d="M12 2C12 7.523 7.523 12 2 12C7.523 12 12 16.477 12 22C12 16.477 16.477 12 22 12C16.477 12 12 7.523 12 2Z"/>
                    </svg>
                    <span>Vision AI</span>
                </button>

                <button type="button"
                        data-scan-mode-btn="local"
                        role="radio"
                        aria-checked="{{ $cloudAiReady ? 'false' : 'true' }}"
                        title="Sistem Lokal — 100% offline (Python RapidOCR + OpenCV / OCR Browser) tanpa kuota AI"
                        class="inline-flex items-center gap-1 px-2.5 py-1 rounded-md text-[11px] font-medium transition-all cursor-pointer {{ !$cloudAiReady ? 'bg-white text-slate-800 shadow-xs' : 'text-slate-500 hover:text-slate-700' }}">
                    <svg class="w-3 h-3 shrink-0 text-slate-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 3v1.5M4.5 8.25H3m18 0h-1.5M4.5 12H3m18 0h-1.5m-15 3.75H3m18 0h-1.5M8.25 19.5V21M12 3v1.5m0 15V21m3.75-18v1.5m0 15V21m-9-1.5h10.5a2.25 2.25 0 002.25-2.25V6.75a2.25 2.25 0 00-2.25-2.25H6.75A2.25 2.25 0 004.5 6.75v10.5a2.25 2.25 0 002.25 2.25zm.75-12h9v9h-9v-9z"/>
                    </svg>
                    <span>Lokal</span>
                </button>
            </div>
        </div>
        <script>
            (function () {
                try {
                    var box = document.getElementById('holter-scan-box');
                    var saved = localStorage.getItem('rspad_holter_scan_mode');
                    if (!box || (saved !== 'vision' && saved !== 'local')) return;
                    var mode = (saved === 'vision' && box.dataset.cloudAiReady !== '1') ? 'local' : saved;
                    box.querySelectorAll('[data-scan-mode-btn]').forEach(function (btn) {
                        var active = btn.dataset.scanModeBtn === mode;
                        btn.setAttribute('aria-checked', active ? 'true' : 'false');
                        btn.classList.toggle('bg-white', active);
                        btn.classList.toggle('text-slate-800', active);
                        btn.classList.toggle('shadow-xs', active);
                        btn.classList.toggle('text-slate-500', !active);
                        btn.classList.toggle('hover:text-slate-700', !active);
                    });
                    var hint = document.getElementById('holter-scan-mode-hint');
                    if (hint) {
                        hint.textContent = mode === 'vision'
                            ? 'PDF, JPG, PNG, WEBP • Maks. 15 MB • Vision AI (Utama)'
                            : 'PDF, JPG, PNG, WEBP • Maks. 15 MB • Sistem Lokal (Offline)';
                    }
                } catch (_) {}
            })();
        </script>

        {{-- Progress Scan Realtime Modern --}}
        <div id="holter-scan-status" class="hidden border-t border-slate-100 bg-white px-5 sm:px-6 py-3">
            <div class="flex items-center justify-between gap-3 mb-2">
                <div class="flex items-center gap-2 text-xs font-medium text-slate-700 min-w-0">
                    <svg class="w-4 h-4 shrink-0 gemini-sparkle-anim" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <defs>
                            <linearGradient id="gemini-load-grad" x1="0%" y1="0%" x2="100%" y2="100%">
                                <stop offset="0%" stop-color="#1769aa"/>
                                <stop offset="55%" stop-color="#3b82f6"/>
                                <stop offset="100%" stop-color="#8b5cf6"/>
                            </linearGradient>
                        </defs>
                        <path d="M12 2C12 7.523 7.523 12 2 12C7.523 12 12 16.477 12 22C12 16.477 16.477 12 22 12C16.477 12 12 7.523 12 2Z" fill="url(#gemini-load-grad)"/>
                    </svg>
                    <span id="holter-scan-status-text" class="truncate">Menyiapkan dokumen...</span>
                </div>
                <div class="flex items-center gap-2 text-[11px] tabular-nums shrink-0">
                    <span id="holter-scan-timer" class="text-slate-400">0.0 dtk</span>
                    <span class="text-slate-300">&bull;</span>
                    <span id="holter-scan-percent" class="font-semibold text-medblue">10%</span>
                </div>
            </div>
            <div class="w-full h-1.5 rounded-full bg-slate-100 overflow-hidden">
                <div id="holter-scan-progress"
                     class="relative h-full bg-gradient-to-r from-medblue via-sky-500 to-indigo-500 rounded-full transition-all duration-200 ease-out overflow-hidden scan-progress-shimmer"
                     style="width: 10%"></div>
            </div>
        </div>

        {{-- Ringkasan Hasil Scan + Pratinjau Zoom --}}
        <div id="holter-scan-result" class="hidden border-t border-slate-100 bg-white px-5 sm:px-6 py-3 space-y-2.5">
            <div class="flex flex-wrap sm:flex-nowrap items-center justify-between gap-3">
                <div class="flex items-center gap-3 min-w-0">
                    <button type="button"
                            id="holter-scan-preview-btn"
                            title="Klik untuk memperbesar pratinjau"
                            class="hidden group relative w-10 h-12 rounded-lg border border-slate-200 bg-slate-50 overflow-hidden shrink-0 focus:outline-none focus:ring-2 focus:ring-medblue/30">
                        <img id="holter-scan-preview"
                             src=""
                             alt="Preview hasil scan"
                             class="w-full h-full object-cover transition-transform duration-200 group-hover:scale-105">
                        <span class="absolute inset-0 bg-slate-900/35 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center">
                            <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607zM10.5 7.5v6m3-3h-6"/>
                            </svg>
                        </span>
                    </button>
                    <p id="holter-scan-summary" class="text-xs text-slate-600 leading-relaxed min-w-0"></p>
                </div>

                <div class="flex items-center gap-1 shrink-0">
                    <button type="button"
                            id="holter-scan-open-preview"
                            class="hidden inline-flex items-center gap-1 px-2.5 py-1 rounded-lg hover:bg-slate-100 text-[11px] font-medium text-medblue transition">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607zM10.5 7.5v6m3-3h-6"/>
                        </svg>
                        <span>Pratinjau</span>
                    </button>

                    <button type="button"
                            id="holter-scan-raw-toggle"
                            class="px-2.5 py-1 rounded-lg hover:bg-slate-100 text-[11px] font-medium text-slate-500 hover:text-slate-700 transition">
                        Detail
                    </button>
                </div>
            </div>
            <div id="holter-scan-raw-wrap" class="hidden">
                <pre id="holter-scan-raw" class="max-h-44 overflow-auto p-3 rounded-xl bg-slate-50 border border-slate-200 text-[11px] font-mono text-slate-700 whitespace-pre-wrap"></pre>
            </div>
        </div>
    </div>

    {{-- 1. IDENTITAS & INFO PASIEN --}}
    <section class="bg-white rounded-2xl border border-slate-200/90 shadow-sm">
        <div class="px-5 py-3.5 bg-slate-50/90 border-b border-slate-200/80 rounded-t-2xl flex items-center justify-between gap-2">
            <div class="flex items-center gap-2.5">
                <span class="w-6 h-6 rounded-lg bg-slate-200/80 text-medblue text-xs font-bold flex items-center justify-center">1</span>
                <h2 class="text-sm font-semibold text-slate-900">Identitas &amp; Informasi Pasien</h2>
            </div>
            <span class="text-[11px] font-medium text-slate-500">Wajib isi bertanda <span class="text-red-500">*</span></span>
        </div>

        <div class="p-5 sm:p-6 grid grid-cols-1 md:grid-cols-3 gap-5">
            {{-- No. RM --}}
            <div class="g-field">
                <input type="text" id="no_rm" name="no_rm" value="{{ $val('no_rm') }}" required placeholder="Contoh: 01253352" class="g-input">
                <label for="no_rm" class="g-label">No. RM <span class="text-red-500">*</span></label>
            </div>

            {{-- Nama Pasien --}}
            <div class="g-field md:col-span-2">
                <input type="text" id="nama_pasien" name="nama_pasien" value="{{ $val('nama_pasien') }}" required placeholder="Contoh: NY. NENIH" class="g-input">
                <label for="nama_pasien" class="g-label">Nama Pasien <span class="text-red-500">*</span></label>
            </div>

            {{-- Tanggal Lahir (Flatpickr Date) --}}
            <div class="g-field {{ $tglLahirVal ? 'has-value' : '' }}" data-date-field>
                <input type="text" id="tanggal_lahir" name="tanggal_lahir" value="{{ $tglLahirVal }}" required
                       placeholder="Pilih tanggal lahir" class="g-input pr-10 js-datepicker" autocomplete="off">
                <label for="tanggal_lahir" class="g-label">Tanggal Lahir <span class="text-red-500">*</span></label>
                <span class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-slate-400">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5"/>
                    </svg>
                </span>
            </div>

            {{-- Jenis Kelamin (Custom Dropdown UI) --}}
            <div class="g-field {{ $jkVal ? 'has-value' : '' }}" data-custom-select data-required="true" data-field-label="Jenis Kelamin">
                <input type="hidden" name="jenis_kelamin" value="{{ $jkVal }}" data-select-value>
                <button type="button" data-select-trigger
                        class="g-input text-left flex items-center justify-between gap-2 pr-3 min-h-[45px]">
                    <span data-select-label class="truncate {{ $jkVal ? 'text-slate-900' : 'text-transparent' }}">
                        {{ $jkLabels[$jkVal] ?? 'Pilih jenis kelamin' }}
                    </span>
                    <svg class="cselect-chevron w-4 h-4 text-slate-400 shrink-0 transition-transform duration-200" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5"/>
                    </svg>
                </button>
                <label class="g-label">Jenis Kelamin <span class="text-red-500">*</span></label>

                <div class="cselect-menu absolute left-0 right-0 mt-1.5 bg-white rounded-xl border border-slate-200 shadow-lg shadow-slate-900/10 p-1.5 z-30">
                    @foreach($jkLabels as $code => $text)
                        <button type="button"
                                data-select-option
                                data-value="{{ $code }}"
                                data-label="{{ $text }}"
                                class="w-full px-3 py-2 rounded-lg text-left text-xs sm:text-sm flex items-center justify-between transition
                                       {{ $jkVal === $code ? 'bg-medblue/10 text-medblue font-semibold' : 'text-slate-700 hover:bg-slate-100' }}">
                            <span>{{ $text }}</span>
                            <svg data-check class="w-4 h-4 text-medblue {{ $jkVal === $code ? '' : 'hidden' }}" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/>
                            </svg>
                        </button>
                    @endforeach
                </div>
            </div>

            {{-- No. Registrasi --}}
            <div class="g-field">
                <input type="text" id="reg_id" name="reg_id" value="{{ $val('reg_id') }}" placeholder="Contoh: REG-2026-001" class="g-input">
                <label for="reg_id" class="g-label">No. Registrasi (Opsional)</label>
            </div>

            {{-- Berat Badan --}}
            <div class="g-field">
                <input type="number" step="0.1" id="berat_badan" name="berat_badan" value="{{ $val('berat_badan') }}" placeholder="Contoh: 62.5" class="g-input">
                <label for="berat_badan" class="g-label">Berat Badan (kg)</label>
            </div>

            {{-- Tinggi Badan --}}
            <div class="g-field">
                <input type="number" step="0.1" id="tinggi_badan" name="tinggi_badan" value="{{ $val('tinggi_badan') }}" placeholder="Contoh: 165" class="g-input">
                <label for="tinggi_badan" class="g-label">Tinggi Badan (cm)</label>
            </div>

            {{-- Status Perokok (Custom Dropdown UI) --}}
            <div class="g-field {{ $perokokVal ? 'has-value' : '' }}" data-custom-select>
                <input type="hidden" name="perokok" value="{{ $perokokVal }}" data-select-value>
                <button type="button" data-select-trigger
                        class="g-input text-left flex items-center justify-between gap-2 pr-3 min-h-[45px]">
                    <span data-select-label class="truncate text-slate-900">{{ $perokokVal }}</span>
                    <svg class="cselect-chevron w-4 h-4 text-slate-400 shrink-0 transition-transform duration-200" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5"/>
                    </svg>
                </button>
                <label class="g-label">Status Perokok</label>

                <div class="cselect-menu absolute left-0 right-0 mt-1.5 bg-white rounded-xl border border-slate-200 shadow-lg shadow-slate-900/10 p-1.5 z-30">
                    @foreach(['Tidak Diketahui', 'Tidak', 'Ya'] as $opt)
                        <button type="button"
                                data-select-option
                                data-value="{{ $opt }}"
                                data-label="{{ $opt }}"
                                class="w-full px-3 py-2 rounded-lg text-left text-xs sm:text-sm flex items-center justify-between transition
                                       {{ $perokokVal === $opt ? 'bg-medblue/10 text-medblue font-semibold' : 'text-slate-700 hover:bg-slate-100' }}">
                            <span>{{ $opt }}</span>
                            <svg data-check class="w-4 h-4 text-medblue {{ $perokokVal === $opt ? '' : 'hidden' }}" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/>
                            </svg>
                        </button>
                    @endforeach
                </div>
            </div>

            {{-- Pacemaker --}}
            <div class="g-field">
                <input type="text" id="pacemaker" name="pacemaker" value="{{ $val('pacemaker', 'not present') }}" placeholder="not present" class="g-input">
                <label for="pacemaker" class="g-label">Pacemaker (PCM)</label>
            </div>

            {{-- Alasan Pemeriksaan --}}
            <div class="g-field md:col-span-2">
                <input type="text" id="alasan_pemeriksaan" name="alasan_pemeriksaan" value="{{ $val('alasan_pemeriksaan') }}" placeholder="Contoh: Palpitation" class="g-input">
                <label for="alasan_pemeriksaan" class="g-label">Alasan Pemeriksaan (Reason for Admission)</label>
            </div>

            {{-- Obat Rutin & Riwayat Medis --}}
            <div class="md:col-span-3 grid grid-cols-1 md:grid-cols-2 gap-5">
                <div class="g-field">
                    <textarea id="obat_rutin" name="obat_rutin" rows="2" placeholder="Contoh: Concor, V-Block..." class="g-input g-textarea resize-y">{{ $val('obat_rutin') }}</textarea>
                    <label for="obat_rutin" class="g-label">Obat Rutin (Medications)</label>
                </div>
                <div class="g-field">
                    <textarea id="riwayat_medis" name="riwayat_medis" rows="2" placeholder="Contoh: Post ablasi PVC..." class="g-input g-textarea resize-y">{{ $val('riwayat_medis') }}</textarea>
                    <label for="riwayat_medis" class="g-label">Riwayat Medis (Medical History)</label>
                </div>
            </div>
        </div>
    </section>

    {{-- 2. INFO PEREKAMAN --}}
    <section class="bg-white rounded-2xl border border-slate-200/90 shadow-sm">
        <div class="px-5 py-3.5 bg-slate-50/90 border-b border-slate-200/80 rounded-t-2xl flex items-center gap-2.5">
            <span class="w-6 h-6 rounded-lg bg-slate-200/80 text-medblue text-xs font-bold flex items-center justify-center">2</span>
            <h2 class="text-sm font-semibold text-slate-900">Informasi Perekaman (Recording Info)</h2>
        </div>

        <div class="p-5 sm:p-6 grid grid-cols-1 md:grid-cols-4 gap-5">
            {{-- Tanggal Tes --}}
            <div class="g-field has-value" data-date-field>
                <input type="text" id="tanggal_tes" name="tanggal_tes" value="{{ $tglTesVal }}" required
                       placeholder="Pilih tanggal & jam tes" class="g-input pr-10 js-datetimepicker" autocomplete="off">
                <label for="tanggal_tes" class="g-label">Tanggal Tes <span class="text-red-500">*</span></label>
                <span class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-slate-400">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5"/>
                    </svg>
                </span>
            </div>

            {{-- Waktu Mulai --}}
            <div class="g-field has-value" data-date-field>
                <input type="text" id="waktu_mulai" name="waktu_mulai" value="{{ $waktuMulaiVal }}" required
                       placeholder="Waktu mulai rekam" class="g-input pr-10 js-datetimepicker" autocomplete="off">
                <label for="waktu_mulai" class="g-label">Waktu Mulai Rekam <span class="text-red-500">*</span></label>
                <span class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-slate-400">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                </span>
            </div>

            {{-- Waktu Selesai --}}
            <div class="g-field has-value" data-date-field>
                <input type="text" id="waktu_selesai" name="waktu_selesai" value="{{ $waktuSelesaiVal }}" required
                       placeholder="Waktu selesai rekam" class="g-input pr-10 js-datetimepicker" autocomplete="off">
                <label for="waktu_selesai" class="g-label">Waktu Selesai Rekam <span class="text-red-500">*</span></label>
                <span class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-slate-400">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                </span>
            </div>

            {{-- Durasi Otomatis --}}
            <div class="g-field has-value is-readonly">
                <input type="text" id="preview_durasi" readonly value="{{ $h?->durasi_rekam ?? '-' }}" placeholder=" "
                       class="g-input g-input-readonly font-mono font-semibold">
                <label for="preview_durasi" class="g-label">Durasi Otomatis (HH:MM)</label>
            </div>

            {{-- Jumlah Leads --}}
            <div class="g-field">
                <input type="number" id="jumlah_lead" name="jumlah_lead" value="{{ $val('jumlah_lead', 12) }}" min="1" max="15" required placeholder="12" class="g-input">
                <label for="jumlah_lead" class="g-label">Jumlah Leads <span class="text-red-500">*</span></label>
            </div>

            {{-- Kualitas Sinyal --}}
            <div class="g-field">
                <input type="number" id="kualitas_sinyal" name="kualitas_sinyal" value="{{ $val('kualitas_sinyal', 100) }}" min="0" max="100" required placeholder="100" class="g-input">
                <label for="kualitas_sinyal" class="g-label">Kualitas Sinyal (%) <span class="text-red-500">*</span></label>
            </div>

            {{-- Teknisi --}}
            <div class="g-field">
                <input type="text" id="nama_teknisi" name="nama_teknisi" value="{{ $val('nama_teknisi') }}" placeholder="Nama petugas" class="g-input">
                <label for="nama_teknisi" class="g-label">Teknisi</label>
            </div>

            {{-- Info Perangkat --}}
            <div class="g-field">
                <input type="text" id="info_perangkat" name="info_perangkat" value="{{ $val('info_perangkat', 'BTL CardioPoint 2.42.604.0, BTL-08 Holter') }}" placeholder="BTL-08 Holter" class="g-input">
                <label for="info_perangkat" class="g-label">Info Perangkat / Software</label>
            </div>
        </div>
    </section>

    {{-- 3. RINGKASAN METRIK MESIN BTL (7 GRUP) --}}
    <section class="bg-white rounded-2xl border border-slate-200/90 shadow-sm">
        <div class="px-5 py-3.5 bg-slate-50/90 border-b border-slate-200/80 rounded-t-2xl flex flex-col sm:flex-row sm:items-center sm:justify-between gap-1">
            <div class="flex items-center gap-2.5">
                <span class="w-6 h-6 rounded-lg bg-slate-200/80 text-medblue text-xs font-bold flex items-center justify-center">3</span>
                <h2 class="text-sm font-semibold text-slate-900">Ringkasan Metrik Mesin BTL CardioPoint</h2>
            </div>
            <span class="text-[11px] text-slate-500">Salin nilai dari layar atau hasil cetak BTL CardioPoint</span>
        </div>

        <div class="p-5 sm:p-6 grid grid-cols-1 lg:grid-cols-2 gap-5">
            {{-- KOLOM KIRI: HR, PAUSES, AF, BRADYCARDIA, ST --}}
            <div class="space-y-5">
                {{-- Heart Rate --}}
                <div class="border border-slate-200/90 rounded-xl p-4 bg-white">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-700 mb-4 pb-2 border-b border-slate-100">Heart Rate</h3>
                    <div class="grid grid-cols-2 gap-4">
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[hr][beats_total]" value="{{ $m('hr', 'beats_total') }}" placeholder="109 680" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">Beats Total</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[hr][paced_pct]" value="{{ $m('hr', 'paced_pct', '0%') }}" placeholder="0%" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">% Paced</label>
                        </div>
                        <div class="g-field">
                            <input type="number" name="ringkasan_mesin[hr][hr_max]" value="{{ $m('hr', 'hr_max') }}" placeholder="137" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">HR Max (bpm)</label>
                        </div>
                        <div class="g-field">
                            <input type="number" name="ringkasan_mesin[hr][hr_min]" value="{{ $m('hr', 'hr_min') }}" placeholder="51" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">HR Min (bpm)</label>
                        </div>
                        <div class="g-field">
                            <input type="number" name="ringkasan_mesin[hr][hr_avg]" value="{{ $m('hr', 'hr_avg') }}" placeholder="79" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">HR Avg (bpm)</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[hr][circadian_index]" value="{{ $m('hr', 'circadian_index') }}" placeholder="1.28" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">Circadian Index</label>
                        </div>
                        <div class="g-field">
                            <input type="number" name="ringkasan_mesin[hr][sinus_max]" value="{{ $m('hr', 'sinus_max') }}" placeholder="137" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">Sinus HR Max (bpm)</label>
                        </div>
                        <div class="g-field">
                            <input type="number" name="ringkasan_mesin[hr][sinus_min]" value="{{ $m('hr', 'sinus_min') }}" placeholder="51" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">Sinus HR Min (bpm)</label>
                        </div>
                        <div class="g-field">
                            <input type="number" name="ringkasan_mesin[hr][avg_awake]" value="{{ $m('hr', 'avg_awake') }}" placeholder="87" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">HR Avg Awake (bpm)</label>
                        </div>
                        <div class="g-field">
                            <input type="number" name="ringkasan_mesin[hr][avg_sleep]" value="{{ $m('hr', 'avg_sleep') }}" placeholder="68" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">HR Avg Sleep (bpm)</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[hr][tachy_pct]" value="{{ $m('hr', 'tachy_pct') }}" placeholder="5%" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">Tachy (%)</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[hr][brady_pct]" value="{{ $m('hr', 'brady_pct') }}" placeholder="10%" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">Brady (%)</label>
                        </div>
                    </div>
                </div>

                {{-- Pauses & AF --}}
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="border border-slate-200/90 rounded-xl p-4 bg-white">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-700 mb-4 pb-2 border-b border-slate-100">Pauses</h3>
                        <div class="space-y-4">
                            <div class="g-field">
                                <input type="text" name="ringkasan_mesin[pauses][rr_max_ms]" value="{{ $m('pauses', 'rr_max_ms') }}" placeholder="1 560" class="g-input g-input-sm">
                                <label class="g-label g-label-sm">RR Max (ms)</label>
                            </div>
                            <div class="g-field">
                                <input type="number" name="ringkasan_mesin[pauses][pauses_gt_2000ms]" value="{{ $m('pauses', 'pauses_gt_2000ms', 0) }}" placeholder="0" class="g-input g-input-sm">
                                <label class="g-label g-label-sm">Pauses (&gt;2000ms)</label>
                            </div>
                        </div>
                    </div>

                    <div class="border border-slate-200/90 rounded-xl p-4 bg-white">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-700 mb-4 pb-2 border-b border-slate-100">Atrial Fibrillation</h3>
                        <div class="space-y-4">
                            <div class="g-field">
                                <input type="text" name="ringkasan_mesin[af][af_total]" value="{{ $m('af', 'af_total') }}" placeholder="0" class="g-input g-input-sm">
                                <label class="g-label g-label-sm">AF Total</label>
                            </div>
                            <div class="g-field">
                                <input type="number" name="ringkasan_mesin[af][af_hr_max]" value="{{ $m('af', 'af_hr_max', 0) }}" placeholder="0" class="g-input g-input-sm">
                                <label class="g-label g-label-sm">AF HR Max (bpm)</label>
                            </div>
                            <div class="g-field">
                                <input type="text" name="ringkasan_mesin[af][af_longest]" value="{{ $m('af', 'af_longest') }}" placeholder="-" class="g-input g-input-sm">
                                <label class="g-label g-label-sm">AF Longest</label>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Bradycardia & ST --}}
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="border border-slate-200/90 rounded-xl p-4 bg-white">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-700 mb-4 pb-2 border-b border-slate-100">Bradycardia</h3>
                        <div class="grid grid-cols-2 gap-3.5">
                            <div class="g-field">
                                <input type="number" name="ringkasan_mesin[bradycardia][slowest_bpm]" value="{{ $m('bradycardia', 'slowest_bpm') }}" placeholder="55" class="g-input g-input-sm">
                                <label class="g-label g-label-sm">Slowest (bpm)</label>
                            </div>
                            <div class="g-field">
                                <input type="text" name="ringkasan_mesin[bradycardia][slowest_time]" value="{{ $m('bradycardia', 'slowest_time') }}" placeholder="00:09:00" class="g-input g-input-sm">
                                <label class="g-label g-label-sm">Slowest Time</label>
                            </div>
                            <div class="g-field">
                                <input type="number" name="ringkasan_mesin[bradycardia][longest_bpm]" value="{{ $m('bradycardia', 'longest_bpm') }}" placeholder="55" class="g-input g-input-sm">
                                <label class="g-label g-label-sm">Longest (bpm)</label>
                            </div>
                            <div class="g-field">
                                <input type="text" name="ringkasan_mesin[bradycardia][longest_duration]" value="{{ $m('bradycardia', 'longest_duration') }}" placeholder="00:09:00" class="g-input g-input-sm">
                                <label class="g-label g-label-sm">Longest Dur.</label>
                            </div>
                        </div>
                    </div>

                    <div class="border border-slate-200/90 rounded-xl p-4 bg-white">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-700 mb-4 pb-2 border-b border-slate-100">ST Segment</h3>
                        <div class="grid grid-cols-2 gap-3.5">
                            <div class="g-field">
                                <input type="text" name="ringkasan_mesin[st][elevation_max_mv]" value="{{ $m('st', 'elevation_max_mv') }}" placeholder="0.16" class="g-input g-input-sm">
                                <label class="g-label g-label-sm">Elev. Max (mV)</label>
                            </div>
                            <div class="g-field">
                                <input type="text" name="ringkasan_mesin[st][elevation_lead]" value="{{ $m('st', 'elevation_lead') }}" placeholder="I" class="g-input g-input-sm">
                                <label class="g-label g-label-sm">Elev. Lead</label>
                            </div>
                            <div class="g-field">
                                <input type="text" name="ringkasan_mesin[st][depression_max_mv]" value="{{ $m('st', 'depression_max_mv') }}" placeholder="-0.22" class="g-input g-input-sm">
                                <label class="g-label g-label-sm">Depr. Max (mV)</label>
                            </div>
                            <div class="g-field">
                                <input type="text" name="ringkasan_mesin[st][depression_lead]" value="{{ $m('st', 'depression_lead') }}" placeholder="V5" class="g-input g-input-sm">
                                <label class="g-label g-label-sm">Depr. Lead</label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- KOLOM KANAN: VENTRICULAR ECTOPY & SUPRAVENTRICULAR ECTOPY --}}
            <div class="space-y-5">
                {{-- Ventricular Ectopy --}}
                <div class="border border-slate-200/90 rounded-xl p-4 bg-white">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-700 mb-4 pb-2 border-b border-slate-100">Ventricular Ectopy (VE)</h3>
                    <div class="grid grid-cols-2 gap-4">
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[ve][v_total]" value="{{ $m('ve', 'v_total') }}" placeholder="674" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">V Total</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[ve][v_total_pct]" value="{{ $m('ve', 'v_total_pct') }}" placeholder="<1%" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">V Total (%)</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[ve][v_hour_max]" value="{{ $m('ve', 'v_hour_max') }}" placeholder="132" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">V/Hour Max</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[ve][vtach_episodes]" value="{{ $m('ve', 'vtach_episodes') }}" placeholder="0" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">V Tach Episodes</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[ve][vtach_fastest]" value="{{ $m('ve', 'vtach_fastest') }}" placeholder="-" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">V Tach Fastest</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[ve][v_seq_longest]" value="{{ $m('ve', 'v_seq_longest') }}" placeholder="-" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">V Sequence Longest</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[ve][triplets_runs]" value="{{ $m('ve', 'triplets_runs') }}" placeholder="0 / 0 beats" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">Triplets / Runs</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[ve][couplets]" value="{{ $m('ve', 'couplets') }}" placeholder="0 / 0 beats" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">Couplets</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[ve][bigeminy_ep]" value="{{ $m('ve', 'bigeminy_ep') }}" placeholder="68" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">Bigeminy (Episodes)</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[ve][bigeminy_beats]" value="{{ $m('ve', 'bigeminy_beats') }}" placeholder="272" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">Bigeminy (Beats)</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[ve][trigeminy_ep]" value="{{ $m('ve', 'trigeminy_ep') }}" placeholder="46" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">Trigeminy (Episodes)</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[ve][trigeminy_beats]" value="{{ $m('ve', 'trigeminy_beats') }}" placeholder="117" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">Trigeminy (Beats)</label>
                        </div>
                    </div>
                </div>

                {{-- Supraventricular Ectopy --}}
                <div class="border border-slate-200/90 rounded-xl p-4 bg-white">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-slate-700 mb-4 pb-2 border-b border-slate-100">Supraventricular Ectopy (SVE)</h3>
                    <div class="grid grid-cols-2 gap-4">
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[sve][s_all]" value="{{ $m('sve', 's_all') }}" placeholder="0" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">S All</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[sve][s_all_pct]" value="{{ $m('sve', 's_all_pct') }}" placeholder="<1%" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">S All (%)</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[sve][svtach_episodes]" value="{{ $m('sve', 'svtach_episodes') }}" placeholder="0" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">SV Tach Episodes</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[sve][svtach_fastest]" value="{{ $m('sve', 'svtach_fastest') }}" placeholder="-" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">SV Tach Fastest</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[sve][s_seq_longest]" value="{{ $m('sve', 's_seq_longest') }}" placeholder="-" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">S Sequence Longest</label>
                        </div>
                        <div class="g-field">
                            <input type="text" name="ringkasan_mesin[sve][triplets_runs]" value="{{ $m('sve', 'triplets_runs') }}" placeholder="0 / 0 beats" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">Triplets / Runs</label>
                        </div>
                        <div class="g-field col-span-2">
                            <input type="text" name="ringkasan_mesin[sve][couplets]" value="{{ $m('sve', 'couplets') }}" placeholder="0 / 0 beats" class="g-input g-input-sm">
                            <label class="g-label g-label-sm">Couplets</label>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- 4. MEDICAL FINDINGS, CONCLUSION, SUGGESTION & DOKTER --}}
    <section class="bg-white rounded-2xl border border-slate-200/90 shadow-sm">
        <div class="px-5 py-3.5 bg-slate-50/90 border-b border-slate-200/80 rounded-t-2xl flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2.5">
                <span class="w-6 h-6 rounded-lg bg-slate-200/80 text-medblue text-xs font-bold flex items-center justify-center">4</span>
                <h2 class="text-sm font-semibold text-slate-900">Medical Findings, Kesimpulan &amp; Validasi Dokter</h2>
            </div>

            @if($cloudAiReady)
                <button type="button"
                        id="holter-ai-handwriting-btn"
                        title="Gunakan Vision AI khusus untuk membaca tulisan tangan dokter (Medical Findings, Reason, History) & stempel di bawah TTD tanpa mengubah angka mesin"
                        class="hidden inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-white hover:bg-sky-50 border border-slate-200 hover:border-sky-300 text-[11px] font-medium text-slate-700 hover:text-medblue transition">
                    <svg class="w-3 h-3 text-medblue shrink-0" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                        <path d="M12 2C12 7.523 7.523 12 2 12C7.523 12 12 16.477 12 22C12 16.477 16.477 12 22 12C16.477 12 12 7.523 12 2Z"/>
                    </svg>
                    <span id="holter-ai-handwriting-label">Bantu Baca Tulisan &amp; Stempel (AI)</span>
                </button>
            @endif
        </div>

        <div class="p-5 sm:p-6 space-y-5">
            <div class="g-field">
                <textarea id="medical_findings" name="medical_findings" rows="4"
                          placeholder="- Basic rhythm: sinus rhythm&#10;- Chronotropic competence&#10;- AV node conduction good&#10;- Tachy episode: infrequent PVC (<1%)&#10;- Brady episode: 0"
                          class="g-input g-textarea resize-y">{{ $val('medical_findings') }}</textarea>
                <label for="medical_findings" class="g-label">Medical Findings (Catatan Bebas Dokter)</label>
                <p class="mt-1.5 text-[11px] text-slate-400">
                    Format tiap dokter bisa berbeda. Jika dokter tidak memisahkan <em>Conclusion</em> atau <em>Suggestion</em>, cukup tulis seluruh temuan di kolom ini dan biarkan kolom opsional di bawah kosong.
                </p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                <div class="g-field">
                    <textarea id="conclusion" name="conclusion" rows="3"
                              placeholder="Opsional — isi jika dokter menulis bagian Conclusion terpisah"
                              class="g-input g-textarea resize-y">{{ $val('conclusion') }}</textarea>
                    <label for="conclusion" class="g-label">Conclusion <span class="text-slate-400 font-normal">(Opsional)</span></label>
                </div>
                <div class="g-field">
                    <textarea id="suggestion" name="suggestion" rows="3"
                              placeholder="Opsional — isi jika dokter menulis bagian Suggestion / Saran terpisah"
                              class="g-input g-textarea resize-y">{{ $val('suggestion') }}</textarea>
                    <label for="suggestion" class="g-label">Suggestion <span class="text-slate-400 font-normal">(Opsional)</span></label>
                </div>
            </div>

            <div class="pt-4 border-t border-slate-100 grid grid-cols-1 md:grid-cols-3 gap-5">
                {{-- Nama Dokter Pemeriksa (Select dari DB Dokter) --}}
                <div class="g-field {{ $namaDokterVal ? 'has-value' : '' }}"
                     data-custom-select
                     data-dokter-select
                     data-required="true"
                     data-field-label="Dokter Pemeriksa">
                    <input type="hidden" id="dokter_id" name="dokter_id" value="{{ $dokterIdVal }}" data-dokter-id-input>
                    <input type="hidden" id="nama_dokter" name="nama_dokter" value="{{ $namaDokterVal }}" data-select-value>

                    <button type="button" data-select-trigger
                            class="g-input text-left flex items-center justify-between gap-2 pr-3 min-h-[45px]">
                        <span data-select-label class="truncate {{ $namaDokterVal ? 'text-slate-900' : 'text-transparent' }}">
                            {{ $namaDokterVal ?: 'Pilih dokter pemeriksa' }}
                        </span>
                        <svg class="cselect-chevron w-4 h-4 text-slate-400 shrink-0 transition-transform duration-200" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5"/>
                        </svg>
                    </button>
                    <label class="g-label">Nama Dokter Pemeriksa <span class="text-red-500">*</span></label>

                    <div class="cselect-menu absolute left-0 right-0 bottom-full mb-1.5 bg-white rounded-xl border border-slate-200 shadow-lg shadow-slate-900/10 p-1.5 z-30 max-h-60 overflow-y-auto">
                        @forelse($daftarDokter as $dokter)
                            @php
                                $isSelectedDokter = ($dokterIdVal !== '' && (string) $dokter->id === $dokterIdVal)
                                    || ($dokterIdVal === '' && $namaDokterVal === $dokter->nama);
                            @endphp
                            <button type="button"
                                    data-select-option
                                    data-value="{{ $dokter->nama }}"
                                    data-label="{{ $dokter->nama }}"
                                    data-dokter-id="{{ $dokter->id }}"
                                    data-jabatan="{{ $dokter->jabatan ?? '' }}"
                                    data-sip="{{ $dokter->sip ?? '' }}"
                                    class="w-full px-3 py-2 rounded-lg text-left text-xs sm:text-sm flex items-center justify-between gap-2 transition
                                           {{ $isSelectedDokter ? 'bg-medblue/10 text-medblue font-semibold' : 'text-slate-700 hover:bg-slate-100' }}">
                                <span class="min-w-0">
                                    <span class="block truncate">{{ $dokter->nama }}</span>
                                    @if($dokter->jabatan)
                                        <span class="block text-[11px] font-normal text-slate-400 truncate">{{ $dokter->jabatan }}</span>
                                    @endif
                                </span>
                                <svg data-check class="w-4 h-4 text-medblue shrink-0 {{ $isSelectedDokter ? '' : 'hidden' }}" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/>
                                </svg>
                            </button>
                        @empty
                            <div class="px-3 py-2.5 text-xs text-slate-400 text-center">
                                Belum ada data dokter di database.
                            </div>
                        @endforelse
                    </div>
                </div>

                <div class="g-field">
                    <input type="text" id="jabatan_dokter" name="jabatan_dokter" value="{{ $val('jabatan_dokter') }}"
                           placeholder="Konsultan Intervensi dan Aritmia" class="g-input">
                    <label for="jabatan_dokter" class="g-label">Jabatan / Subspesialis</label>
                </div>
                <div class="g-field">
                    <input type="text" id="sip_dokter" name="sip_dokter" value="{{ $val('sip_dokter') }}"
                           placeholder="SIP. ..." class="g-input">
                    <label for="sip_dokter" class="g-label">No. SIP Dokter</label>
                </div>
            </div>
        </div>
    </section>

    {{-- TOMBOL AKSI --}}
    <div class="flex items-center justify-end gap-3 pt-1">
        <a href="{{ route('kardiologi.holter.index') }}"
           class="px-5 py-2.5 text-sm font-medium bg-white border border-slate-300 text-slate-700 hover:bg-slate-100 rounded-xl transition">
            Batal
        </a>
        <button type="submit"
                class="inline-flex items-center gap-2 px-6 py-2.5 text-sm font-semibold bg-medblue hover:bg-mednavy text-white rounded-xl shadow-sm transition">
            <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/>
            </svg>
            <span>{{ $submitLabel ?? 'Simpan Pemeriksaan' }}</span>
        </button>
    </div>
</div>

@push('scripts')
{{-- Modal Lightbox Pratinjau & Zoom Dokumen Hasil Scan --}}
<div id="holter-preview-modal"
     role="dialog"
     aria-modal="true"
     aria-hidden="true"
     class="fixed inset-0 z-[9995] bg-slate-950/85 backdrop-blur-xs flex flex-col select-none">

    {{-- Toolbar Atas: Logo RSPAD | TNI di Kiri + Judul File & Kontrol Zoom --}}
    <div class="px-4 sm:px-6 py-3 bg-slate-900/85 border-b border-white/10 flex items-center justify-between gap-3 shrink-0">
        <div class="flex items-center gap-3 min-w-0">
            <div class="flex items-center gap-2 pr-3 border-r border-white/15 shrink-0 select-none">
                <img src="{{ asset('images/logo.png') }}" alt="RSPAD Gatot Soebroto" class="h-6 w-auto object-contain">
                <span class="h-4 w-px bg-white/25" aria-hidden="true"></span>
                <img src="{{ asset('images/logo-tni.png') }}" alt="TNI" class="h-6 w-auto object-contain" onerror="this.style.display='none'">
            </div>
            <div class="min-w-0">
                <p id="holter-preview-filename" class="text-xs sm:text-sm font-medium text-white truncate">
                    Pratinjau Dokumen
                </p>
                <p class="text-[11px] text-slate-400 hidden sm:block">
                    Scroll untuk zoom &bull; Klik-geser saat diperbesar &bull; Klik 2x reset
                </p>
            </div>
        </div>

        <div class="flex items-center gap-1.5 shrink-0">
            <button type="button" id="holter-zoom-out" title="Perkecil"
                    class="p-2 rounded-lg bg-white/10 hover:bg-white/20 text-white transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 12h-15"/>
                </svg>
            </button>

            <button type="button" id="holter-zoom-reset" title="Reset Zoom (100%)"
                    class="px-2.5 py-1.5 rounded-lg bg-white/10 hover:bg-white/20 text-white text-xs font-semibold tabular-nums min-w-[54px] transition">
                <span id="holter-zoom-label">100%</span>
            </button>

            <button type="button" id="holter-zoom-in" title="Perbesar"
                    class="p-2 rounded-lg bg-white/10 hover:bg-white/20 text-white transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/>
                </svg>
            </button>

            <button type="button" id="holter-zoom-rotate" title="Putar 90°"
                    class="p-2 rounded-lg bg-white/10 hover:bg-white/20 text-white transition ml-1">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99"/>
                </svg>
            </button>

            <button type="button" id="holter-preview-close" title="Tutup (Esc)"
                    class="p-2 rounded-lg bg-white/10 hover:bg-red-500/80 text-white transition ml-1">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                </svg>
            </button>
        </div>
    </div>

    {{-- Stage Gambar Interaktif (Zoom + Pan) --}}
    <div id="holter-preview-stage"
         class="flex-1 min-h-0 overflow-hidden flex items-center justify-center p-4 cursor-zoom-in">
        <img id="holter-preview-full-img"
             src=""
             alt="Pratinjau dokumen hasil scan"
             draggable="false"
             class="max-w-full max-h-full object-contain rounded-lg shadow-2xl transition-transform duration-100 ease-out will-change-transform">
    </div>
</div>

{{-- Modal Live Kamera HP & Laptop (WebRTC) --}}
<div id="holter-camera-modal"
     data-btl-logo="{{ asset('images/BTL_LOGO_color_RGB_Blue_Logo.png') }}"
     role="dialog"
     aria-modal="true"
     aria-hidden="true"
     class="fixed inset-0 z-[9996] bg-slate-950/95 backdrop-blur-sm flex flex-col select-none">

    {{-- Toolbar Atas --}}
    <div class="px-4 sm:px-6 py-3 bg-slate-900/90 border-b border-white/10 flex items-center justify-between gap-3 shrink-0">
        <div class="flex items-center gap-3 min-w-0">
            <div class="flex items-center gap-2 pr-3 border-r border-white/15 shrink-0 select-none">
                <img src="{{ asset('images/logo.png') }}" alt="RSPAD Gatot Soebroto" class="h-6 w-auto object-contain">
                <span class="h-4 w-px bg-white/25" aria-hidden="true"></span>
                <img src="{{ asset('images/logo-tni.png') }}" alt="TNI" class="h-6 w-auto object-contain" onerror="this.style.display='none'">
            </div>
            <div class="min-w-0">
                <p class="text-xs sm:text-sm font-semibold text-white truncate">
                    Kamera Scan Hasil Holter
                </p>
                <p id="holter-camera-subtitle" class="text-[11px] text-slate-400 truncate">
                    Posisikan lembar BTL Holter tegak lurus &amp; fokus di dalam bingkai
                </p>
            </div>
        </div>

        <div class="flex items-center gap-1.5 shrink-0">
            {{-- Dropdown pilih kamera (muncul jika perangkat punya >1 kamera) --}}
            <select id="holter-camera-device"
                    title="Pilih Kamera"
                    class="hidden max-w-[170px] sm:max-w-[220px] px-2.5 py-1.5 rounded-lg bg-white/10 hover:bg-white/15 border border-white/15 text-white text-xs outline-none cursor-pointer">
            </select>

            {{-- Flash / Torch (muncul jika kamera mendukung lampu kilat) --}}
            <button type="button" id="holter-camera-torch" title="Lampu Flash"
                    class="hidden p-2 rounded-lg bg-white/10 hover:bg-white/20 text-white transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 13.5l10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75z"/>
                </svg>
            </button>

            {{-- Ganti Kamera Depan / Belakang --}}
            <button type="button" id="holter-camera-switch" title="Ganti Kamera (Depan / Belakang)"
                    class="hidden p-2 rounded-lg bg-white/10 hover:bg-white/20 text-white transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99"/>
                </svg>
            </button>

            {{-- Tutup Modal --}}
            <button type="button" id="holter-camera-close" title="Tutup Kamera (Esc)"
                    class="p-2 rounded-lg bg-white/10 hover:bg-red-500/80 text-white transition ml-0.5">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                </svg>
            </button>
        </div>
    </div>

    {{-- Viewfinder Utama --}}
    <div class="relative flex-1 min-h-0 overflow-hidden bg-black flex items-center justify-center p-2 sm:p-4">
        {{-- Live Video Stream --}}
        <video id="holter-camera-video"
               autoplay
               playsinline
               muted
               class="max-w-full max-h-full w-auto h-auto object-contain rounded-xl shadow-2xl hidden"></video>

        {{-- Hasil Jepretan (Mode Preview) --}}
        <img id="holter-camera-snapshot"
             src=""
             alt="Hasil foto kamera"
             class="max-w-full max-h-full w-auto h-auto object-contain rounded-xl shadow-2xl hidden">

        {{-- Instruksi Panduan Realtime (Simpel di Atas Viewfinder) --}}
        <div id="holter-camera-coach"
             class="hidden pointer-events-none absolute top-3 sm:top-4 left-1/2 -translate-x-1/2 z-20 max-w-[92%] px-3.5 py-1.5 rounded-full bg-slate-950/80 backdrop-blur-md border border-white/15 shadow-lg transition-colors duration-200">
            <span id="holter-camera-coach-text" class="block text-[11px] sm:text-xs font-medium text-white text-center truncate">
                Posisikan logo BTL pada kotak pojok kiri atas
            </span>
        </div>

        {{-- Overlay Bingkai Panduan Dokumen A4 + Target Logo BTL --}}
        <div id="holter-camera-guide"
             data-state="idle"
             style="aspect-ratio: 210 / 297;"
             class="hidden pointer-events-none absolute inset-0 m-auto h-[76%] sm:h-[80%] max-h-[70vh] max-w-[86vw] rounded-xl transition-all duration-200">
            {{-- 4 Sudut Bingkai Dinamis --}}
            <span class="cam-corner absolute -top-0.5 -left-0.5 w-7 h-7 border-t-[3.5px] border-l-[3.5px] rounded-tl-xl transition-colors duration-200"></span>
            <span class="cam-corner absolute -top-0.5 -right-0.5 w-7 h-7 border-t-[3.5px] border-r-[3.5px] rounded-tr-xl transition-colors duration-200"></span>
            <span class="cam-corner absolute -bottom-0.5 -left-0.5 w-7 h-7 border-b-[3.5px] border-l-[3.5px] rounded-bl-xl transition-colors duration-200"></span>
            <span class="cam-corner absolute -bottom-0.5 -right-0.5 w-7 h-7 border-b-[3.5px] border-r-[3.5px] rounded-br-xl transition-colors duration-200"></span>

            {{-- Kotak Target Logo BTL (dengan bayangan logo BTL asli sebagai acuan posisi) --}}
            <div id="holter-camera-btl-box"
                 class="absolute top-[2.5%] left-[3%] w-[30%] h-[13.5%] rounded-lg border-2 border-dashed border-sky-400/85 bg-slate-950/35 px-1.5 py-1 flex items-center justify-center transition-all duration-200">
                <img id="holter-camera-btl-ghost"
                     src="{{ asset('images/BTL_LOGO_color_RGB_Blue_Logo.png') }}"
                     alt="Panduan Logo BTL"
                     class="max-w-full max-h-full object-contain opacity-75 drop-shadow transition-opacity duration-200">
                <span id="holter-camera-btl-badge"
                      class="hidden absolute -bottom-2.5 left-1/2 -translate-x-1/2 px-1.5 py-0.5 rounded bg-emerald-500 text-[9px] font-bold tracking-wide text-slate-950 whitespace-nowrap shadow">
                    BTL OK
                </span>
            </div>

            {{-- Garis Scanner Bergerak --}}
            <div id="holter-camera-scanline"
                 class="absolute left-2 right-2 h-0.5 rounded-full bg-gradient-to-r from-transparent via-sky-400/85 to-transparent shadow-[0_0_10px_rgba(56,189,248,0.8)] camera-scanline-anim"></div>
        </div>

        {{-- Efek Kilat Shutter --}}
        <div id="holter-camera-flash-fx" class="hidden pointer-events-none absolute inset-0 bg-white"></div>

        {{-- Loading Kamera --}}
        <div id="holter-camera-loading" class="flex flex-col items-center justify-center text-center gap-3 px-6">
            <div class="w-10 h-10 rounded-full border-[3px] border-white/20 border-t-sky-400 animate-spin"></div>
            <p class="text-xs sm:text-sm font-medium text-slate-200">Menghubungkan ke kamera...</p>
            <p class="text-[11px] text-slate-400 max-w-xs">Izinkan akses kamera pada popup browser jika diminta.</p>
        </div>

        {{-- Error Kamera --}}
        <div id="holter-camera-error" class="hidden flex flex-col items-center justify-center text-center gap-3 px-6 max-w-md">
            <div class="w-12 h-12 rounded-2xl bg-amber-500/15 border border-amber-400/30 flex items-center justify-center text-amber-400">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/>
                </svg>
            </div>
            <div>
                <p id="holter-camera-error-title" class="text-sm font-semibold text-white">Kamera Tidak Dapat Diakses</p>
                <p id="holter-camera-error-msg" class="text-xs text-slate-300 mt-1 leading-relaxed">
                    Pastikan kamera terhubung dan izin kamera di browser sudah diaktifkan.
                </p>
            </div>
            <div class="flex flex-wrap items-center justify-center gap-2 mt-1">
                <button type="button" id="holter-camera-retry"
                        class="px-4 py-2 rounded-xl bg-medblue hover:bg-sky-600 text-white text-xs font-semibold transition">
                    Coba Lagi
                </button>
                <button type="button" id="holter-camera-fallback-btn"
                        class="px-4 py-2 rounded-xl bg-white/10 hover:bg-white/20 border border-white/15 text-white text-xs font-medium transition">
                    Kamera Bawaan / Pilih Foto
                </button>
            </div>
        </div>
    </div>

    {{-- Kontrol Bawah (Simpel & Rapi) --}}
    <div class="px-4 sm:px-6 py-3.5 bg-slate-900/95 border-t border-white/10 shrink-0">
        {{-- Mode Live Capture --}}
        <div id="holter-camera-live-controls" class="max-w-md mx-auto grid grid-cols-3 items-center gap-3">
            <div class="flex items-center justify-start">
                <button type="button"
                        id="holter-camera-auto-toggle"
                        title="Jepret otomatis saat logo BTL &amp; kertas sudah pas"
                        class="px-3.5 py-2 rounded-xl bg-emerald-500/20 hover:bg-emerald-500/30 border border-emerald-400/40 text-emerald-300 text-xs font-semibold transition">
                    <span id="holter-camera-auto-label">Auto: ON</span>
                </button>
            </div>

            {{-- Tombol Shutter Utama + Ring Progress Auto-Capture --}}
            <div class="flex items-center justify-center">
                <button type="button"
                        id="holter-camera-capture"
                        disabled
                        title="Ambil Foto Manual (Spasi)"
                        class="group relative w-16 h-16 rounded-full flex items-center justify-center transition active:scale-95 disabled:opacity-40 disabled:cursor-not-allowed">
                    <svg class="absolute inset-0 w-full h-full -rotate-90 pointer-events-none" viewBox="0 0 68 68">
                        <circle cx="34" cy="34" r="31" fill="none" stroke="rgba(255,255,255,0.28)" stroke-width="3"/>
                        <circle id="holter-camera-progress-ring"
                                cx="34" cy="34" r="31"
                                fill="none"
                                stroke="#34d399"
                                stroke-width="3.6"
                                stroke-linecap="round"
                                stroke-dasharray="194.78"
                                stroke-dashoffset="194.78"
                                class="transition-all duration-150 ease-out"/>
                    </svg>
                    <span class="w-12 h-12 rounded-full bg-white group-hover:bg-sky-100 transition flex items-center justify-center shadow-lg">
                        <svg class="w-5 h-5 text-slate-900" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6.827 6.175A2.31 2.31 0 015.186 7.23c-.38.054-.757.112-1.134.175C2.999 7.58 2.25 8.507 2.25 9.574V18a2.25 2.25 0 002.25 2.25h15A2.25 2.25 0 0021.75 18V9.574c0-1.067-.75-1.994-1.802-2.169a47.865 47.865 0 00-1.134-.175 2.31 2.31 0 01-1.64-1.055l-.822-1.316a2.192 2.192 0 00-1.736-1.039 48.774 48.774 0 00-5.232 0 2.192 2.192 0 00-1.736 1.039l-.821 1.316z"/>
                            <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 12.75a4.5 4.5 0 11-9 0 4.5 4.5 0 019 0z"/>
                        </svg>
                    </span>
                </button>
            </div>

            <div class="flex items-center justify-end">
                <button type="button"
                        id="holter-camera-native-btn"
                        title="Gunakan aplikasi kamera bawaan perangkat / galeri"
                        class="px-3.5 py-2 rounded-xl bg-white/10 hover:bg-white/20 border border-white/10 text-slate-200 text-xs font-medium transition">
                    Bawaan
                </button>
            </div>
        </div>

        {{-- Mode Preview Hasil Foto --}}
        <div id="holter-camera-preview-controls" class="hidden max-w-2xl mx-auto flex items-center justify-center gap-3">
            <button type="button" id="holter-camera-retake"
                    class="inline-flex items-center gap-1.5 px-5 py-2.5 rounded-xl bg-white/10 hover:bg-white/20 border border-white/15 text-white text-xs sm:text-sm font-medium transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99"/>
                </svg>
                <span>Foto Ulang</span>
            </button>
            <button type="button" id="holter-camera-use"
                    class="inline-flex items-center gap-2 px-6 py-2.5 rounded-xl bg-medblue hover:bg-sky-600 text-white text-xs sm:text-sm font-semibold shadow-lg transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/>
                </svg>
                <span id="holter-camera-use-label">Gunakan Foto &amp; Scan</span>
            </button>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr/dist/l10n/id.js"></script>
<script>
    /* --- 1. Hitung Durasi Otomatis (HH:MM) --- */
    function hitungDurasiPreview() {
        const mulai = document.getElementById('waktu_mulai')?.value;
        const selesai = document.getElementById('waktu_selesai')?.value;
        const out = document.getElementById('preview_durasi');
        if (!mulai || !selesai || !out) return;

        const tMulai = new Date(mulai.replace(' ', 'T'));
        const tSelesai = new Date(selesai.replace(' ', 'T'));
        const diffMs = tSelesai - tMulai;

        if (isNaN(diffMs) || diffMs <= 0) {
            out.value = 'Tidak valid';
            return;
        }
        const totalMenit = Math.floor(diffMs / 60000);
        const jam = String(Math.floor(totalMenit / 60)).padStart(2, '0');
        const menit = String(totalMenit % 60).padStart(2, '0');
        out.value = `${jam}:${menit}`;
    }

    /* --- 2. Inisialisasi Flatpickr Date & DateTime --- */
    function syncDateFieldState(inputEl, isOpen = false) {
        const field = inputEl.closest('[data-date-field]');
        if (!field) return;
        field.classList.toggle('has-value', Boolean(inputEl.value));
        field.classList.toggle('is-open', isOpen);
    }

    document.querySelectorAll('.js-datepicker').forEach((el) => {
        flatpickr(el, {
            locale: 'id',
            disableMobile: true,
            dateFormat: 'Y-m-d',
            altInput: true,
            altFormat: 'd F Y',
            altInputClass: 'g-input pr-10 cursor-pointer',
            allowInput: false,
            onReady: (_, __, inst) => syncDateFieldState(inst.input, false),
            onOpen: (_, __, inst) => syncDateFieldState(inst.input, true),
            onClose: (_, __, inst) => syncDateFieldState(inst.input, false),
            onChange: (_, __, inst) => syncDateFieldState(inst.input, false),
        });
    });

    document.querySelectorAll('.js-datetimepicker').forEach((el) => {
        flatpickr(el, {
            locale: 'id',
            disableMobile: true,
            enableTime: true,
            time_24hr: true,
            dateFormat: 'Y-m-d H:i',
            altInput: true,
            altFormat: 'd M Y, H:i',
            altInputClass: 'g-input pr-10 cursor-pointer',
            allowInput: false,
            onReady: (_, __, inst) => {
                syncDateFieldState(inst.input, false);
                hitungDurasiPreview();
            },
            onOpen: (_, __, inst) => syncDateFieldState(inst.input, true),
            onClose: (_, __, inst) => syncDateFieldState(inst.input, false),
            onChange: (_, __, inst) => {
                syncDateFieldState(inst.input, false);
                hitungDurasiPreview();
            },
        });
    });

    /* --- 3. Custom Select Dropdown UI --- */
    function closeAllCustomSelects(except = null) {
        document.querySelectorAll('[data-custom-select]').forEach((wrap) => {
            if (wrap !== except) wrap.classList.remove('is-open');
        });
    }

    document.querySelectorAll('[data-custom-select]').forEach((wrap) => {
        const trigger = wrap.querySelector('[data-select-trigger]');
        const hiddenInput = wrap.querySelector('[data-select-value]');
        const labelSpan = wrap.querySelector('[data-select-label]');
        const options = wrap.querySelectorAll('[data-select-option]');

        trigger.addEventListener('click', () => {
            const willOpen = !wrap.classList.contains('is-open');
            closeAllCustomSelects(wrap);
            wrap.classList.toggle('is-open', willOpen);
            wrap.classList.remove('is-invalid');
        });

        options.forEach((opt) => {
            opt.addEventListener('click', () => {
                const value = opt.dataset.value;
                const text = opt.dataset.label;

                hiddenInput.value = value;
                labelSpan.textContent = text;
                labelSpan.classList.remove('text-transparent');
                labelSpan.classList.add('text-slate-900');
                wrap.classList.add('has-value');
                wrap.classList.remove('is-open', 'is-invalid');

                if (wrap.hasAttribute('data-dokter-select')) {
                    const dokterIdInput = wrap.querySelector('[data-dokter-id-input]');
                    const jabatanInput = document.getElementById('jabatan_dokter');
                    const sipInput = document.getElementById('sip_dokter');
                    if (dokterIdInput) dokterIdInput.value = opt.dataset.dokterId || '';
                    if (jabatanInput) jabatanInput.value = opt.dataset.jabatan || '';
                    if (sipInput) sipInput.value = opt.dataset.sip || '';
                }

                options.forEach((o) => {
                    const active = o === opt;
                    o.classList.toggle('bg-medblue/10', active);
                    o.classList.toggle('text-medblue', active);
                    o.classList.toggle('font-semibold', active);
                    o.classList.toggle('text-slate-700', !active);
                    o.querySelector('[data-check]')?.classList.toggle('hidden', !active);
                });
            });
        });
    });

    document.addEventListener('click', (e) => {
        if (!e.target.closest('[data-custom-select]')) closeAllCustomSelects();
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') closeAllCustomSelects();
    });

    /* --- 4. Validasi Custom Select Wajib Isi Sebelum Submit --- */
    const parentForm = document.querySelector('[data-custom-select]')?.closest('form');
    if (parentForm) {
        parentForm.addEventListener('submit', (e) => {
            let firstInvalid = null;
            parentForm.querySelectorAll('[data-custom-select][data-required="true"]').forEach((wrap) => {
                const hiddenInput = wrap.querySelector('[data-select-value]');
                if (!hiddenInput?.value) {
                    wrap.classList.add('is-invalid');
                    if (!firstInvalid) firstInvalid = wrap;
                }
            });

            if (firstInvalid) {
                e.preventDefault();
                const fieldLabel = firstInvalid.dataset.fieldLabel || 'opsi wajib';
                firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
                firstInvalid.classList.add('is-open');
                rspadAlert({
                    illustration: 'action',
                    tag: 'Validasi Formulir',
                    title: 'Data Belum Lengkap',
                    text: `Silakan pilih ${fieldLabel} terlebih dahulu sebelum menyimpan.`,
                    tone: 'amber',
                    confirmTone: 'blue',
                    confirmText: 'Lengkapi Sekarang',
                });
            }
        });
    }

    hitungDurasiPreview();
</script>
<script src="{{ asset('js/holter-scanner.js') }}?v={{ filemtime(public_path('js/holter-scanner.js')) }}"></script>
@endpush
