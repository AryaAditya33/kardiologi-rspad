<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Masuk - RSPAD Gatot Soebroto</title>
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
        body, input, button {
            font-family: 'Poppins', sans-serif;
        }

        /* Google-style Outlined Floating Label dengan Ikon Kiri */
        .g-field {
            position: relative;
        }
        .g-icon {
            position: absolute;
            left: 0.95rem;
            top: 50%;
            transform: translateY(-50%);
            color: #94a3b8;
            pointer-events: none;
            transition: color 160ms ease;
        }
        .g-field:focus-within .g-icon {
            color: #1e5c40;
        }
        .g-field.has-error .g-icon {
            color: #dc2626;
        }
        .g-input {
            width: 100%;
            padding: 0.82rem 1rem 0.82rem 2.75rem;
            font-size: 0.875rem;
            line-height: 1.4;
            color: #0f172a;
            background-color: #ffffff;
            border: 1.5px solid #cbd5e1;
            border-radius: 0.8rem;
            outline: none;
            transition: border-color 160ms ease, box-shadow 160ms ease;
        }
        .g-input:hover {
            border-color: #94a3b8;
        }
        .g-input:focus {
            border-color: #1e5c40;
            box-shadow: 0 0 0 3px rgba(30, 92, 64, 0.14);
        }
        .g-input::placeholder {
            color: #94a3b8;
            transition: opacity 140ms ease;
        }
        .g-input:not(:focus)::placeholder {
            opacity: 0;
        }
        .g-label {
            position: absolute;
            left: 2.45rem;
            top: 50%;
            transform: translateY(-50%);
            padding: 0 0.35rem;
            font-size: 0.84rem;
            color: #64748b;
            background-color: #ffffff;
            pointer-events: none;
            transition: top 150ms ease, left 150ms ease, transform 150ms ease, font-size 150ms ease, color 150ms ease;
            line-height: 1.15;
        }
        .g-input:focus + .g-label,
        .g-input:not(:placeholder-shown) + .g-label,
        .g-input:-webkit-autofill + .g-label {
            top: 0;
            left: 0.8rem;
            transform: translateY(-50%);
            font-size: 0.72rem;
            font-weight: 500;
            color: #475569;
        }
        .g-input:focus + .g-label {
            color: #1e5c40;
        }

        /* State Validasi Error */
        .g-input.is-invalid {
            border-color: #dc2626;
        }
        .g-input.is-invalid:hover {
            border-color: #b91c1c;
        }
        .g-input.is-invalid:focus {
            border-color: #dc2626;
            box-shadow: 0 0 0 3px rgba(220, 38, 38, 0.12);
        }
        .g-input.is-invalid + .g-label,
        .g-input.is-invalid:focus + .g-label {
            color: #dc2626;
        }

        /* Animasi masuk & shake validasi */
        @keyframes fadeUp {
            from { opacity: 0; transform: translateY(10px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        .login-enter {
            animation: fadeUp 300ms ease-out both;
        }

        @keyframes shakeX {
            0%, 100% { transform: translateX(0); }
            20%, 60% { transform: translateX(-5px); }
            40%, 80% { transform: translateX(5px); }
        }
        .shake {
            animation: shakeX 300ms ease-in-out;
        }

        /* Custom SweetAlert2 Modern */
        .swal2-backdrop-show {
            backdrop-filter: blur(4px);
        }
        .swal-rspad-popup {
            border-radius: 1.125rem !important;
            padding: 1.5rem !important;
            box-shadow: 0 20px 40px -15px rgba(15, 46, 34, 0.22) !important;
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
    </style>
</head>
<body class="min-h-screen relative text-slate-800 antialiased flex items-center justify-center p-4 sm:p-6 overflow-x-hidden">

    {{-- Background Halaman Fullscreen: Gradasi Hijau Tua ke Forest Green --}}
    <div class="fixed inset-0 -z-10 bg-[#0f2e22] overflow-hidden">
        <img src="{{ asset('images/sidebar-bg.avif') }}"
             alt=""
             onerror="this.style.display='none'"
             class="w-full h-full object-cover blur-[6px] scale-110 opacity-45 pointer-events-none select-none">
        <div class="absolute inset-0 bg-gradient-to-br from-[#0f2e22]/85 via-[#14532d]/75 to-[#1e5c40]/80 pointer-events-none"></div>
    </div>

    {{-- Card Login Satu Kolom Lega --}}
    <div id="login-card"
         class="login-enter w-full max-w-[460px] bg-white rounded-2xl border border-white/70 shadow-2xl shadow-[#0f2e22]/30 overflow-hidden">

        {{-- Header Card: Hijau Emerald Lembut + BG Tipis yang Fade Mulus ke Putih --}}
        <header class="relative px-7 sm:px-9 pt-7 pb-10 bg-white overflow-hidden">
            {{-- Layer 1: Background Image Blur Tipis --}}
            <img src="{{ asset('images/bg-login.jpg') }}"
                 alt=""
                 onerror="this.style.display='none'"
                 class="absolute inset-0 w-full h-full object-cover blur-[1.5px] scale-105 opacity-35 pointer-events-none select-none">

            {{-- Layer 2: Tint Hijau Forest/Emerald yang Melarut Halus ke Putih --}}
            <div class="absolute inset-0 bg-gradient-to-b from-[#14532d]/45 via-[#1e5c40]/20 to-white pointer-events-none"></div>

            {{-- Layer 3: Penguat Fade Bawah agar Benar-Benar Menyatu dengan Card Putih --}}
            <div class="absolute inset-x-0 bottom-0 h-14 bg-gradient-to-t from-white via-white/85 to-transparent pointer-events-none"></div>

            {{-- Konten 2 Logo --}}
            <div class="relative z-10 flex items-center justify-center gap-6">
                <img src="{{ asset('images/logo.png') }}"
                     alt="Logo RSPAD Gatot Soebroto"
                     class="h-12 sm:h-[54px] w-auto max-w-[62px] object-contain shrink-0 select-none drop-shadow-[0_2px_6px_rgba(15,46,34,0.18)]"
                     onerror="this.classList.add('hidden'); this.nextElementSibling.classList.remove('hidden');">
                <svg class="hidden w-10 h-10 text-medblue shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 12h3.5l2.2-6 3.6 12 2.4-6H21"/>
                </svg>

                <span class="h-10 w-px bg-medblue/25 shrink-0" aria-hidden="true"></span>

                <img src="{{ asset('images/logo-tni.png') }}"
                     alt="Logo TNI"
                     class="h-12 sm:h-[54px] w-auto max-w-[62px] object-contain shrink-0 select-none drop-shadow-[0_2px_6px_rgba(15,46,34,0.18)]"
                     onerror="this.style.display='none'">
            </div>
        </header>

        {{-- Body Form Login --}}
        <main class="px-7 sm:px-9 pt-1 pb-7 sm:pb-8 bg-white">
            {{-- Judul Form --}}
            <div class="text-center mb-7">
                <h1 class="text-xl font-bold text-slate-900 tracking-tight">Selamat Datang</h1>
                <p class="text-xs sm:text-[13px] text-slate-500 mt-1.5 leading-relaxed">
                    Sistem Pemeriksaan Penunjang RSPAD Gatot Soebroto.
                </p>
            </div>

            {{-- Alert Error Umum dari Server --}}
            @if (session('error') || ($errors->any() && !$errors->has('email') && !$errors->has('password')))
                <div role="alert"
                     class="mb-5 px-4 py-3 rounded-xl bg-red-50 border border-red-200 text-xs text-red-700 flex items-start gap-2.5">
                    <svg class="w-4 h-4 text-red-600 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/>
                    </svg>
                    <span>{{ session('error') ?? $errors->first() }}</span>
                </div>
            @endif

            <form id="login-form" action="{{ route('login.post') }}" method="POST" novalidate class="space-y-5">
                @csrf

                {{-- Input Email --}}
                <div>
                    <div id="email-field" class="g-field {{ $errors->has('email') ? 'has-error' : '' }}">
                        <span class="g-icon">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 01-2.25 2.25h-15a2.25 2.25 0 01-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25m19.5 0v.243a2.25 2.25 0 01-1.07 1.916l-7.5 4.615a2.25 2.25 0 01-2.36 0L3.32 8.91a2.25 2.25 0 01-1.07-1.916V6.75"/>
                            </svg>
                        </span>
                        <input type="email"
                               id="email"
                               name="email"
                               value="{{ old('email') }}"
                               required
                               autofocus
                               autocomplete="email"
                               aria-describedby="email-error"
                               aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}"
                               placeholder="admin@rspad.id"
                               class="g-input @error('email') is-invalid @enderror">
                        <label for="email" class="g-label">Alamat Email</label>
                    </div>
                    <p id="email-error"
                       role="alert"
                       class="mt-1.5 text-[11px] text-red-600 flex items-center gap-1.5 {{ $errors->has('email') ? '' : 'hidden' }}">
                        <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/>
                        </svg>
                        <span id="email-error-text">{{ $errors->first('email') }}</span>
                    </p>
                </div>

                {{-- Input Kata Sandi --}}
                <div>
                    <div id="password-field" class="g-field {{ $errors->has('password') ? 'has-error' : '' }}">
                        <span class="g-icon">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z"/>
                            </svg>
                        </span>
                        <input type="password"
                               id="password"
                               name="password"
                               required
                               autocomplete="current-password"
                               aria-describedby="password-error"
                               aria-invalid="{{ $errors->has('password') ? 'true' : 'false' }}"
                               placeholder="Masukkan kata sandi"
                               class="g-input pr-11 @error('password') is-invalid @enderror">
                        <label for="password" class="g-label">Kata Sandi</label>

                        <button type="button"
                                id="toggle-password"
                                aria-label="Tampilkan atau sembunyikan kata sandi"
                                class="absolute right-3.5 top-1/2 -translate-y-1/2 p-1 text-slate-400 hover:text-medblue transition">
                            <svg id="eye-open" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M2.036 12.322a1.012 1.012 0 010-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178z"/>
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                            </svg>
                            <svg id="eye-closed" class="w-4 h-4 hidden" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.223A10.477 10.477 0 001.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.45 10.45 0 0112 4.5c4.756 0 8.773 3.162 10.065 7.498a10.523 10.523 0 01-4.293 5.774M6.228 6.228L3 3m3.228 3.228l3.65 3.65m7.894 7.894L21 21m-3.228-3.228l-3.65-3.65m0 0a3 3 0 10-4.243-4.243m4.242 4.242L9.88 9.88"/>
                            </svg>
                        </button>
                    </div>

                    {{-- Pesan Error Kata Sandi --}}
                    <p id="password-error"
                       role="alert"
                       class="mt-1.5 text-[11px] text-red-600 flex items-center gap-1.5 {{ $errors->has('password') ? '' : 'hidden' }}">
                        <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/>
                        </svg>
                        <span id="password-error-text">{{ $errors->first('password') }}</span>
                    </p>

                    {{-- Indikator Caps Lock --}}
                    <p id="capslock-warning"
                       class="hidden mt-1.5 text-[11px] text-amber-700 flex items-center gap-1.5">
                        <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/>
                        </svg>
                        <span>Caps Lock sedang aktif.</span>
                    </p>
                </div>

                {{-- Ingat Saya --}}
                <div class="flex items-center justify-between text-xs pt-0.5">
                    <label class="inline-flex items-center gap-2.5 text-slate-600 cursor-pointer select-none">
                        <input type="checkbox"
                               name="remember"
                               value="1"
                               @checked(old('remember'))
                               class="w-4 h-4 rounded border-slate-300 accent-medblue text-medblue focus:ring-medblue/30">
                        <span>Ingat sesi saya</span>
                    </label>
                </div>

                {{-- Tombol Masuk --}}
                <div class="pt-1">
                    <button type="submit"
                            id="btn-submit"
                            class="w-full py-3 px-4 rounded-xl bg-gradient-to-r from-[#0f2e22] via-[#14532d] to-[#1e5c40] hover:from-[#0b2319] hover:via-[#114224] hover:to-[#184c35] text-white text-sm font-semibold shadow-sm shadow-[#0f2e22]/25 transition flex items-center justify-center gap-2 disabled:opacity-75 disabled:cursor-not-allowed">
                        <span id="btn-spinner" class="hidden w-4 h-4 rounded-full border-2 border-white/40 border-t-white animate-spin"></span>
                        <span id="btn-text">LOGIN</span>
                        <svg id="btn-icon" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15m3 0l3-3m0 0l-3-3m3 3H9"/>
                        </svg>
                    </button>
                </div>
            </form>
        </main>

        {{-- Footer Card: Fade Halus dari Putih ke Hijau Emerald Lembut --}}
        <footer class="px-7 sm:px-9 pt-4 pb-5 bg-gradient-to-b from-white via-emerald-50/75 to-[#d6ede1] flex items-center justify-center gap-1.5 text-[11px] text-slate-500">
            <span>&copy; {{ date('Y') }} <span class="font-semibold text-mednavy">RSPAD Gatot Soebroto</span></span>
        </footer>
    </div>

    <script>
        const MIN_PASSWORD_LENGTH = 6;
        const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

        const loginCard = document.getElementById('login-card');
        const loginForm = document.getElementById('login-form');
        const emailInput = document.getElementById('email');
        const pwdInput = document.getElementById('password');
        const toggleBtn = document.getElementById('toggle-password');
        const eyeOpen = document.getElementById('eye-open');
        const eyeClosed = document.getElementById('eye-closed');
        const capsWarning = document.getElementById('capslock-warning');

        function setFieldError(input, fieldId, errorBoxId, errorTextId, message) {
            const field = document.getElementById(fieldId);
            const box = document.getElementById(errorBoxId);
            const text = document.getElementById(errorTextId);
            if (!input || !box || !text) return;

            if (message) {
                input.classList.add('is-invalid');
                input.setAttribute('aria-invalid', 'true');
                field?.classList.add('has-error');
                text.textContent = message;
                box.classList.remove('hidden');
            } else {
                input.classList.remove('is-invalid');
                input.setAttribute('aria-invalid', 'false');
                field?.classList.remove('has-error');
                text.textContent = '';
                box.classList.add('hidden');
            }
        }

        function validateEmail(trimValue = false) {
            const raw = emailInput.value;
            const value = raw.trim();
            if (trimValue && raw !== value) {
                emailInput.value = value;
            }

            if (!value) {
                setFieldError(emailInput, 'email-field', 'email-error', 'email-error-text', 'Alamat email wajib diisi.');
                return false;
            }
            if (!emailRegex.test(value)) {
                setFieldError(emailInput, 'email-field', 'email-error', 'email-error-text', 'Format alamat email tidak valid.');
                return false;
            }

            setFieldError(emailInput, 'email-field', 'email-error', 'email-error-text', '');
            return true;
        }

        function validatePassword() {
            const value = pwdInput.value;

            if (!value) {
                setFieldError(pwdInput, 'password-field', 'password-error', 'password-error-text', 'Kata sandi wajib diisi.');
                return false;
            }
            if (value.length < MIN_PASSWORD_LENGTH) {
                setFieldError(
                    pwdInput,
                    'password-field',
                    'password-error',
                    'password-error-text',
                    `Kata sandi minimal ${MIN_PASSWORD_LENGTH} karakter.`
                );
                return false;
            }

            setFieldError(pwdInput, 'password-field', 'password-error', 'password-error-text', '');
            return true;
        }

        // Validasi saat blur & bersihkan real-time saat mengetik ulang
        emailInput?.addEventListener('blur', () => {
            if (emailInput.value.trim() !== '' || emailInput.classList.contains('is-invalid')) {
                validateEmail(true);
            }
        });
        emailInput?.addEventListener('input', () => {
            if (emailInput.classList.contains('is-invalid')) {
                validateEmail(false);
            }
        });

        pwdInput?.addEventListener('blur', () => {
            if (pwdInput.value !== '' || pwdInput.classList.contains('is-invalid')) {
                validatePassword();
            }
        });
        pwdInput?.addEventListener('input', () => {
            if (pwdInput.classList.contains('is-invalid')) {
                validatePassword();
            }
        });

        // Deteksi Caps Lock pada kolom kata sandi
        function checkCapsLock(e) {
            if (!capsWarning || typeof e.getModifierState !== 'function') return;
            const isCaps = e.getModifierState('CapsLock');
            capsWarning.classList.toggle('hidden', !isCaps);
        }
        pwdInput?.addEventListener('keydown', checkCapsLock);
        pwdInput?.addEventListener('keyup', checkCapsLock);
        pwdInput?.addEventListener('blur', () => capsWarning?.classList.add('hidden'));

        // Toggle Show / Hide Password
        toggleBtn?.addEventListener('click', function () {
            const isHidden = pwdInput.type === 'password';
            pwdInput.type = isHidden ? 'text' : 'password';
            eyeOpen.classList.toggle('hidden', isHidden);
            eyeClosed.classList.toggle('hidden', !isHidden);
            pwdInput.focus();
        });

        // Validasi penuh sebelum submit + spinner saat valid
        loginForm?.addEventListener('submit', function (e) {
            const isEmailValid = validateEmail(true);
            const isPwdValid = validatePassword();

            if (!isEmailValid || !isPwdValid) {
                e.preventDefault();

                if (loginCard) {
                    loginCard.classList.remove('shake');
                    void loginCard.offsetWidth;
                    loginCard.classList.add('shake');
                }

                if (!isEmailValid) {
                    emailInput.focus();
                } else {
                    pwdInput.focus();
                }
                return;
            }

            const btn = document.getElementById('btn-submit');
            const spinner = document.getElementById('btn-spinner');
            const icon = document.getElementById('btn-icon');
            const text = document.getElementById('btn-text');
            if (btn) btn.disabled = true;
            if (spinner) spinner.classList.remove('hidden');
            if (icon) icon.classList.add('hidden');
            if (text) text.textContent = 'Memproses...';
        });
    </script>

    @if(session('success'))
        <script>
            rspadAlert({
                illustration: 'auth',
                tag: 'Informasi Sesi',
                title: 'Berhasil',
                text: @json(session('success')),
                confirmText: 'Lanjutkan',
                timer: 2600,
                timerProgressBar: true,
            });
        </script>
    @elseif(session('error') || $errors->any())
        <script>
            rspadAlert({
                illustration: 'action',
                tag: 'Autentikasi Gagal',
                title: 'Login Gagal',
                text: @json(session('error') ?? $errors->first()),
                tone: 'danger',
                confirmTone: 'blue',
                confirmText: 'Coba Lagi',
            });
        </script>
    @endif
</body>
</html>
