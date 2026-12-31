/**
 * Unified RSPAD Gatot Soebroto Alert Modal (SweetAlert2)
 * Standar ekosistem: Logo RSPAD + Logo TNI berdampingan di header,
 * ilustrasi bersih tanpa dekorasi berlebihan, tipografi rapi & elegan.
 */
(function () {
    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    const ILLUSTRATIONS = {
        auth: 'undraw_authentication_1evl.svg',
        logout: 'undraw_log-out_2vod.svg',
        notify: 'undraw_notify_drs8.svg',
        action: 'undraw_action-required_pplo(1).svg',
        upload: 'undraw_upload_cucu.png',
        medicine: 'undraw_medicine_hqqg.svg',
    };

    const TONE_MAP = {
        blue: {
            tag: 'text-[#1e5c40]',
            btn: '!bg-gradient-to-r !from-[#0f2e22] !via-[#14532d] !to-[#1e5c40] hover:!brightness-110',
        },
        danger: {
            tag: 'text-red-600',
            btn: '!bg-red-600 hover:!bg-red-700',
        },
        amber: {
            tag: 'text-amber-600',
            btn: '!bg-gradient-to-r !from-[#0f2e22] !via-[#14532d] !to-[#1e5c40] hover:!brightness-110',
        },
    };

    window.rspadAlert = function rspadAlert(opts = {}) {
        const base = (window.RSPAD_ASSET_BASE || '/images').replace(/\/+$/, '');
        const {
            illustration = 'notify',
            tag = '',
            title = '',
            text = '',
            areas = [],
            tip = '',
            tone = 'blue',
            confirmTone = null,
            showConfirmButton = true,
            showCancelButton = false,
            confirmText = 'Mengerti',
            cancelText = 'Batal',
            timer = undefined,
            timerProgressBar = false,
            width = 395,
        } = opts;

        const imgFile = ILLUSTRATIONS[illustration] || illustration;
        const imgUrl = imgFile ? `${base}/${encodeURI(imgFile)}` : '';
        const logoRspad = `${base}/logo.png`;
        const logoTni = `${base}/logo-tni.png`;

        const toneStyle = TONE_MAP[tone] || TONE_MAP.blue;
        const btnStyle = (TONE_MAP[confirmTone || tone] || TONE_MAP.blue).btn;

        const areasHtml = Array.isArray(areas) && areas.length > 0
            ? `
                <div class="mt-3 w-full rounded-xl bg-slate-50 border border-slate-200/80 px-3 py-2.5 text-left">
                    <p class="text-[10px] font-semibold uppercase tracking-wider text-slate-400 mb-1.5">Bagian perlu dicek</p>
                    <div class="flex flex-wrap gap-1.5">
                        ${areas.map((a) => `<span class="px-2 py-0.5 rounded-md bg-white border border-slate-200 text-[11px] font-medium text-slate-700">${escapeHtml(a)}</span>`).join('')}
                    </div>
                </div>
            `
            : '';

        const tipHtml = tip
            ? `<p class="text-[11px] text-slate-400 mt-2.5 max-w-[300px] leading-relaxed">${escapeHtml(tip)}</p>`
            : '';

        const tagHtml = tag
            ? `<p class="text-[10px] font-semibold uppercase tracking-widest ${toneStyle.tag} mb-1">${escapeHtml(tag)}</p>`
            : '';

        const illustrationHtml = imgUrl
            ? `
                <div class="w-full py-1.5 mb-3 flex items-center justify-center select-none pointer-events-none">
                    <img src="${imgUrl}" alt="" class="h-24 w-auto object-contain">
                </div>
            `
            : '';

        const html = `
            <div class="flex flex-col items-center text-center">
                <div class="w-full flex items-center justify-between gap-3 pb-3 mb-3.5 border-b border-slate-100 select-none pointer-events-none">
                    <img src="${logoRspad}" alt="RSPAD Gatot Soebroto" class="h-8 w-auto object-contain shrink-0">
                    <div class="min-w-0 text-center leading-tight">
                        <div class="text-[11px] font-bold tracking-wide text-slate-800 uppercase truncate">RSPAD Gatot Soebroto</div>
                        <div class="text-[10px] font-medium text-slate-400 truncate mt-0.5">Departemen Kardiologi</div>
                    </div>
                    <img src="${logoTni}" alt="TNI" class="h-8 w-auto object-contain shrink-0" onerror="this.style.visibility='hidden'">
                </div>

                ${illustrationHtml}
                ${tagHtml}
                <h3 class="text-base font-semibold text-slate-900 tracking-tight">${escapeHtml(title)}</h3>
                ${text ? `<p class="text-xs text-slate-500 mt-1.5 max-w-[305px] leading-relaxed">${escapeHtml(text)}</p>` : ''}
                ${areasHtml}
                ${tipHtml}
            </div>
        `;

        const swalOpts = {
            html,
            width,
            background: '#ffffff',
            backdrop: 'rgba(15, 46, 34, 0.45)',
            showConfirmButton,
            showCancelButton,
            confirmButtonText: confirmText,
            cancelButtonText: cancelText,
            reverseButtons: true,
            buttonsStyling: false,
            customClass: {
                popup: 'swal-rspad-popup',
                actions: showConfirmButton || showCancelButton ? 'swal-rspad-actions !flex !items-center' : '!hidden',
                confirmButton: `!flex-1 ${btnStyle} !text-white !text-xs !font-semibold !py-2.5 !px-4 !rounded-xl !transition`,
                cancelButton: '!flex-1 !bg-white hover:!bg-slate-50 !text-slate-700 !border !border-slate-200 !text-xs !font-medium !py-2.5 !px-4 !rounded-xl !transition',
                timerProgressBar: 'swal-rspad-progress',
            },
        };

        if (timer) {
            swalOpts.timer = timer;
            swalOpts.timerProgressBar = timerProgressBar;
        }

        return Swal.fire(swalOpts);
    };

    /**
     * Notifikasi Toast Ringkas Native (posisi rapi di bawah navbar, tanpa blur/backdrop)
     */
    window.rspadToast = function rspadToast(opts = {}) {
        const {
            title = 'Berhasil',
            text = '',
            timer = 3500,
        } = opts;

        // Pastikan hanya ada 1 container toast
        let container = document.getElementById('rspad-toast-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'rspad-toast-container';
            container.className = 'fixed flex flex-col gap-2.5 pointer-events-none max-w-sm w-[calc(100vw-2.5rem)] sm:w-auto';
            container.style.top = '80px';
            container.style.right = '20px';
            container.style.zIndex = '9996';
            document.body.appendChild(container);
        }

        const toast = document.createElement('div');
        toast.className = 'pointer-events-auto relative overflow-hidden bg-white rounded-xl border border-slate-200/90 shadow-xl shadow-slate-900/10 px-3.5 py-3 flex items-center gap-3 min-w-[270px] max-w-sm opacity-0 translate-y-2 transition-all duration-200 ease-out';
        toast.innerHTML = `
            <div class="w-8 h-8 rounded-lg bg-emerald-50 border border-emerald-200/80 text-emerald-600 flex items-center justify-center shrink-0">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5"/>
                </svg>
            </div>
            <div class="min-w-0 flex-1 leading-snug">
                <div class="text-xs font-semibold text-slate-900 truncate">${escapeHtml(title)}</div>
                ${text ? `<div class="text-[11px] text-slate-500 truncate mt-0.5">${escapeHtml(text)}</div>` : ''}
            </div>
            <button type="button" aria-label="Tutup" class="p-1 rounded-md text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition shrink-0">
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                </svg>
            </button>
            <div class="rspad-toast-bar absolute bottom-0 left-0 h-[2.5px] bg-gradient-to-r from-[#0f2e22] via-[#14532d] to-[#1e5c40] w-full origin-left"></div>
        `;

        container.appendChild(toast);

        const bar = toast.querySelector('.rspad-toast-bar');
        const closeBtn = toast.querySelector('button');
        let remaining = timer;
        let startedAt = performance.now();
        let timeoutId = null;

        const dismiss = () => {
            clearTimeout(timeoutId);
            toast.classList.add('opacity-0', 'translate-y-2');
            setTimeout(() => toast.remove(), 200);
        };

        const startTimer = () => {
            startedAt = performance.now();
            if (bar) {
                bar.style.transition = `transform ${remaining}ms linear`;
                requestAnimationFrame(() => {
                    bar.style.transform = 'scaleX(0)';
                });
            }
            timeoutId = setTimeout(dismiss, remaining);
        };

        const pauseTimer = () => {
            clearTimeout(timeoutId);
            const elapsed = performance.now() - startedAt;
            remaining = Math.max(200, remaining - elapsed);
            if (bar) {
                const ratio = remaining / timer;
                bar.style.transition = 'none';
                bar.style.transform = `scaleX(${ratio})`;
            }
        };

        closeBtn?.addEventListener('click', dismiss);
        toast.addEventListener('mouseenter', pauseTimer);
        toast.addEventListener('mouseleave', startTimer);

        requestAnimationFrame(() => {
            toast.classList.remove('opacity-0', 'translate-y-2');
            startTimer();
        });
    };
})();
