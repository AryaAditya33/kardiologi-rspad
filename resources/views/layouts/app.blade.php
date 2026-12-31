<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', 'RSPAD Gatot Soebroto')</title>
    <link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}">

    {{-- Font Poppins --}}
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">

    {{-- Tailwind CSS CDN & SweetAlert2 --}}
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>window.RSPAD_ASSET_BASE = "{{ asset('images') }}";</script>
    <script src="{{ asset('js/rspad-modal.js') }}"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['Poppins', 'sans-serif'],
                    },
                    colors: {
                        medblue: '#1e5c40',
                        mednavy: '#14532d',
                        meddeep: '#0f2e22',
                    }
                }
            }
        }
    </script>

    <style>
        body, input, select, textarea, button {
            font-family: 'Poppins', sans-serif;
        }

        /* Custom Scrollbar Minimalis */
        ::-webkit-scrollbar {
            width: 6px;
            height: 6px;
        }
        ::-webkit-scrollbar-track {
            background: #f1f5f9;
        }
        ::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 9999px;
        }
        ::-webkit-scrollbar-thumb:hover {
            background: #94a3b8;
        }

        /* Smooth Collapse Sidebar untuk Desktop */
        @media (min-width: 1024px) {
            #sidebar {
                width: 16rem;
                transition: width 300ms cubic-bezier(0.4, 0, 0.2, 1);
            }
            #sidebar.desktop-collapsed {
                width: 0;
                box-shadow: none;
            }
            #sidebar .sidebar-inner {
                transition: opacity 220ms ease, transform 300ms cubic-bezier(0.4, 0, 0.2, 1);
            }
            #sidebar.desktop-collapsed .sidebar-inner {
                opacity: 0;
                transform: translateX(-16px);
                pointer-events: none;
            }
            #sidebar.no-transition,
            #sidebar.no-transition .sidebar-inner {
                transition: none !important;
            }
        }

        /* Animasi halus menu sidebar */
        .nav-item {
            position: relative;
            transition: background-color 180ms ease, color 180ms ease, transform 180ms ease;
        }
        .nav-item:hover {
            transform: translateX(4px);
        }
        .nav-item.nav-active:hover {
            transform: translateX(0);
        }
        .nav-item .nav-indicator {
            position: absolute;
            left: 0;
            top: 50%;
            transform: translateY(-50%) scaleY(0);
            width: 3px;
            height: 56%;
            border-radius: 0 4px 4px 0;
            background-color: #ffffff;
            transition: transform 180ms ease;
        }
        .nav-item:hover .nav-indicator {
            transform: translateY(-50%) scaleY(1);
        }
        .nav-item.nav-active .nav-indicator {
            background: linear-gradient(to bottom, #0f2e22, #14532d, #1e5c40);
            transform: translateY(-50%) scaleY(1);
        }

        /* Animasi masuk konten */
        @keyframes pageFadeIn {
            from { opacity: 0; transform: translateY(4px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        .page-enter {
            animation: pageFadeIn 220ms ease-out both;
        }

        /* Top Progress Bar Loader */
        #page-loader-bar {
            position: fixed;
            top: 0;
            left: 0;
            height: 2.5px;
            width: 0%;
            background: linear-gradient(to right, #0f2e22, #14532d, #1e5c40);
            z-index: 9999;
            opacity: 0;
            transition: width 320ms cubic-bezier(0.22, 1, 0.36, 1), opacity 180ms ease;
        }
        #page-loader-bar.active {
            opacity: 1;
        }

        /* Spinner Polos Tanpa Card */
        #page-loader-overlay {
            opacity: 0;
            pointer-events: none;
            transition: opacity 180ms ease;
        }
        #page-loader-overlay.active {
            opacity: 1;
            pointer-events: auto;
        }

        /* Transisi Dropdown Tools */
        #tools-dropdown-menu {
            opacity: 0;
            transform: translateY(-6px) scale(0.98);
            pointer-events: none;
            transition: opacity 160ms ease, transform 160ms ease;
        }
        #tools-dropdown-menu.open {
            opacity: 1;
            transform: translateY(0) scale(1);
            pointer-events: auto;
        }

        /* Status aktif tombol Tools saat dropdown terbuka */
        #tools-dropdown-btn.is-open {
            background: linear-gradient(135deg, #0f2e22, #14532d, #1e5c40);
            border-color: #14532d;
            color: #ffffff;
        }
        #tools-dropdown-btn.is-open .tools-divider {
            border-color: rgba(255, 255, 255, 0.25);
        }
        #tools-dropdown-btn.is-open .tools-icon,
        #tools-dropdown-btn.is-open #tools-chevron {
            color: #ffffff;
        }

        /* Custom SweetAlert2 Minimalis */
        .swal2-backdrop-show:not(.swal2-noanimation):not(.swal2-toast-shown) {
            backdrop-filter: blur(4px);
        }
        .swal-rspad-popup {
            border-radius: 1.125rem !important;
            padding: 1.5rem !important;
            box-shadow: 0 20px 40px -15px rgba(15, 46, 34, 0.18) !important;
            border: 1px solid #e2e8f0 !important;
            overflow: hidden !important;
        }
        .swal-rspad-popup .swal2-html-container {
            margin: 0 !important;
            padding: 0 !important;
            overflow: visible !important;
        }
        .swal-rspad-actions {
            width: 100% !important;
            margin-top: 1.25rem !important;
            padding-top: 1rem !important;
            border-top: 1px solid #f1f5f9 !important;
            gap: 0.625rem !important;
        }
        .swal-rspad-progress {
            background: linear-gradient(to right, #0f2e22, #14532d, #1e5c40) !important;
            height: 2.5px !important;
        }
        .swal-stage-dots {
            background-image: radial-gradient(#cbd5e1 0.85px, transparent 0.85px);
            background-size: 14px 14px;
        }

    </style>

    @stack('styles')
</head>
@php
    $totalHolterNav = \App\Models\PemeriksaanHolter::count();
    $authUser = auth()->user();
    $userName = $authUser?->name ?? 'Unit Penunjang';
    $userEmail = $authUser?->email ?? 'RSPAD Gatot Soebroto';
    $nameParts = preg_split('/\s+/', trim($userName));
    $userInitials = count($nameParts) >= 2
        ? strtoupper(substr($nameParts[0], 0, 1) . substr(end($nameParts), 0, 1))
        : strtoupper(substr($userName, 0, 2));
    $logoutAction = \Illuminate\Support\Facades\Route::has('logout')
        ? route('logout')
        : url('/logout');
@endphp
<body class="h-screen overflow-hidden bg-slate-50 text-slate-800 antialiased selection:bg-medblue/15 selection:text-medblue">
    {{-- Form Logout Tersembunyi --}}
    <form id="logout-form" action="{{ $logoutAction }}" method="POST" class="hidden">
        @csrf
    </form>

    {{-- Page Transition Loader (Simpel: Bar Tipis + Spinner Polos) --}}
    <div id="page-loader-bar"></div>
    <div id="page-loader-overlay"
         class="fixed inset-0 z-[9998] bg-white/55 backdrop-blur-[1px] flex items-center justify-center">
        <span class="w-9 h-9 rounded-full border-[3px] border-slate-200 border-t-medblue animate-spin block"></span>
    </div>

    <div class="h-screen flex overflow-hidden relative">
        {{-- Backdrop Mobile --}}
        <div id="sidebar-backdrop"
             onclick="setMobileSidebar(false)"
             class="fixed inset-0 bg-slate-900/40 backdrop-blur-[1px] z-30 hidden lg:hidden transition-opacity"></div>

        {{-- Sidebar dengan Background sidebar-bg.avif Blur + Gradasi Hijau Tua ke Emerald/Forest Green --}}
        <aside id="sidebar"
               class="fixed lg:relative top-0 left-0 z-40 h-full w-64 shrink-0 overflow-hidden shadow-sm transform -translate-x-full lg:translate-x-0 transition-transform duration-300 ease-in-out bg-gradient-to-b from-[#0f2e22] via-[#14532d] to-[#1e5c40]">

            {{-- Inner tetap w-64 agar konten tidak melipat saat animasi tutup/buka --}}
            <div class="sidebar-inner relative w-64 h-full flex flex-col justify-between overflow-hidden">
                {{-- Layer 1: Background Image Blur (AVIF) --}}
                <img src="{{ asset('images/sidebar-bg.avif') }}"
                     alt=""
                     onerror="this.style.display='none'"
                     class="absolute inset-0 w-full h-full object-cover blur-[3px] scale-110 opacity-30 pointer-events-none select-none">

                {{-- Layer 2: Gradasi Hijau Tua ke Forest Green --}}
                <div class="absolute inset-0 bg-gradient-to-b from-[#0f2e22]/90 via-[#14532d]/85 to-[#1e5c40]/85 pointer-events-none"></div>

                {{-- Bagian Atas Sidebar --}}
                <div class="relative z-10 flex flex-col flex-1 min-h-0">
                    {{-- Header Sidebar: Logo PNG + RSPAD Gatot Soebroto --}}
                    <div class="h-16 px-4 bg-meddeep/95 backdrop-blur-md border-b border-white/10 flex items-center justify-between shrink-0">
                        <a href="{{ route('kardiologi.dashboard') }}" class="flex items-center gap-3 min-w-0">
                            <img src="{{ asset('images/logo.png') }}"
                                 alt="Logo RSPAD"
                                 class="h-10 w-auto max-w-[42px] object-contain shrink-0 drop-shadow-[0_1px_2px_rgba(0,0,0,0.45)]"
                                 onerror="this.classList.add('hidden'); this.nextElementSibling.classList.remove('hidden');">
                            <svg class="hidden w-7 h-7 text-white shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 12h3.5l2.2-6 3.6 12 2.4-6H21"/>
                            </svg>
                            <span class="font-bold text-[13px] text-white truncate tracking-tight">
                                RSPAD Gatot Soebroto
                            </span>
                        </a>

                        <button type="button"
                                onclick="setMobileSidebar(false)"
                                aria-label="Tutup Menu"
                                class="lg:hidden p-1.5 rounded-lg text-white/75 hover:text-white hover:bg-white/15 transition">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                            </svg>
                        </button>
                    </div>

                    {{-- Daftar Menu --}}
                    <nav class="p-3.5 space-y-1.5 flex-1 overflow-y-auto">
                        <p class="px-3 pt-2 pb-1 text-[10px] font-semibold uppercase tracking-widest text-white/60">
                            Menu Utama
                        </p>

                        {{-- Menu 1: Dashboard --}}
                        @php $isDashboard = request()->routeIs('kardiologi.dashboard'); @endphp
                        <a href="{{ route('kardiologi.dashboard') }}"
                           class="nav-item flex items-center gap-3 px-3.5 py-2.5 rounded-xl text-sm font-medium
                                  {{ $isDashboard
                                      ? 'nav-active bg-white text-slate-900 shadow-sm'
                                      : 'text-white/85 hover:bg-white/15 hover:text-white' }}">
                            <span class="nav-indicator"></span>
                            <span class="w-7 h-7 rounded-lg flex items-center justify-center shrink-0
                                         {{ $isDashboard ? 'bg-slate-100 text-medblue' : 'bg-white/15 text-white' }}">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 016 3.75h2.25A2.25 2.25 0 0110.5 6v2.25a2.25 2.25 0 01-2.25 2.25H6a2.25 2.25 0 01-2.25-2.25V6zM3.75 15.75A2.25 2.25 0 016 13.5h2.25a2.25 2.25 0 012.25 2.25V18a2.25 2.25 0 01-2.25 2.25H6A2.25 2.25 0 013.75 18v-2.25zM13.5 6a2.25 2.25 0 012.25-2.25H18A2.25 2.25 0 0120.25 6v2.25A2.25 2.25 0 0118 10.5h-2.25a2.25 2.25 0 01-2.25-2.25V6zM13.5 15.75a2.25 2.25 0 012.25-2.25H18a2.25 2.25 0 012.25 2.25V18A2.25 2.25 0 0118 20.25h-2.25A2.25 2.25 0 0113.5 18v-2.25z"/>
                                </svg>
                            </span>
                            <span class="truncate">Dashboard</span>
                        </a>

                        <p class="px-3 pt-4 pb-1 text-[10px] font-semibold uppercase tracking-widest text-white/60">
                            Pemeriksaan
                        </p>

                        {{-- Menu 2: Holter ECG (Badge hanya muncul saat hover) --}}
                        @php $isHolter = request()->routeIs('kardiologi.holter.*'); @endphp
                        <a href="{{ route('kardiologi.holter.index') }}"
                           class="group nav-item flex items-center justify-between gap-2 px-3.5 py-2.5 rounded-xl text-sm font-medium
                                  {{ $isHolter
                                      ? 'nav-active bg-white text-slate-900 shadow-sm'
                                      : 'text-white/85 hover:bg-white/15 hover:text-white' }}">
                            <span class="nav-indicator"></span>
                            <span class="flex items-center gap-3 min-w-0">
                                <span class="w-7 h-7 rounded-lg flex items-center justify-center shrink-0
                                             {{ $isHolter ? 'bg-slate-100 text-medblue' : 'bg-white/15 text-white' }}">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 12h3.5l2.2-6 3.6 12 2.4-6H21"/>
                                    </svg>
                                </span>
                                <span class="truncate">Holter ECG</span>
                            </span>

                            <span class="text-[11px] font-semibold px-2 py-0.5 rounded-md shrink-0 opacity-0 translate-x-1 group-hover:opacity-100 group-hover:translate-x-0 transition-all duration-200 pointer-events-none
                                         {{ $isHolter
                                             ? 'bg-slate-100 text-slate-800 border border-slate-200'
                                             : 'bg-white text-slate-900' }}">
                                {{ $totalHolterNav }}
                            </span>
                        </a>

                        {{-- Menu 3: Statistik Data --}}
                        @php $isStatistik = request()->routeIs('kardiologi.statistik'); @endphp
                        <a href="{{ route('kardiologi.statistik') }}"
                           class="nav-item flex items-center gap-3 px-3.5 py-2.5 rounded-xl text-sm font-medium
                                  {{ $isStatistik
                                      ? 'nav-active bg-white text-slate-900 shadow-sm'
                                      : 'text-white/85 hover:bg-white/15 hover:text-white' }}">
                            <span class="nav-indicator"></span>
                            <span class="w-7 h-7 rounded-lg flex items-center justify-center shrink-0
                                         {{ $isStatistik ? 'bg-slate-100 text-medblue' : 'bg-white/15 text-white' }}">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z"/>
                                </svg>
                            </span>
                            <span class="truncate">Statistik Data</span>
                        </a>
                    </nav>
                </div>

                {{-- Footer Profil Sidebar: Nama User Login + Tombol Logout --}}
                <div class="relative z-10 p-3 border-t border-white/10 bg-meddeep/95 backdrop-blur-md shrink-0">
                    <div class="flex items-center justify-between gap-2.5">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <div class="w-9 h-9 rounded-xl bg-white text-medblue flex items-center justify-center font-bold text-xs shrink-0 shadow-sm">
                                {{ $userInitials }}
                            </div>
                            <div class="min-w-0 leading-tight">
                                <div class="text-xs font-semibold text-white truncate" title="{{ $userName }}">
                                    {{ $userName }}
                                </div>
                                <div class="text-[11px] text-emerald-200/80 truncate" title="{{ $userEmail }}">
                                    {{ $userEmail }}
                                </div>
                            </div>
                        </div>

                        <button type="button"
                                onclick="konfirmasiLogout()"
                                title="Keluar dari Sistem"
                                aria-label="Keluar dari Sistem"
                                class="p-2 rounded-xl bg-white/10 hover:bg-red-500/90 text-white/80 hover:text-white transition shrink-0">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15m3 0l3-3m0 0l-3-3m3 3H9"/>
                            </svg>
                        </button>
                    </div>
                </div>
            </div>
        </aside>

        {{-- Pulihkan status sidebar desktop sebelum render penuh agar tidak berkedip --}}
        <script>
            (function () {
                if (window.innerWidth >= 1024 && localStorage.getItem('sidebar_collapsed') === '1') {
                    const sb = document.getElementById('sidebar');
                    if (sb) {
                        sb.classList.add('no-transition', 'desktop-collapsed');
                        requestAnimationFrame(() => sb.classList.remove('no-transition'));
                    }
                }
            })();
        </script>

        {{-- Kolom Kanan: Header Fixed, Main Fleksibel, Footer Fixed --}}
        <div class="flex-1 flex flex-col min-w-0 h-full overflow-hidden">
            {{-- Top Navbar --}}
            <header class="h-16 bg-white border-b border-slate-200/80 shadow-sm px-4 sm:px-6 flex items-center justify-between gap-4 shrink-0 z-20">
                <div class="flex items-center gap-3 min-w-0">
                    {{-- Tombol Tutup / Buka Sidebar (Desktop & Mobile) --}}
                    <button type="button"
                            id="sidebar-toggle-btn"
                            onclick="toggleSidebar()"
                            title="Tutup / Buka Sidebar"
                            aria-label="Tutup atau Buka Sidebar"
                            class="p-2 rounded-lg border border-slate-200 bg-white text-slate-600 hover:bg-slate-100 hover:text-medblue hover:border-slate-300 transition shrink-0">
                        <svg id="sidebar-toggle-icon" class="w-4 h-4 transition-transform duration-300" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5"/>
                        </svg>
                    </button>

                    <h1 class="text-sm sm:text-base font-semibold text-slate-900 truncate">
                        @yield('page-title', 'Dashboard')
                    </h1>
                </div>

                {{-- Tombol Tools Split Modern --}}
                <div class="relative shrink-0" id="tools-dropdown-wrapper">
                    <button type="button"
                            id="tools-dropdown-btn"
                            onclick="toggleToolsDropdown()"
                            aria-expanded="false"
                            class="group inline-flex items-center rounded-lg bg-white hover:bg-medblue text-slate-800 hover:text-white border border-slate-200 hover:border-medblue shadow-sm transition-all duration-200 overflow-hidden">
                        <span class="tools-divider flex items-center justify-center px-2.5 py-2 border-r border-slate-200 group-hover:border-white/25 transition-colors">
                            <svg class="tools-icon w-4 h-4 text-medblue group-hover:text-white transition-colors" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 016 3.75h2.25A2.25 2.25 0 0110.5 6v2.25a2.25 2.25 0 01-2.25 2.25H6a2.25 2.25 0 01-2.25-2.25V6zM3.75 15.75A2.25 2.25 0 016 13.5h2.25a2.25 2.25 0 012.25 2.25V18a2.25 2.25 0 01-2.25 2.25H6A2.25 2.25 0 013.75 18v-2.25zM13.5 6a2.25 2.25 0 012.25-2.25H18A2.25 2.25 0 0120.25 6v2.25A2.25 2.25 0 0118 10.5h-2.25a2.25 2.25 0 01-2.25-2.25V6zM13.5 15.75a2.25 2.25 0 012.25-2.25H18a2.25 2.25 0 012.25 2.25V18A2.25 2.25 0 0118 20.25h-2.25A2.25 2.25 0 0113.5 18v-2.25z"/>
                            </svg>
                        </span>
                        <span class="px-3 py-1.5 text-xs sm:text-sm font-medium flex items-center gap-1.5">
                            <span>Tools</span>
                            <svg id="tools-chevron" class="w-3.5 h-3.5 text-slate-400 group-hover:text-white/90 transition-transform duration-200" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5"/>
                            </svg>
                        </span>
                    </button>

                    {{-- Panel Dropdown Tools Simpel --}}
                    <div id="tools-dropdown-menu"
                        class="absolute right-0 mt-2 w-72 bg-white rounded-2xl border border-slate-200 shadow-lg shadow-slate-900/10 overflow-hidden z-30 origin-top-right">

                        {{-- Bagian Jam WIB dengan Background Gambar Blur --}}
                        <div class="relative px-4 py-4 bg-gradient-to-br from-[#0f2e22] via-[#14532d] to-[#1e5c40] text-white overflow-hidden">
                            <img src="{{ asset('images/sidebar-bg.avif') }}"
                                alt=""
                                onerror="this.style.display='none'"
                                class="absolute inset-0 w-full h-full object-cover blur-[2px] scale-110 opacity-40 pointer-events-none select-none">
                            <div class="absolute inset-0 bg-gradient-to-br from-[#0f2e22]/85 via-[#14532d]/80 to-[#1e5c40]/80 pointer-events-none"></div>

                            <div class="relative z-10">
                                <div class="flex items-center justify-between text-[11px] text-emerald-100/90">
                                    <span class="font-medium uppercase tracking-wider">Waktu Lokal</span>
                                    <span class="px-2 py-0.5 rounded bg-white/15 border border-white/25 text-white font-semibold text-[10px] backdrop-blur-sm">
                                        WIB
                                    </span>
                                </div>
                                <div id="jam-wib-waktu" class="text-2xl font-bold text-white tabular-nums tracking-tight mt-1.5 drop-shadow-[0_1px_2px_rgba(0,0,0,0.25)]">
                                    --:--:--
                                </div>
                                <div id="jam-wib-tanggal" class="text-xs text-emerald-100/90 mt-0.5">
                                    Memuat tanggal...
                                </div>
                            </div>
                        </div>

                        {{-- Utilitas: Layar Penuh & Muat Ulang --}}
                        <div class="p-2.5 bg-white grid grid-cols-2 gap-2">
                            <button type="button"
                                    onclick="toggleFullscreen()"
                                    class="flex items-center justify-center gap-1.5 px-3 py-2.5 rounded-xl bg-slate-50 hover:bg-medblue/10 border border-slate-200/80 hover:border-medblue/30 text-slate-700 hover:text-medblue text-xs font-medium transition">
                                <svg class="w-3.5 h-3.5 text-medblue shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3.75v4.5m0-4.5h4.5m-4.5 0L9 9M3.75 20.25v-4.5m0 4.5h4.5m-4.5 0L9 15M20.25 3.75h-4.5m4.5 0v4.5m0-4.5L15 9m5.25 11.25h-4.5m4.5 0v-4.5m0 4.5L15 15"/>
                                </svg>
                                <span id="fullscreen-label" class="truncate">Layar Penuh</span>
                            </button>

                            <button type="button"
                                    onclick="reloadDenganAnimasi()"
                                    class="flex items-center justify-center gap-1.5 px-3 py-2.5 rounded-xl bg-slate-50 hover:bg-medblue/10 border border-slate-200/80 hover:border-medblue/30 text-slate-700 hover:text-medblue text-xs font-medium transition">
                                <svg class="w-3.5 h-3.5 text-medblue shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0l3.181 3.183a8.25 8.25 0 0013.803-3.7M4.031 9.865a8.25 8.25 0 0113.803-3.7l3.181 3.182m0-4.991v4.99"/>
                                </svg>
                                <span class="truncate">Muat Ulang</span>
                            </button>
                        </div>
                    </div>

                </div>
            </header>

            {{-- Area Konten Utama --}}
            <main class="flex-1 min-h-0 overflow-y-auto p-4 sm:p-6 page-enter">
                @yield('content')
            </main>

            {{-- Footer Fixed di Bawah --}}
            <footer class="bg-white border-t border-slate-200/80 px-4 sm:px-6 py-3 shrink-0 z-10">
                <div class="max-w-7xl mx-auto flex flex-col sm:flex-row items-center justify-between gap-2 text-xs text-slate-500">
                    <div>
                        &copy; {{ date('Y') }} <span class="font-semibold text-slate-800">RSPAD Gatot Soebroto</span>. Hak cipta dilindungi.
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="px-2.5 py-0.5 rounded-md bg-slate-100 border border-slate-200 text-slate-800 font-medium text-[11px]">
                            Sistem Pemeriksaan Penunjang
                        </span>
                        <span class="text-slate-300">|</span>
                        <span class="font-medium text-slate-600">v1.0</span>
                    </div>
                </div>
            </footer>
        </div>
    </div>

    <script>
        /* --- Sidebar Toggle (Desktop Smooth Collapse & Mobile Drawer) --- */
        function setMobileSidebar(show) {
            const sidebar = document.getElementById('sidebar');
            const backdrop = document.getElementById('sidebar-backdrop');
            if (!sidebar || !backdrop) return;

            if (show) {
                sidebar.classList.remove('-translate-x-full');
                backdrop.classList.remove('hidden');
            } else {
                sidebar.classList.add('-translate-x-full');
                backdrop.classList.add('hidden');
            }
        }

        function toggleSidebar() {
            const sidebar = document.getElementById('sidebar');
            if (!sidebar) return;

            if (window.innerWidth >= 1024) {
                const isCollapsed = sidebar.classList.toggle('desktop-collapsed');
                localStorage.setItem('sidebar_collapsed', isCollapsed ? '1' : '0');
            } else {
                const isClosed = sidebar.classList.contains('-translate-x-full');
                setMobileSidebar(isClosed);
            }
        }

        window.addEventListener('resize', function () {
            if (window.innerWidth >= 1024) {
                const backdrop = document.getElementById('sidebar-backdrop');
                if (backdrop) backdrop.classList.add('hidden');
            }
        });

        /* --- Dropdown Tools --- */
        function toggleToolsDropdown(forceState = null) {
            const menu = document.getElementById('tools-dropdown-menu');
            const btn = document.getElementById('tools-dropdown-btn');
            const chevron = document.getElementById('tools-chevron');
            const isOpen = menu.classList.contains('open');
            const shouldOpen = forceState !== null ? forceState : !isOpen;

            if (shouldOpen) {
                menu.classList.add('open');
                btn.classList.add('is-open');
                btn.setAttribute('aria-expanded', 'true');
                chevron.classList.add('rotate-180');
            } else {
                menu.classList.remove('open');
                btn.classList.remove('is-open');
                btn.setAttribute('aria-expanded', 'false');
                chevron.classList.remove('rotate-180');
            }
        }

        document.addEventListener('click', function (e) {
            const wrapper = document.getElementById('tools-dropdown-wrapper');
            if (wrapper && !wrapper.contains(e.target)) {
                toggleToolsDropdown(false);
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') toggleToolsDropdown(false);
        });

        function syncFullscreenLabel() {
            const label = document.getElementById('fullscreen-label');
            if (!label) return;
            label.textContent = document.fullscreenElement ? 'Keluar Penuh' : 'Layar Penuh';
        }

        function toggleFullscreen() {
            if (!document.fullscreenElement) {
                document.documentElement.requestFullscreen?.();
            } else {
                document.exitFullscreen?.();
            }
            toggleToolsDropdown(false);
        }
        document.addEventListener('fullscreenchange', syncFullscreenLabel);

        /* --- Konfirmasi Logout --- */
        function konfirmasiLogout() {
            toggleToolsDropdown(false);
            rspadAlert({
                illustration: 'logout',
                tag: 'Konfirmasi Sesi',
                title: 'Keluar dari Sistem?',
                text: 'Sesi Anda akan diakhiri dan Anda perlu masuk kembali untuk mengakses aplikasi.',
                tone: 'danger',
                showCancelButton: true,
                confirmText: 'Ya, Keluar',
                cancelText: 'Batal',
            }).then((result) => {
                if (result.isConfirmed) {
                    showPageLoader();
                    document.getElementById('logout-form')?.submit();
                }
            });
        }


        /* --- Jam WIB Realtime --- */
        function updateJamWib() {
            const now = new Date();
            const waktu = new Intl.DateTimeFormat('id-ID', {
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                timeZone: 'Asia/Jakarta'
            }).format(now).replace(/\./g, ':');

            const tanggal = new Intl.DateTimeFormat('id-ID', {
                weekday: 'long',
                day: '2-digit',
                month: 'long',
                year: 'numeric',
                timeZone: 'Asia/Jakarta'
            }).format(now);

            const elWaktu = document.getElementById('jam-wib-waktu');
            const elTanggal = document.getElementById('jam-wib-tanggal');
            if (elWaktu) elWaktu.textContent = waktu;
            if (elTanggal) elTanggal.textContent = tanggal;
        }
        updateJamWib();
        setInterval(updateJamWib, 1000);

        /* --- Loader Perpindahan Halaman (Simpel) --- */
        const loaderBar = document.getElementById('page-loader-bar');
        const loaderOverlay = document.getElementById('page-loader-overlay');
        let loaderTimer = null;

        function showPageLoader() {
            if (!loaderBar || !loaderOverlay) return;
            loaderBar.classList.add('active');
            loaderBar.style.width = '40%';
            clearTimeout(loaderTimer);
            loaderTimer = setTimeout(() => {
                loaderBar.style.width = '85%';
            }, 140);
            loaderOverlay.classList.add('active');
        }

        function hidePageLoader() {
            if (!loaderBar || !loaderOverlay) return;
            clearTimeout(loaderTimer);
            loaderBar.style.width = '100%';
            setTimeout(() => {
                loaderBar.classList.remove('active');
                loaderBar.style.width = '0%';
                loaderOverlay.classList.remove('active');
            }, 120);
        }

        function reloadDenganAnimasi() {
            toggleToolsDropdown(false);
            showPageLoader();
            window.location.reload();
        }

        document.addEventListener('click', function (e) {
            const link = e.target.closest('a[href]');
            if (!link) return;

            const href = link.getAttribute('href');
            if (
                !href ||
                href.startsWith('#') ||
                href.startsWith('javascript:') ||
                link.target === '_blank' ||
                link.hasAttribute('download') ||
                e.metaKey || e.ctrlKey || e.shiftKey || e.altKey
            ) {
                return;
            }

            if (link.origin === window.location.origin && link.href !== window.location.href) {
                showPageLoader();
            }
        });

        document.addEventListener('submit', function (e) {
            if (e.defaultPrevented) return;
            if (e.target.classList.contains('form-hapus')) return;
            showPageLoader();
        });

        window.addEventListener('pageshow', hidePageLoader);
    </script>

    @php
        $pesanSuccess = session('login_success') ?? session('success');
        $isLoginAlert = session()->has('login_success')
            || ($pesanSuccess && \Illuminate\Support\Str::contains(strtolower($pesanSuccess), ['login', 'masuk', 'selamat datang', 'autentikasi']));
    @endphp

    @if($pesanSuccess && $isLoginAlert)
        <script>
            rspadAlert({
                illustration: 'auth',
                tag: 'Autentikasi Berhasil',
                title: 'Selamat Datang',
                text: @json($pesanSuccess),
                confirmText: 'Mulai Bekerja',
                timer: 2800,
                timerProgressBar: true,
            });
        </script>
    @elseif($pesanSuccess)
        <script>
            rspadAlert({
                illustration: 'notify',
                tag: 'Berhasil',
                title: 'Proses Berhasil',
                text: @json($pesanSuccess),
                showConfirmButton: false,
                timer: 2400,
                timerProgressBar: true,
            });
        </script>
    @endif

    @if(session('error'))
        <script>
            rspadAlert({
                illustration: 'action',
                tag: 'Terjadi Kesalahan',
                title: 'Proses Gagal',
                text: @json(session('error')),
                tone: 'danger',
                confirmTone: 'blue',
                confirmText: 'Mengerti',
            });
        </script>
    @endif

    @stack('scripts')
</body>
</html>
