/**
 * BTL CardioPoint Holter ECG Scanner & Auto-Fill
 * Mendukung:
 *  - Upload PDF (digital PDF via PDF.js text layer, atau scan PDF via PDF.js render + OCR)
 *  - Upload Foto / Scan Gambar (JPG, PNG, WEBP) via AI Vision backend (jika aktif) atau Tesseract.js lokal
 */
(function () {
    const PDFJS_CDN = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js';
    const PDFJS_WORKER_CDN = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
    const TESSERACT_CDN = 'https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js';

    const loadedScripts = {};
    function loadScriptOnce(src) {
        if (loadedScripts[src]) return loadedScripts[src];
        loadedScripts[src] = new Promise((resolve, reject) => {
            const s = document.createElement('script');
            s.src = src;
            s.async = true;
            s.onload = () => resolve();
            s.onerror = () => reject(new Error('Gagal memuat pustaka: ' + src));
            document.head.appendChild(s);
        });
        return loadedScripts[src];
    }

    async function ensurePdfJs() {
        if (!window.pdfjsLib) {
            await loadScriptOnce(PDFJS_CDN);
            window.pdfjsLib.GlobalWorkerOptions.workerSrc = PDFJS_WORKER_CDN;
        }
        return window.pdfjsLib;
    }

    async function ensureTesseract() {
        if (!window.Tesseract) {
            await loadScriptOnce(TESSERACT_CDN);
        }
        return window.Tesseract;
    }

    /* ========================
       1. PREPROCESSING GAMBAR
       ======================== */
    function preprocessImageToCanvas(imgSource, maxDim = 2200) {
        const w0 = imgSource.naturalWidth || imgSource.width;
        const h0 = imgSource.naturalHeight || imgSource.height;
        const scale = Math.min(1, maxDim / Math.max(w0, h0));
        const w = Math.max(1, Math.round(w0 * scale));
        const h = Math.max(1, Math.round(h0 * scale));

        const canvas = document.createElement('canvas');
        canvas.width = w;
        canvas.height = h;
        const ctx = canvas.getContext('2d', { willReadFrequently: true });
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, w, h);
        ctx.drawImage(imgSource, 0, 0, w, h);

        // Grayscale + normalisasi pencahayaan lokal (integral image) untuk menghilangkan bayangan foto HP
        const imgData = ctx.getImageData(0, 0, w, h);
        const d = imgData.data;
        const n = w * h;
        const gray = new Uint8Array(n);
        const integral = new Float64Array((w + 1) * (h + 1));

        for (let y = 0; y < h; y++) {
            let rowSum = 0;
            const rowOff = y * w;
            const intRow = (y + 1) * (w + 1);
            const prevIntRow = y * (w + 1);
            for (let x = 0; x < w; x++) {
                const p = (rowOff + x) * 4;
                const g = Math.round(0.299 * d[p] + 0.587 * d[p + 1] + 0.114 * d[p + 2]);
                gray[rowOff + x] = g;
                rowSum += g;
                integral[intRow + x + 1] = integral[prevIntRow + x + 1] + rowSum;
            }
        }

        // Radius jendela adaptif (~3% lebar gambar, min 18px, maks 42px)
        const radius = Math.max(18, Math.min(42, Math.round(Math.min(w, h) * 0.03)));
        const iw = w + 1;

        for (let y = 0; y < h; y++) {
            const y1 = Math.max(0, y - radius);
            const y2 = Math.min(h - 1, y + radius);
            const r1 = y1 * iw;
            const r2 = (y2 + 1) * iw;
            const rowOff = y * w;

            for (let x = 0; x < w; x++) {
                const x1 = Math.max(0, x - radius);
                const x2 = Math.min(w - 1, x + radius);
                const area = (x2 - x1 + 1) * (y2 - y1 + 1);
                const sum = integral[r2 + x2 + 1] - integral[r1 + x2 + 1] - integral[r2 + x1] + integral[r1 + x1];
                const localMean = sum / area;

                const g = gray[rowOff + x];
                // Normalisasi bayangan lembut + kontras tajam tanpa mematahkan angka kecil
                let norm = localMean > 10 ? (g / localMean) * 238 : g;
                norm = (norm - 135) * 1.48 + 135;
                if (norm > 224) norm = 255;
                else if (norm < 0) norm = 0;

                const p = (rowOff + x) * 4;
                d[p] = d[p + 1] = d[p + 2] = norm;
            }
        }

        ctx.putImageData(imgData, 0, 0);
        return canvas;
    }

    function fileToImage(file) {
        return new Promise((resolve, reject) => {
            const url = URL.createObjectURL(file);
            const img = new Image();
            img.onload = () => {
                URL.revokeObjectURL(url);
                resolve(img);
            };
            img.onerror = () => {
                URL.revokeObjectURL(url);
                reject(new Error('File gambar tidak dapat dibaca.'));
            };
            img.src = url;
        });
    }

    /**
     * Kompresi foto beresolusi sangat besar (mis. kamera HP 12MP-50MP) ke maks 2000px JPEG
     * agar upload via Wi-Fi / ngrok cepat dan tidak timeout, tetap tajam untuk pembacaan angka.
     */
    async function optimizeImageForUpload(file, maxDim = 2000, quality = 0.88) {
        try {
            if (file.size <= 1200 * 1024 && /^image\/jpeg$/i.test(file.type)) {
                return file;
            }
            const img = await fileToImage(file);
            const w0 = img.naturalWidth || img.width;
            const h0 = img.naturalHeight || img.height;
            const scale = Math.min(1, maxDim / Math.max(w0, h0));
            const w = Math.max(1, Math.round(w0 * scale));
            const h = Math.max(1, Math.round(h0 * scale));

            if (scale === 1 && file.size <= 1800 * 1024) {
                return file;
            }

            const canvas = document.createElement('canvas');
            canvas.width = w;
            canvas.height = h;
            const ctx = canvas.getContext('2d');
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, w, h);
            ctx.drawImage(img, 0, 0, w, h);

            const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
            if (!blob || blob.size >= file.size) return file;

            const baseName = (file.name || 'foto-holter.jpg').replace(/\.[^.]+$/, '');
            return new File([blob], `${baseName}.jpg`, {
                type: 'image/jpeg',
                lastModified: Date.now(),
            });
        } catch (_) {
            return file;
        }
    }

    /**
     * Cek kualitas foto cepat di browser sebelum upload (resolusi, pencahayaan, & ketajaman Laplacian)
     */
    async function assessImageQuality(file) {
        try {
            const img = await fileToImage(file);
            const w0 = img.naturalWidth || img.width;
            const h0 = img.naturalHeight || img.height;
            const reasons = [];

            if (Math.min(w0, h0) < 480) {
                reasons.push('Resolusi foto terlalu rendah sehingga angka kecil sulit dibaca.');
            }

            // Downscale ke maks 600px untuk analisis cepat (<50ms)
            const scale = Math.min(1, 600 / Math.max(w0, h0));
            const w = Math.max(16, Math.round(w0 * scale));
            const h = Math.max(16, Math.round(h0 * scale));

            const canvas = document.createElement('canvas');
            canvas.width = w;
            canvas.height = h;
            const ctx = canvas.getContext('2d', { willReadFrequently: true });
            ctx.drawImage(img, 0, 0, w, h);

            const pixels = ctx.getImageData(0, 0, w, h).data;
            const gray = new Float32Array(w * h);
            let sumLum = 0;

            for (let i = 0, p = 0; i < gray.length; i++, p += 4) {
                const lum = 0.299 * pixels[p] + 0.587 * pixels[p + 1] + 0.114 * pixels[p + 2];
                gray[i] = lum;
                sumLum += lum;
            }

            const meanLum = sumLum / gray.length;
            if (meanLum < 48) {
                reasons.push('Foto terlalu gelap.');
            } else if (meanLum > 246) {
                reasons.push('Foto terlalu silau / overexposed.');
            }

            // Hitung variansi Laplacian pada area tengah dokumen (hindari pinggiran meja)
            const xStart = Math.floor(w * 0.1);
            const xEnd = Math.floor(w * 0.9);
            const yStart = Math.floor(h * 0.1);
            const yEnd = Math.floor(h * 0.9);

            let lapSum = 0;
            let lapSqSum = 0;
            let count = 0;

            for (let y = yStart; y < yEnd; y++) {
                const row = y * w;
                for (let x = xStart; x < xEnd; x++) {
                    const idx = row + x;
                    const lap = 4 * gray[idx] - gray[idx - 1] - gray[idx + 1] - gray[idx - w] - gray[idx + w];
                    lapSum += lap;
                    lapSqSum += lap * lap;
                    count++;
                }
            }

            const meanLap = count > 0 ? lapSum / count : 0;
            const lapVariance = count > 0 ? (lapSqSum / count) - (meanLap * meanLap) : 0;

            if (lapVariance < 24) {
                reasons.push('Foto terdeteksi buram / kurang fokus.');
            }

            return {
                ok: reasons.length === 0,
                reasons,
                lapVariance: Math.round(lapVariance),
                meanLum: Math.round(meanLum),
            };
        } catch (_) {
            return { ok: true, reasons: [] };
        }
    }

    /* ========================
       2. EKSTRAKSI TEKS PDF
       ======================== */
    function reconstructPdfColumns(items, pageWidth) {
        const clean = items
            .filter((it) => it.str && it.str.trim() !== '')
            .map((it) => ({
                str: it.str.trim(),
                x: it.transform[4],
                y: it.transform[5],
                w: it.width || 0,
            }));

        const buildLines = (list) => {
            const rows = [];
            list.sort((a, b) => b.y - a.y || a.x - b.x);
            list.forEach((item) => {
                let row = rows.find((r) => Math.abs(r.y - item.y) <= 4);
                if (!row) {
                    row = { y: item.y, items: [] };
                    rows.push(row);
                }
                row.items.push(item);
            });
            return rows
                .sort((a, b) => b.y - a.y)
                .map((r) => {
                    r.items.sort((a, b) => a.x - b.x);
                    return r.items.map((i) => i.str).join(' ');
                })
                .join('\n');
        };

        const fullText = buildLines([...clean]);
        const midX = pageWidth * 0.48;
        const leftText = buildLines(clean.filter((i) => i.x < midX));
        const rightText = buildLines(clean.filter((i) => i.x >= midX));

        return { fullText, leftText, rightText };
    }

    async function extractFromPdf(file, onProgress) {
        onProgress('Memuat pembaca PDF...', 15);
        const pdfjsLib = await ensurePdfJs();
        const arrayBuffer = await file.arrayBuffer();
        const pdf = await pdfjsLib.getDocument({ data: arrayBuffer }).promise;

        const maxPages = Math.min(pdf.numPages, 2);
        let fullPages = [];
        let leftPages = [];
        let rightPages = [];
        let previewDataUrl = null;

        for (let p = 1; p <= maxPages; p++) {
            const page = await pdf.getPage(p);
            const viewport = page.getViewport({ scale: 1.0 });
            const content = await page.getTextContent();
            const cols = reconstructPdfColumns(content.items, viewport.width);
            fullPages.push(cols.fullText);
            leftPages.push(cols.leftText);
            rightPages.push(cols.rightText);

            if (p === 1) {
                const thumbVp = page.getViewport({ scale: 0.7 });
                const thumbCanvas = document.createElement('canvas');
                thumbCanvas.width = thumbVp.width;
                thumbCanvas.height = thumbVp.height;
                await page.render({
                    canvasContext: thumbCanvas.getContext('2d'),
                    viewport: thumbVp,
                }).promise;
                previewDataUrl = thumbCanvas.toDataURL('image/png');
            }
        }

        const combinedText = fullPages.join('\n').trim();
        // Jika PDF digital memiliki teks yang cukup, langsung parse tanpa OCR (instan & 100% akurat)
        if (combinedText.length >= 60) {
            onProgress('Teks PDF berhasil diekstrak, memetakan data...', 85);
            return {
                fullText: combinedText,
                leftText: leftPages.join('\n'),
                rightText: rightPages.join('\n'),
                previewDataUrl,
                source: 'pdf-text',
            };
        }

        // Jika PDF berupa hasil scan gambar, render halaman 1 ke resolusi tinggi lalu jalankan OCR
        onProgress('PDF berupa hasil scan gambar, menjalankan OCR...', 30);
        const page1 = await pdf.getPage(1);
        const hiVp = page1.getViewport({ scale: 2.3 });
        const hiCanvas = document.createElement('canvas');
        hiCanvas.width = hiVp.width;
        hiCanvas.height = hiVp.height;
        await page1.render({
            canvasContext: hiCanvas.getContext('2d'),
            viewport: hiVp,
        }).promise;

        const ocrResult = await runOcrOnCanvas(hiCanvas, onProgress);
        return {
            fullText: ocrResult.fullText,
            leftText: ocrResult.leftText,
            rightText: ocrResult.rightText,
            previewDataUrl: previewDataUrl || hiCanvas.toDataURL('image/png'),
            source: 'pdf-ocr',
        };
    }

    /* ========================
       3. OCR TESSERACT (LOKAL)
       ======================== */
    let cachedTesseractWorker = null;
    let cachedTesseractWorkerPromise = null;

    async function getTesseractWorker() {
        if (cachedTesseractWorker) return cachedTesseractWorker;
        if (cachedTesseractWorkerPromise) return cachedTesseractWorkerPromise;

        cachedTesseractWorkerPromise = (async () => {
            const Tesseract = await ensureTesseract();
            const worker = await Tesseract.createWorker('eng');
            try {
                await worker.setParameters({
                    tessedit_pageseg_mode: '6',
                    preserve_interword_spaces: '1',
                });
            } catch (_) {}
            cachedTesseractWorker = worker;
            return worker;
        })();

        try {
            return await cachedTesseractWorkerPromise;
        } catch (err) {
            cachedTesseractWorkerPromise = null;
            throw err;
        }
    }

    function cropCanvasRegion(srcCanvas, x0Ratio, y0Ratio, x1Ratio, y1Ratio) {
        const sw = srcCanvas.width;
        const sh = srcCanvas.height;
        const sx = Math.max(0, Math.floor(sw * x0Ratio));
        const sy = Math.max(0, Math.floor(sh * y0Ratio));
        const cw = Math.max(16, Math.min(sw - sx, Math.ceil(sw * (x1Ratio - x0Ratio))));
        const ch = Math.max(16, Math.min(sh - sy, Math.ceil(sh * (y1Ratio - y0Ratio))));

        const out = document.createElement('canvas');
        out.width = cw;
        out.height = ch;
        const ctx = out.getContext('2d');
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, cw, ch);
        ctx.drawImage(srcCanvas, sx, sy, cw, ch, 0, 0, cw, ch);
        return out;
    }

    async function runOcrOnCanvas(canvas, onProgress) {
        onProgress('Memuat mesin OCR lokal...', 25);
        const worker = await getTesseractWorker();

        // Bagi lembar BTL ke zona-zona terpisah agar kolom kiri (HR/Pauses/ST) dan kanan (VE/SVE) tidak tercampur
        const zones = [
            { key: 'header', label: 'Membaca header pasien...', box: [0.0, 0.0, 1.0, 0.18], pct: 36 },
            { key: 'patient', label: 'Membaca kotak Patient Info...', box: [0.0, 0.14, 0.36, 0.36], pct: 46 },
            { key: 'recording', label: 'Membaca kotak Recording Info...', box: [0.33, 0.14, 0.69, 0.36], pct: 56 },
            { key: 'staff', label: 'Membaca kotak Staff & History...', box: [0.66, 0.14, 1.0, 0.36], pct: 64 },
            { key: 'midLeft', label: 'Membaca metrik kolom kiri (HR/ST)...', box: [0.0, 0.33, 0.51, 0.82], pct: 76 },
            { key: 'midRight', label: 'Membaca metrik kolom kanan (VE/SVE)...', box: [0.49, 0.33, 1.0, 0.82], pct: 86 },
            { key: 'bottom', label: 'Membaca bagian bawah & footer...', box: [0.0, 0.76, 1.0, 1.0], pct: 94 },
        ];

        const texts = {};
        for (const z of zones) {
            onProgress(z.label, z.pct);
            const regionCanvas = cropCanvasRegion(canvas, z.box[0], z.box[1], z.box[2], z.box[3]);
            const res = await worker.recognize(regionCanvas);
            texts[z.key] = (res?.data?.text || '').trim();
        }

        const topCombined = [texts.header, texts.patient, texts.recording, texts.staff].filter(Boolean).join('\n');
        const leftText = [topCombined, texts.midLeft].filter(Boolean).join('\n');
        const rightText = [texts.midRight, texts.bottom].filter(Boolean).join('\n');
        const fullText = [topCombined, texts.midLeft, texts.midRight, texts.bottom].filter(Boolean).join('\n');

        return {
            fullText,
            leftText,
            rightText,
        };
    }

    async function extractFromImage(file, onProgress) {
        onProgress('Menyiapkan gambar untuk pembacaan...', 15);
        const img = await fileToImage(file);
        const canvas = preprocessImageToCanvas(img);
        const previewDataUrl = canvas.toDataURL('image/jpeg', 0.75);
        const ocr = await runOcrOnCanvas(canvas, onProgress);
        return {
            ...ocr,
            previewDataUrl,
            source: 'image-ocr',
        };
    }

    /* ========================
       4. PARSER BTL HOLTER ECG
       ======================== */
    function normalizeSpaces(str) {
        return (str || '').replace(/\u00A0/g, ' ').replace(/[ \t]+/g, ' ').trim();
    }

    function escapeHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function parseDateToYmd(str) {
        if (!str) return null;
        const fixed = String(str)
            .replace(/(?<=\d)[oO]|[oO](?=\d)/g, '0')
            .replace(/(?<=\d)[lI](?=\d)/g, '1');
        // YYYY-MM-DD
        let m = fixed.match(/(\d{4})[\/\-.](\d{1,2})[\/\-.](\d{1,2})/);
        if (m) {
            return `${m[1]}-${m[2].padStart(2, '0')}-${m[3].padStart(2, '0')}`;
        }
        // DD/MM/YYYY atau DD.MM.YYYY atau DD-MM-YYYY
        m = fixed.match(/(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})/);
        if (m) {
            return `${m[3]}-${m[2].padStart(2, '0')}-${m[1].padStart(2, '0')}`;
        }
        return null;
    }

    function parseDateTimeToYmdHi(str) {
        if (!str) return null;
        const fixed = String(str)
            .replace(/(?<=\d)[oO]|[oO](?=\d)/g, '0')
            .replace(/(?<=\d)[lI](?=\d)/g, '1');
        const ymd = parseDateToYmd(fixed);
        if (!ymd) return null;
        let rest = fixed.replace(/\d{4}[\/\-.]\d{1,2}[\/\-.]\d{1,2}/, ' ');
        if (rest === fixed) {
            rest = fixed.replace(/\d{1,2}[\/\-.]\d{1,2}[\/\-.]\d{4}/, ' ');
        }
        const tm = rest.match(/(\d{1,2})[:.;](\d{2})(?:[:.;]\d{2})?/);
        const hi = tm ? `${tm[1].padStart(2, '0')}:${tm[2]}` : '00:00';
        return `${ymd} ${hi}`;
    }

    function normalizeEcgLead(raw) {
        if (!raw) return null;
        const s = String(raw).replace(/[\s().,;:]/g, '');
        const map = {
            '1': 'I', i: 'I', l: 'I', '|': 'I',
            '11': 'II', ii: 'II', ll: 'II', il: 'II', li: 'II',
            '111': 'III', iii: 'III', lll: 'III',
            avr: 'aVR', avl: 'aVL', avf: 'aVF',
            v1: 'V1', vl: 'V1', vi: 'V1',
            v2: 'V2', v3: 'V3', v4: 'V4',
            v5: 'V5', vs: 'V5', v6: 'V6',
        };
        return map[s.toLowerCase()] || (/^(?:V[1-6]|aV[RLF]|I{1,3})$/.test(s) ? s : null);
    }

    function normalizeSigmaBeatsJs(val) {
        if (!val) return null;
        const s = normalizeSpaces(val);
        if (!s || /^[-—–.]$/.test(s)) return s ? '-' : null;
        const m0 = s.match(/^([0oO\d]+)\s*[Σ∑EZOoS&£€?B3\/]\s*([0oO\d]+)\s*beats?$/i);
        if (m0) return `${m0[1].replace(/[oO]/g, '0')} Σ ${m0[2].replace(/[oO]/g, '0')} beats`;
        const mSp = s.match(/^([0oO\d]+)\s+([0oO\d]+)\s*beats?$/i);
        if (mSp) return `${mSp[1].replace(/[oO]/g, '0')} Σ ${mSp[2].replace(/[oO]/g, '0')} beats`;
        if (/^[0oO]{1,2}\s*beats?$/i.test(s)) return '0 Σ 0 beats';
        return s;
    }

    function extractSection(text, startRegex, endRegex) {
        const startMatch = text.match(startRegex);
        if (!startMatch) return '';
        const after = text.slice(startMatch.index + startMatch[0].length);
        if (!endRegex) return after.trim();
        const endMatch = after.match(endRegex);
        return (endMatch ? after.slice(0, endMatch.index) : after).trim();
    }

    function firstMatch(text, regex, group = 1) {
        if (!text) return null;
        const m = text.match(regex);
        return m && m[group] !== undefined ? normalizeSpaces(m[group]) : null;
    }

    function cleanNum(val) {
        if (val === null || val === undefined) return null;
        const m = String(val).replace(/,/g, '.').match(/-?\d+(?:\.\d+)?/);
        return m ? m[0] : null;
    }

    function parseBtlHolterText(fullText, leftText = '', rightText = '') {
        const text = (fullText || '').replace(/\r/g, '');
        const left = (leftText || text).replace(/\r/g, '');
        const right = (rightText || text).replace(/\r/g, '');

        const data = {
            no_rm: null,
            nama_pasien: null,
            tanggal_lahir: null,
            jenis_kelamin: null,
            berat_badan: null,
            tinggi_badan: null,
            perokok: null,
            pacemaker: null,
            obat_rutin: null,
            alasan_pemeriksaan: null,
            riwayat_medis: null,
            tanggal_tes: null,
            waktu_mulai: null,
            waktu_selesai: null,
            jumlah_lead: null,
            kualitas_sinyal: null,
            nama_teknisi: null,
            info_perangkat: null,
            nama_dokter: null,
            medical_findings: null,
            conclusion: null,
            suggestion: null,
            ringkasan_mesin: {
                hr: {},
                pauses: {},
                af: {},
                bradycardia: {},
                st: {},
                ve: {},
                sve: {},
            },
        };

        // --- IDENTITAS PASIEN ---
        data.no_rm = firstMatch(text, /\b(?:[Il1]D|No\.?\s*RM|MRN)\s*[:#;.]?\s*([0-9][0-9\-\/]{2,19}|[A-Za-z0-9\-\/]{3,16})/i);

        // Nama pasien: baris sebelum "ID:" jika tidak berisi RSPAD/Hospital
        const lines = text.split('\n').map((l) => normalizeSpaces(l)).filter(Boolean);
        const idIdx = lines.findIndex((l) => /\b(?:[Il1]D|No\.?\s*RM)\s*[:#;.]/i.test(l));
        if (idIdx > 0) {
            const candidate = lines[idIdx - 1]
                .replace(/RSPAD.*$/i, '')
                .replace(/Department of Cardiology.*$/i, '')
                .trim();
            if (candidate && candidate.length >= 2 && !/^(Patient|Holter|BTL|Summary)/i.test(candidate)) {
                data.nama_pasien = candidate;
            }
        }
        if (!data.nama_pasien) {
            data.nama_pasien = firstMatch(text, /(?:Patient\s*Name|Nama\s*Pasien)\s*[:\-]\s*([^\n]+)/i);
        }

        const bornRaw = firstMatch(text, /\b(?:Bo(?:rn|m)|8orn|DOB|Tanggal\s*Lahir)\s*[:\-]?\s*([0-9oOlI]{1,4}[\/\-.][0-9oOlI]{1,2}[\/\-.][0-9oOlI]{1,4})/i);
        data.tanggal_lahir = parseDateToYmd(bornRaw);

        const sexRaw = firstMatch(text, /\b(?:Sex|Gender|Jenis\s*Kelamin)\s*[:\-]?\s*(Male|Female|Fernale|Fema[lI1]e|Laki-laki|Perempuan)\b/i)
            || firstMatch(text, /\(\s*(Male|Female|Fernale|Fema[lI1]e)\b/i);
        if (sexRaw) {
            data.jenis_kelamin = /^(Male|Laki)/i.test(sexRaw) ? 'L' : 'P';
        }

        const weightRaw = firstMatch(text, /\bWeight\s*[:\-]?\s*(\d+(?:[.,]\d+)?)\s*(?:kg)?/i);
        if (weightRaw) data.berat_badan = cleanNum(weightRaw);

        const heightRaw = firstMatch(text, /\bHeight\s*[:\-]?\s*(\d+(?:[.,]\d+)?)\s*(?:cm|crn)?/i);
        if (heightRaw) data.tinggi_badan = cleanNum(heightRaw);

        const smokerRaw = firstMatch(text, /\bSmoker\s*[:\-]?\s*(Yes|No|Unknown|Tidak\s*Diketahui|Tidak|Ya)\b/i);
        if (smokerRaw) {
            if (/^(Yes|Ya)$/i.test(smokerRaw)) data.perokok = 'Ya';
            else if (/^(No|Tidak)$/i.test(smokerRaw)) data.perokok = 'Tidak';
            else data.perokok = 'Tidak Diketahui';
        }

        data.pacemaker = firstMatch(text, /\b(?:Pacemaker|PCM)\s*[:\-]?\s*([A-Za-z0-9\s\-]{2,35}?)(?=\s*(?:\n|,|Test\s*type|Medications|Recording|$))/i);

        data.obat_rutin = firstMatch(text, /\bMedications?\s*[:\-]?\s*([^\n]+)/i);
        if (data.obat_rutin === '-') data.obat_rutin = null;

        data.alasan_pemeriksaan = firstMatch(text, /\b(?:Reason\s*for\s*Admission|Admission)\s*[:\-]?\s*([^\n]+)/i);
        if (data.alasan_pemeriksaan === '-') data.alasan_pemeriksaan = null;

        data.riwayat_medis = firstMatch(text, /\b(?:Medical\s*History|History)\s*[:\-]?\s*([^\n]+)/i);
        if (data.riwayat_medis === '-') data.riwayat_medis = null;

        // --- RECORDING INFO & STAFF ---
        const testDateRaw = firstMatch(text, /\bTest\s*Date\s*[:\-]?\s*([0-9oOlI]{1,4}[\/\-.][0-9oOlI]{1,2}[\/\-.][0-9oOlI]{1,4}(?:[,\s]*[0-9oOlI]{1,2}[:.;][0-9oOlI]{2}(?:[:.;][0-9oOlI]{2})?)?)/i);
        data.tanggal_tes = parseDateTimeToYmdHi(testDateRaw);

        const startRaw = firstMatch(text, /\bStart\s*[:\-]?\s*([0-9oOlI]{1,4}[\/\-.][0-9oOlI]{1,2}[\/\-.][0-9oOlI]{1,4}[,\s]*[0-9oOlI]{1,2}[:.;][0-9oOlI]{2}(?:[:.;][0-9oOlI]{2})?)/i);
        data.waktu_mulai = parseDateTimeToYmdHi(startRaw);

        const endRaw = firstMatch(text, /\bEnd\s*[:\-]?\s*([0-9oOlI]{1,4}[\/\-.][0-9oOlI]{1,2}[\/\-.][0-9oOlI]{1,4}[,\s]*[0-9oOlI]{1,2}[:.;][0-9oOlI]{2}(?:[:.;][0-9oOlI]{2})?)/i);
        data.waktu_selesai = parseDateTimeToYmdHi(endRaw);

        const leadsRaw = firstMatch(text, /\b(?:Leads|Channels)\s*[:\-]?\s*(\d{1,2})\b/i);
        if (leadsRaw) data.jumlah_lead = leadsRaw;

        const sigRaw = firstMatch(text, /\bSignal\s*Quality\s*[:\-]?\s*(\d{1,3})\s*%?/i);
        if (sigRaw) data.kualitas_sinyal = sigRaw;

        data.nama_dokter = firstMatch(text, /\bPhysician\s*[:\-]?\s*([^\n]+)/i);
        if (!data.nama_dokter || /^(?:-|BTL)$/i.test(data.nama_dokter)) data.nama_dokter = null;

        // Coba cari stempel dokter di kertas jika Physician hanya "BTL"
        if (!data.nama_dokter) {
            data.nama_dokter = firstMatch(text, /\b((?:Prof\.?\s*)?(?:Dr\.?\s*)?dr\.?\s*[A-Za-z.,()\s]+Sp\.?\s*JP[^\n]*)/i);
        }
        data.sip_dokter = firstMatch(text, /\b(SIP\.?\s*[^\n]+)/i);

        data.nama_teknisi = firstMatch(text, /\bTechnician\s*[:\-]?\s*([^\n]+)/i);
        if (data.nama_teknisi === '-') data.nama_teknisi = null;

        data.info_perangkat = firstMatch(text, /(BTL\s*CardioPoint[^\n\u2022|]+?)(?=\s+Holter\s*Examination|\s+Page:|$|\n)/i);

        // --- 7 GRUP METRIK MESIN ---
        // 1. Heart Rate
        const hrSrc = left || text;
        const beatsLine = hrSrc.match(/Beats\s*total\s*[:\-]?\s*([\d\s.,]+?)(?:\s*\(\s*([\d.,<>]+\s*%)\s*paced\s*\)|$|\n)/i);
        if (beatsLine) {
            const cleanedBeats = normalizeSpaces(beatsLine[1]);
            if (/\d/.test(cleanedBeats)) data.ringkasan_mesin.hr.beats_total = cleanedBeats;
            if (beatsLine[2]) data.ringkasan_mesin.hr.paced_pct = normalizeSpaces(beatsLine[2]).replace(/\s+%/g, '%');
        }
        if (!data.ringkasan_mesin.hr.paced_pct) {
            const pacedRaw = firstMatch(hrSrc, /(?:\bPaced\b|%\s*Paced)\s*[:\-]?\s*([\d.,<>]+\s*%)/i);
            if (pacedRaw) data.ringkasan_mesin.hr.paced_pct = pacedRaw.replace(/\s+%/g, '%');
        }

        const hrMaxMin = hrSrc.match(/(?<!Sinus\s)\bHR\s*max\s*[\/|\\I1l\s]+m[il1rt]?n\s*[:\-]?\s*(\d{2,3})\s*[\/|\\1 ]\s*(\d{2,3})/i);
        if (hrMaxMin) {
            data.ringkasan_mesin.hr.hr_max = hrMaxMin[1];
            data.ringkasan_mesin.hr.hr_min = hrMaxMin[2];
        } else {
            const mx = firstMatch(hrSrc, /(?<!Sinus\s)\b(?:HR\s*Max|Max\s*HR)\s*[:\-]?\s*(\d{2,3})\b/i);
            const mn = firstMatch(hrSrc, /(?<!Sinus\s)\b(?:HR\s*Min|Min\s*HR)\s*[:\-]?\s*(\d{2,3})\b/i);
            if (mx) data.ringkasan_mesin.hr.hr_max = mx;
            if (mn) data.ringkasan_mesin.hr.hr_min = mn;
        }

        // BTL mencetak "HR Avg  Ø 79 bpm" (simbol Ø bisa terbaca OCR sebagai Ø/∅/O/0/@/Q)
        const hrAvg = firstMatch(hrSrc, /\bHR\s*(?:Avg|Mean|Average)(?!\s*\(?Awake)\s*[:\-]?\s*(?:[Øø∅O@Q0]\s*)?(\d{2,3})\s*(?:bpm|bprn)?/i);
        if (hrAvg) data.ringkasan_mesin.hr.hr_avg = hrAvg;

        const sinusMaxMin = hrSrc.match(/\bS[il1]?nus\s*HR\s*Max\s*[\/|\\I1l\s]+M[il1t]?n\s*[:\-]?\s*(\d{2,3})\s*[\/|\\1 ]\s*(\d{2,3})/i);
        if (sinusMaxMin) {
            data.ringkasan_mesin.hr.sinus_max = sinusMaxMin[1];
            data.ringkasan_mesin.hr.sinus_min = sinusMaxMin[2];
        } else {
            const smx = firstMatch(hrSrc, /\bS[il1]?nus\s*(?:HR\s*)?Max\s*[:\-]?\s*(\d{2,3})\b/i);
            const smn = firstMatch(hrSrc, /\bS[il1]?nus\s*(?:HR\s*)?Min\s*[:\-]?\s*(\d{2,3})\b/i);
            if (smx) data.ringkasan_mesin.hr.sinus_max = smx;
            if (smn) data.ringkasan_mesin.hr.sinus_min = smn;
        }

        const awakeSleep = hrSrc.match(/(?:HR\s*Avg\s*\(?Awake\s*[\/|\\I1l,'’]+\s*Sleep\)?|Awake\s*[\/|\\I1l,'’]+\s*Sleep)\s*[:\-]?\s*(\d{2,3})\s*[\/|\\1 ]\s*(\d{2,3})/i);
        if (awakeSleep) {
            data.ringkasan_mesin.hr.avg_awake = awakeSleep[1];
            data.ringkasan_mesin.hr.avg_sleep = awakeSleep[2];
        } else {
            const aw = firstMatch(hrSrc, /\b(?:HR\s*Avg\s*)?Awake\s*[:\-]?\s*(\d{2,3})\b/i);
            const sl = firstMatch(hrSrc, /\b(?:HR\s*Avg\s*)?Sleep\s*[:\-]?\s*(\d{2,3})\b/i);
            if (aw) data.ringkasan_mesin.hr.avg_awake = aw;
            if (sl) data.ringkasan_mesin.hr.avg_sleep = sl;
        }

        const tachyBrady = hrSrc.match(/\bTachy\s*\/\s*Brady\s*[:\-]?\s*([\d.,<>]+\s*%?)\s*\/\s*([\d.,<>]+\s*%?)/i);
        if (tachyBrady) {
            const tVal = normalizeSpaces(tachyBrady[1]).replace(/\s+%/g, '%');
            const bVal = normalizeSpaces(tachyBrady[2]).replace(/\s+%/g, '%');
            data.ringkasan_mesin.hr.tachy_pct = tVal.includes('%') ? tVal : `${tVal}%`;
            data.ringkasan_mesin.hr.brady_pct = bVal.includes('%') ? bVal : `${bVal}%`;
        } else {
            const tc = firstMatch(hrSrc, /\bTachy(?:cardia)?\s*[:\-]?\s*([\d.,<>]+\s*%)/i);
            const br = firstMatch(hrSrc, /\bBrady(?:cardia)?\s*[:\-]?\s*([\d.,<>]+\s*%)/i);
            if (tc) data.ringkasan_mesin.hr.tachy_pct = tc.replace(/\s+%/g, '%');
            if (br) data.ringkasan_mesin.hr.brady_pct = br.replace(/\s+%/g, '%');
        }

        const circ = firstMatch(hrSrc, /\bCircadian\s*index\s*[:\-]?\s*(\d+[.,]\d+)/i);
        if (circ) data.ringkasan_mesin.hr.circadian_index = circ.replace(',', '.');

        // 2. Pauses
        const rrMax = firstMatch(hrSrc, /\b(?:RR\s*Max|Max\s*RR)\s*[:\-]?\s*([\d\s.,]+?)\s*ms\b/i);
        if (rrMax) data.ringkasan_mesin.pauses.rr_max_ms = normalizeSpaces(rrMax);

        const pausesGt = firstMatch(hrSrc, /\bPauses?\s*\(?\s*>\s*2(?:000\s*ms|[.,]0\s*s)\s*\)?\s*[:\-]?\s*(\d+)/i);
        if (pausesGt !== null) data.ringkasan_mesin.pauses.pauses_gt_2000ms = pausesGt;

        // 3. Atrial Fibrillation / Flutter
        const afTotal = firstMatch(hrSrc, /\bAF\s*Total\s*[:\-]?\s*([^\n]+)/i);
        if (afTotal && afTotal !== '-') data.ringkasan_mesin.af.af_total = afTotal;

        const afHrMax = firstMatch(hrSrc, /\bAF\s*HR\s*Max\s*[:\-]?\s*(\d{1,3})\s*(?:bpm)?/i);
        if (afHrMax !== null) data.ringkasan_mesin.af.af_hr_max = afHrMax;

        const afLongest = firstMatch(hrSrc, /\bAF\s*Longest\s*[:\-]?\s*([^\n]+)/i);
        if (afLongest) data.ringkasan_mesin.af.af_longest = afLongest;

        // 4. Bradycardia (format BTL: "Slowest  Ø 55 bpm  00:09:00")
        const bradySec = extractSection(hrSrc, /\bBradycardia\b/i, /\b(?:ST\b|Ventricular|Medical\s*Findings)/i) || hrSrc;
        const slowLine = bradySec.match(/\bSlowest\s*[:\-]?\s*(?:[Ø∅O@Q0]\s+)?(\d{2,3})\s*bpm(?:\s*(?:at|@|\()?\s*(\d{1,2}:\d{2}(?::\d{2})?))?/i);
        if (slowLine) {
            data.ringkasan_mesin.bradycardia.slowest_bpm = slowLine[1];
            if (slowLine[2]) data.ringkasan_mesin.bradycardia.slowest_time = slowLine[2];
        }
        const longLine = bradySec.match(/\bLongest\s*[:\-]?\s*(?:[Ø∅O@Q0]\s+)?(\d{2,3})\s*bpm(?:\s*(?:for|\()?\s*(\d{1,2}:\d{2}(?::\d{2})?))?/i)
            || bradySec.match(/\bLongest\s*[:\-]?\s*(\d{1,2}:\d{2}(?::\d{2})?)\s*(?:\(?\s*(?:[Ø∅O@Q0]\s+)?(\d{2,3})\s*bpm)?/i);
        if (longLine) {
            if (longLine[1] && longLine[1].includes(':')) {
                data.ringkasan_mesin.bradycardia.longest_duration = longLine[1];
                if (longLine[2]) data.ringkasan_mesin.bradycardia.longest_bpm = longLine[2];
            } else {
                data.ringkasan_mesin.bradycardia.longest_bpm = longLine[1];
                if (longLine[2]) data.ringkasan_mesin.bradycardia.longest_duration = longLine[2];
            }
        }

        // 5. ST Segment (format BTL: "0.16 mV  I", "-0.22 mV  V5")
        const stElev = hrSrc.match(/\bST\s*Elevation\s*Max\s*[:\-]?\s*([+\-]?\d+[.,]\d+)\s*(?:mV|mv|rnV)?(?:\s*\(?\s*(aV[RLF]|V[1-6lIsS]|I{1,3}|1{1,3}|l{1,3})\s*\)?)?/i);
        if (stElev) {
            data.ringkasan_mesin.st.elevation_max_mv = stElev[1].replace(',', '.');
            if (stElev[2]) data.ringkasan_mesin.st.elevation_lead = normalizeEcgLead(stElev[2]) || stElev[2];
        }
        const stDepr = hrSrc.match(/\bST\s*Depression\s*Max\s*[:\-]?\s*([+\-—–]?\s*\d+[.,]\d+)\s*(?:mV|mv|rnV)?(?:\s*\(?\s*(aV[RLF]|V[1-6lIsS]|I{1,3}|1{1,3}|l{1,3})\s*\)?)?/i);
        if (stDepr) {
            let mv = stDepr[1].replace(/[—–]/g, '-').replace(/\s+/g, '').replace(',', '.');
            if (parseFloat(mv) > 0 && !mv.startsWith('+')) mv = '-' + mv;
            data.ringkasan_mesin.st.depression_max_mv = mv;
            if (stDepr[2]) data.ringkasan_mesin.st.depression_lead = normalizeEcgLead(stDepr[2]) || stDepr[2];
        }

        // 6. Ventricular Ectopy (VE) — dukung format BTL "68 Σ 272 beats" maupun "68 / 272"
        const veSec = extractSection(right, /\bVentricular\s*Ectop(?:y|ics)\b/i, /\bSupraventricular\s*Ectop/i) || right;
        const vTotalLine = veSec.match(/\bV\s*Total\s*[:\-]?\s*([\d\s.,]+?)(?:\s*\(\s*([<>‹]?\s*[\d.,]+\s*%)\s*\)|$|\n)/i);
        if (vTotalLine) {
            data.ringkasan_mesin.ve.v_total = normalizeSpaces(vTotalLine[1]);
            if (vTotalLine[2]) data.ringkasan_mesin.ve.v_total_pct = normalizeSpaces(vTotalLine[2]).replace(/\s+/g, '').replace('‹', '<');
        }
        const vHourMax = firstMatch(veSec, /\bV\s*[\/|\\I1l\s]*Hour\s*Max\s*[:\-]?\s*([\d\s.,]+?)(?:\s*per\s*hour|\/h|$|\n)/i);
        if (vHourMax) data.ringkasan_mesin.ve.v_hour_max = normalizeSpaces(vHourMax);

        const vtachEp = firstMatch(veSec, /\bV\s*Tach\s*Episodes?\s*[:\-]?\s*([^\n]+)/i);
        if (vtachEp) data.ringkasan_mesin.ve.vtach_episodes = vtachEp.replace(/^[oO]$/, '0');

        const vtachFast = firstMatch(veSec, /\bV\s*Tach\s*Fastest\s*[:\-]?\s*([^\n]+)/i);
        if (vtachFast) data.ringkasan_mesin.ve.vtach_fastest = vtachFast;

        const vSeqLong = firstMatch(veSec, /\bV\s*Sequence\s*Longest\s*[:\-]?\s*([^\n]+)/i);
        if (vSeqLong) data.ringkasan_mesin.ve.v_seq_longest = vSeqLong;

        const vTrip = firstMatch(veSec, /\bTriplets?\s*(?:[\/|\\I1l]\s*Runs?)?\s*[:\-]?\s*([^\n]+)/i);
        if (vTrip) data.ringkasan_mesin.ve.triplets_runs = normalizeSigmaBeatsJs(vTrip);

        const vCoup = firstMatch(veSec, /\bCouplets?\s*[:\-]?\s*([^\n]+)/i);
        if (vCoup) data.ringkasan_mesin.ve.couplets = normalizeSigmaBeatsJs(vCoup);

        const bigem = veSec.match(/\bBigeminy\s*[:\-]?\s*([0oO\d]+)\s*(?:ep(?:isodes?)?)?\s*(?:[Σ∑\/ESZ=&£€? ]+)\s*([0oO\d]+)\s*(?:beats?)?/i);
        if (bigem) {
            data.ringkasan_mesin.ve.bigeminy_ep = bigem[1].replace(/[oO]/g, '0');
            data.ringkasan_mesin.ve.bigeminy_beats = bigem[2].replace(/[oO]/g, '0');
        }
        const trigem = veSec.match(/\bTrigeminy\s*[:\-]?\s*([0oO\d]+)\s*(?:ep(?:isodes?)?)?\s*(?:[Σ∑\/ESZ=&£€? ]+)\s*([0oO\d]+)\s*(?:beats?)?/i);
        if (trigem) {
            data.ringkasan_mesin.ve.trigeminy_ep = trigem[1].replace(/[oO]/g, '0');
            data.ringkasan_mesin.ve.trigeminy_beats = trigem[2].replace(/[oO]/g, '0');
        }

        // 7. Supraventricular Ectopy (SVE)
        const sveSec = extractSection(right, /\bSupraventricular\s*Ectop(?:y|ics)\b/i, /\b(?:Medical\s*Findings|Dr\.|SIP\.|BTL\s*CardioPoint|$)/i) || '';
        if (sveSec) {
            const sAllLine = sveSec.match(/\b[S5]\s*\.?\s*A[lI1n]{2}\s*[:\-]?\s*([\d\s.,]+?)(?:\s*\(\s*([<>‹]?\s*[\d.,]+\s*%)\s*\)|$|\n)/i);
            if (sAllLine) {
                data.ringkasan_mesin.sve.s_all = normalizeSpaces(sAllLine[1]);
                if (sAllLine[2]) data.ringkasan_mesin.sve.s_all_pct = normalizeSpaces(sAllLine[2]).replace(/\s+/g, '').replace('‹', '<');
            }
            const svEp = firstMatch(sveSec, /\b[S5]\s*V\s*Tach\s*Episodes?\s*[:\-]?\s*([^\n]+)/i);
            if (svEp) data.ringkasan_mesin.sve.svtach_episodes = svEp.replace(/^[oO]$/, '0');

            const svFast = firstMatch(sveSec, /\b[S5]\s*V\s*Tach\s*Fastest\s*[:\-]?\s*([^\n]+)/i);
            if (svFast) data.ringkasan_mesin.sve.svtach_fastest = svFast;

            const sSeq = firstMatch(sveSec, /\b[S5]\s*Sequence\s*Longest\s*[:\-]?\s*([^\n]+)/i);
            if (sSeq) data.ringkasan_mesin.sve.s_seq_longest = sSeq;

            const sTrip = firstMatch(sveSec, /\bTriplets?\s*(?:[\/|\\I1l]\s*Runs?)?\s*[:\-]?\s*([^\n]+)/i);
            if (sTrip) data.ringkasan_mesin.sve.triplets_runs = normalizeSigmaBeatsJs(sTrip);

            const sCoup = firstMatch(sveSec, /\bCouplets?\s*[:\-]?\s*([^\n]+)/i);
            if (sCoup) data.ringkasan_mesin.sve.couplets = normalizeSigmaBeatsJs(sCoup);
        }

        // --- NARASI (fleksibel: Conclusion & Suggestion hanya dipisah jika judulnya benar-benar tertulis) ---
        const bottomArea = extractSection(text, /\bMedical\s*Findings\b/i, /\b(?:BTL\s*CardioPoint|Holter\s*Examination|Page:\s*\d+)/i);
        if (bottomArea) {
            const hasConc = /\b(?:Conclusion|Kesimpulan|Kesan)\b/i.test(bottomArea);
            const hasSugg = /\b(?:Suggestion|Saran|Anjuran)\b/i.test(bottomArea);
            if (hasConc || hasSugg) {
                const mf = extractSection('__START__\n' + bottomArea, /^__START__\n/, /\b(?:Conclusion|Kesimpulan|Kesan|Suggestion|Saran|Anjuran)\b/i);
                if (mf && mf !== '-') data.medical_findings = mf;

                if (hasConc) {
                    const conc = extractSection(bottomArea, /\b(?:Conclusion|Kesimpulan|Kesan)\s*:?\s*\n?/i, /\b(?:Suggestion|Saran|Anjuran)\b/i);
                    if (conc && conc !== '-') data.conclusion = conc;
                }
                if (hasSugg) {
                    const sugg = extractSection(bottomArea, /\b(?:Suggestion|Saran|Anjuran)\s*:?\s*\n?/i, null);
                    if (sugg && sugg !== '-') data.suggestion = sugg;
                }
            } else if (bottomArea !== '-') {
                data.medical_findings = bottomArea;
            }
        }

        return data;
    }

    /* ========================
       5. AUTO-FILL KE FORM
       ======================== */
    function highlightField(el) {
        if (!el) return;
        const target = el.closest('.g-field')?.querySelector('.g-input') || el;
        target.classList.add('!border-medblue', '!bg-sky-50/50', 'ring-2', 'ring-medblue/20');
        setTimeout(() => {
            target.classList.remove('!border-medblue', '!bg-sky-50/50', 'ring-2', 'ring-medblue/20');
        }, 2600);
    }

    function setTextInput(selector, value) {
        if (value === null || value === undefined) return false;
        const strVal = String(value).trim();
        if (strVal === '' || strVal === 'null') return false;

        const el = document.querySelector(selector);
        if (!el) return false;

        // Untuk input Flatpickr (tanggal / datetime)
        if (el._flatpickr) {
            const isDateTime = el.classList.contains('js-datetimepicker');
            const normalized = isDateTime
                ? (parseDateTimeToYmdHi(strVal) || strVal.replace(/^(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}):\d{2}$/, '$1').replace('T', ' '))
                : (parseDateToYmd(strVal) || strVal.slice(0, 10));

            const m = isDateTime
                ? normalized.match(/^(\d{4})-(\d{2})-(\d{2})\s+(\d{2}):(\d{2})$/)
                : normalized.match(/^(\d{4})-(\d{2})-(\d{2})$/);

            if (!m) return false;

            const yr = Number(m[1]);
            const mo = Number(m[2]);
            const dy = Number(m[3]);
            const hr = isDateTime ? Number(m[4]) : 0;
            const mn = isDateTime ? Number(m[5]) : 0;

            if (yr < 1900 || yr > 2100 || mo < 1 || mo > 12 || dy < 1 || dy > 31 || hr > 23 || mn > 59) {
                return false;
            }

            const parsedDate = new Date(yr, mo - 1, dy, hr, mn, 0, 0);
            if (isNaN(parsedDate.getTime()) || parsedDate.getMonth() !== mo - 1 || parsedDate.getDate() !== dy) {
                return false;
            }

            try {
                el._flatpickr.setDate(parsedDate, true);
            } catch (fpErr) {
                console.warn('Flatpickr setDate fallback:', fpErr);
                el.value = normalized;
                if (el._flatpickr.altInput) el._flatpickr.altInput.value = normalized;
                el.closest('[data-date-field]')?.classList.add('has-value');
            }

            highlightField(el._flatpickr.altInput || el);
            return true;
        }

        // Untuk input number, bersihkan satuan yang tersisa
        if (el.type === 'number') {
            const num = cleanNum(strVal);
            if (num === null) return false;
            el.value = num;
        } else {
            el.value = strVal;
        }

        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
        highlightField(el);
        return true;
    }

    function setCustomSelectByValue(inputName, value) {
        if (!value) return false;
        const hidden = document.querySelector(`input[name="${inputName}"][data-select-value]`);
        if (!hidden) return false;
        const wrap = hidden.closest('[data-custom-select]');
        if (!wrap) return false;

        const targetLower = String(value).trim().toLowerCase();
        const options = Array.from(wrap.querySelectorAll('[data-select-option]'));
        let matched = options.find((o) => (o.dataset.value || '').toLowerCase() === targetLower);

        // Khusus dokter: coba pencocokan parsial nama jika gelar berbeda sedikit
        if (!matched && wrap.hasAttribute('data-dokter-select')) {
            const cleanName = (s) => s.toLowerCase().replace(/\b(dr\.?|sp\.?jp|fiha|subsp|ar|\(k\)|prof\.?)\b/gi, '').replace(/[^a-z\s]/g, '').trim();
            const needle = cleanName(targetLower);
            if (needle.length >= 4) {
                matched = options.find((o) => {
                    const hay = cleanName(o.dataset.value || '');
                    return hay.includes(needle) || needle.includes(hay);
                });
            }
        }

        if (matched) {
            matched.click();
            highlightField(wrap.querySelector('[data-select-trigger]'));
            return true;
        }

        // Jika dokter hasil scan belum terdaftar di tabel dokter, tetap tampilkan nama hasil scan agar tidak hilang
        if (wrap.hasAttribute('data-dokter-select')) {
            const valStr = String(value).trim();
            if (valStr && !/^BTL$/i.test(valStr)) {
                hidden.value = valStr;
                const dokterIdInput = wrap.querySelector('[data-dokter-id-input]');
                if (dokterIdInput) dokterIdInput.value = '';
                const labelSpan = wrap.querySelector('[data-select-label]');
                if (labelSpan) {
                    labelSpan.textContent = valStr;
                    labelSpan.classList.remove('text-transparent');
                    labelSpan.classList.add('text-slate-900');
                }
                wrap.classList.add('has-value');
                wrap.classList.remove('is-invalid');
                highlightField(wrap.querySelector('[data-select-trigger]'));
                return true;
            }
        }
        return false;
    }

    function applyExtractedDataToForm(data) {
        if (!data || typeof data !== 'object') return 0;
        let filled = 0;

        const simpleMap = [
            ['#no_rm', data.no_rm],
            ['#nama_pasien', data.nama_pasien],
            ['#tanggal_lahir', data.tanggal_lahir],
            ['#berat_badan', data.berat_badan],
            ['#tinggi_badan', data.tinggi_badan],
            ['#pacemaker', data.pacemaker],
            ['#obat_rutin', data.obat_rutin],
            ['#alasan_pemeriksaan', data.alasan_pemeriksaan],
            ['#riwayat_medis', data.riwayat_medis],
            ['#tanggal_tes', data.tanggal_tes],
            ['#waktu_mulai', data.waktu_mulai],
            ['#waktu_selesai', data.waktu_selesai],
            ['#jumlah_lead', data.jumlah_lead],
            ['#kualitas_sinyal', data.kualitas_sinyal],
            ['#nama_teknisi', data.nama_teknisi],
            ['#info_perangkat', data.info_perangkat],
            ['#medical_findings', data.medical_findings],
            ['#conclusion', data.conclusion],
            ['#suggestion', data.suggestion],
        ];

        simpleMap.forEach(([sel, val]) => {
            if (setTextInput(sel, val)) filled++;
        });

        if (setCustomSelectByValue('jenis_kelamin', data.jenis_kelamin)) filled++;
        if (setCustomSelectByValue('perokok', data.perokok)) filled++;
        if (setCustomSelectByValue('nama_dokter', data.nama_dokter)) filled++;

        // Isi jabatan & SIP dokter hasil scan jika belum terisi dari master dokter
        if (data.jabatan_dokter && !document.getElementById('jabatan_dokter')?.value) {
            if (setTextInput('#jabatan_dokter', data.jabatan_dokter)) filled++;
        }
        if (data.sip_dokter && !document.getElementById('sip_dokter')?.value) {
            if (setTextInput('#sip_dokter', data.sip_dokter)) filled++;
        }

        // 7 Grup Metrik Mesin BTL
        const rm = data.ringkasan_mesin || {};
        Object.entries(rm).forEach(([group, fields]) => {
            if (!fields || typeof fields !== 'object') return;
            Object.entries(fields).forEach(([field, val]) => {
                if (setTextInput(`[name="ringkasan_mesin[${group}][${field}]"]`, val)) {
                    filled++;
                }
            });
        });

        if (typeof window.hitungDurasiPreview === 'function') {
            window.hitungDurasiPreview();
        }

        return filled;
    }

    /* ========================
       6. INISIALISASI UI SCAN + PRATINJAU ZOOM + LOADING REALTIME
       ======================== */
    async function renderPdfPagePreview(file) {
        try {
            const pdfjsLib = await ensurePdfJs();
            const arrayBuffer = await file.arrayBuffer();
            const pdf = await pdfjsLib.getDocument({ data: arrayBuffer }).promise;
            const page = await pdf.getPage(1);
            const vp = page.getViewport({ scale: 1.8 });
            const canvas = document.createElement('canvas');
            canvas.width = vp.width;
            canvas.height = vp.height;
            await page.render({
                canvasContext: canvas.getContext('2d'),
                viewport: vp,
            }).promise;
            return canvas.toDataURL('image/png');
        } catch (_) {
            return null;
        }
    }

    function initHolterScanner() {
        const box = document.getElementById('holter-scan-box');
        if (!box) return;

        const scanUrl = box.dataset.scanUrl;
        const csrfToken = box.dataset.csrf;
        const aiEnabled = box.dataset.aiEnabled === '1';
        const cloudAiReady = box.dataset.cloudAiReady !== undefined
            ? box.dataset.cloudAiReady === '1'
            : aiEnabled;
        const localPythonReady = box.dataset.localPythonReady === '1';

        const SCAN_MODE_STORAGE_KEY = 'rspad_holter_scan_mode';
        const modeButtons = Array.from(box.querySelectorAll('[data-scan-mode-btn]'));
        const modeHint = document.getElementById('holter-scan-mode-hint');

        function readSavedScanMode() {
            try {
                const saved = window.localStorage?.getItem(SCAN_MODE_STORAGE_KEY);
                return (saved === 'vision' || saved === 'local') ? saved : null;
            } catch (_) {
                return null;
            }
        }

        function saveScanMode(mode) {
            try {
                window.localStorage?.setItem(SCAN_MODE_STORAGE_KEY, mode);
            } catch (_) {}
        }

        // Gunakan preferensi terakhir user (persisten saat refresh); default ke Vision AI selama Cloud AI siap
        const savedMode = readSavedScanMode();
        let selectedScanMode = savedMode || (cloudAiReady ? 'vision' : 'local');

        function applyScanModeUi(mode, persist = false) {
            selectedScanMode = (mode === 'vision' && !cloudAiReady) ? 'local' : mode;
            if (persist) {
                saveScanMode(selectedScanMode);
            }
            const activeClasses = ['bg-white', 'text-slate-800', 'shadow-xs'];
            const inactiveClasses = ['text-slate-500', 'hover:text-slate-700'];

            modeButtons.forEach((btn) => {
                const isActive = btn.dataset.scanModeBtn === selectedScanMode;
                btn.setAttribute('aria-checked', isActive ? 'true' : 'false');
                activeClasses.forEach((c) => btn.classList.toggle(c, isActive));
                inactiveClasses.forEach((c) => btn.classList.toggle(c, !isActive));
            });

            if (modeHint) {
                modeHint.textContent = selectedScanMode === 'vision'
                    ? 'PDF, JPG, PNG, WEBP • Maks. 15 MB • Vision AI (Utama)'
                    : 'PDF, JPG, PNG, WEBP • Maks. 15 MB • Sistem Lokal (Offline)';
            }
        }

        modeButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                if (btn.disabled) return;
                applyScanModeUi(btn.dataset.scanModeBtn || 'vision', true);
            });
        });
        applyScanModeUi(selectedScanMode, false);

        const dropzone = document.getElementById('holter-scan-dropzone');
        const fileInput = document.getElementById('holter-scan-file');
        const cameraInput = document.getElementById('holter-scan-camera');
        const openCameraBtn = document.getElementById('holter-open-camera-btn');
        const statusWrap = document.getElementById('holter-scan-status');
        const statusText = document.getElementById('holter-scan-status-text');
        const timerText = document.getElementById('holter-scan-timer');
        const percentText = document.getElementById('holter-scan-percent');
        const progressBar = document.getElementById('holter-scan-progress');
        const resultWrap = document.getElementById('holter-scan-result');
        const resultSummary = document.getElementById('holter-scan-summary');
        const previewBtn = document.getElementById('holter-scan-preview-btn');
        const previewImg = document.getElementById('holter-scan-preview');
        const openPreviewBtn = document.getElementById('holter-scan-open-preview');
        const rawTextPre = document.getElementById('holter-scan-raw');
        const rawToggleBtn = document.getElementById('holter-scan-raw-toggle');
        const rawContainer = document.getElementById('holter-scan-raw-wrap');
        const aiHandwritingBtn = document.getElementById('holter-ai-handwriting-btn');
        const aiHandwritingLabel = document.getElementById('holter-ai-handwriting-label');
        let lastScannedFile = null;

        async function runAiHandwritingAssist() {
            if (!lastScannedFile || !scanUrl || !cloudAiReady || !aiHandwritingBtn) return;
            const prevLabel = aiHandwritingLabel?.textContent || 'Bantu Baca Tulisan & Stempel (AI)';
            aiHandwritingBtn.disabled = true;
            aiHandwritingBtn.classList.add('opacity-60', 'cursor-wait');
            if (aiHandwritingLabel) aiHandwritingLabel.textContent = 'Membaca tulisan & stempel...';

            try {
                const isImg = /^image\/(jpeg|png|webp)$/i.test(lastScannedFile.type) || /\.(jpe?g|png|webp)$/i.test(lastScannedFile.name);
                const uploadFile = isImg ? await optimizeImageForUpload(lastScannedFile) : lastScannedFile;
                const fd = new FormData();
                fd.append('file', uploadFile);
                fd.append('engine_mode', 'vision');
                fd.append('scan_scope', 'handwriting_stamp');

                const res = await fetch(scanUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'X-CSRF-TOKEN': csrfToken,
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json',
                    },
                    body: fd,
                });

                const json = res.ok ? await res.json() : null;
                if (json?.mode === 'ai' && json?.provider !== 'local-python-ocr' && json?.data) {
                    const d = json.data;
                    let updated = 0;
                    if (setTextInput('#obat_rutin', d.obat_rutin)) updated++;
                    if (setTextInput('#alasan_pemeriksaan', d.alasan_pemeriksaan)) updated++;
                    if (setTextInput('#riwayat_medis', d.riwayat_medis)) updated++;
                    if (setTextInput('#medical_findings', d.medical_findings)) updated++;
                    if (setTextInput('#conclusion', d.conclusion)) updated++;
                    if (setTextInput('#suggestion', d.suggestion)) updated++;
                    if (setCustomSelectByValue('nama_dokter', d.nama_dokter)) updated++;
                    if (setTextInput('#jabatan_dokter', d.jabatan_dokter)) updated++;
                    if (setTextInput('#sip_dokter', d.sip_dokter)) updated++;

                    window.rspadToast?.({
                        title: 'Tulisan Dokter & Stempel Terbaca',
                        text: `${updated} kolom catatan/dokter diperbarui (${json.model || 'Vision AI'})`,
                        timer: 3600,
                    });
                } else {
                    window.rspadAlert({
                        illustration: 'notify',
                        tag: 'Vision AI Tidak Tersedia',
                        title: 'Gagal Membaca Tulisan Dokter',
                        text: json?.message || 'Layanan Vision AI sedang sibuk atau mencapai batas kuota. Silakan lengkapi Medical Findings secara manual.',
                        tone: 'amber',
                        confirmTone: 'blue',
                        confirmText: 'Mengerti',
                    });
                }
            } catch (err) {
                console.warn('Gagal menjalankan AI handwriting assist:', err);
                window.rspadAlert({
                    illustration: 'action',
                    tag: 'Koneksi Terputus',
                    title: 'Gagal Menghubungi Vision AI',
                    text: 'Periksa koneksi internet Anda lalu coba lagi.',
                    tone: 'amber',
                    confirmTone: 'blue',
                    confirmText: 'Mengerti',
                });
            } finally {
                aiHandwritingBtn.disabled = false;
                aiHandwritingBtn.classList.remove('opacity-60', 'cursor-wait');
                if (aiHandwritingLabel) aiHandwritingLabel.textContent = prevLabel;
            }
        }

        aiHandwritingBtn?.addEventListener('click', runAiHandwritingAssist);

        // --- Lightbox Zoom Modal ---
        const modal = document.getElementById('holter-preview-modal');
        const modalFilename = document.getElementById('holter-preview-filename');
        const modalStage = document.getElementById('holter-preview-stage');
        const modalImg = document.getElementById('holter-preview-full-img');
        const zoomInBtn = document.getElementById('holter-zoom-in');
        const zoomOutBtn = document.getElementById('holter-zoom-out');
        const zoomResetBtn = document.getElementById('holter-zoom-reset');
        const zoomRotateBtn = document.getElementById('holter-zoom-rotate');
        const zoomLabel = document.getElementById('holter-zoom-label');
        const modalCloseBtn = document.getElementById('holter-preview-close');

        let currentPreviewUrl = null;
        let currentPreviewIsBlob = false;
        let currentPreviewName = '';
        let zoomScale = 1;
        let zoomRotate = 0;
        let panX = 0;
        let panY = 0;
        let isDragging = false;
        let dragStartX = 0;
        let dragStartY = 0;

        function applyPreviewTransform() {
            if (!modalImg) return;
            modalImg.style.transform = `translate(${panX}px, ${panY}px) scale(${zoomScale}) rotate(${zoomRotate}deg)`;
            if (zoomLabel) zoomLabel.textContent = `${Math.round(zoomScale * 100)}%`;
            if (modalStage) {
                modalStage.classList.toggle('cursor-zoom-in', zoomScale <= 1);
                modalStage.classList.toggle('cursor-grab', zoomScale > 1 && !isDragging);
                modalStage.classList.toggle('cursor-grabbing', zoomScale > 1 && isDragging);
            }
        }

        function resetPreviewView() {
            zoomScale = 1;
            zoomRotate = 0;
            panX = 0;
            panY = 0;
            applyPreviewTransform();
        }

        function setZoom(nextScale) {
            zoomScale = Math.min(4, Math.max(0.5, Math.round(nextScale * 100) / 100));
            if (zoomScale <= 1) {
                panX = 0;
                panY = 0;
            }
            applyPreviewTransform();
        }

        function openPreviewModal() {
            if (!modal || !currentPreviewUrl) return;
            modalImg.src = currentPreviewUrl;
            if (modalFilename) modalFilename.textContent = currentPreviewName || 'Pratinjau Dokumen';
            resetPreviewView();
            modal.classList.add('open');
            modal.setAttribute('aria-hidden', 'false');
        }

        function closePreviewModal() {
            if (!modal) return;
            modal.classList.remove('open');
            modal.setAttribute('aria-hidden', 'true');
        }

        previewBtn?.addEventListener('click', openPreviewModal);
        openPreviewBtn?.addEventListener('click', openPreviewModal);
        modalCloseBtn?.addEventListener('click', closePreviewModal);
        zoomInBtn?.addEventListener('click', () => setZoom(zoomScale + 0.35));
        zoomOutBtn?.addEventListener('click', () => setZoom(zoomScale - 0.35));
        zoomResetBtn?.addEventListener('click', resetPreviewView);
        zoomRotateBtn?.addEventListener('click', () => {
            zoomRotate = (zoomRotate + 90) % 360;
            applyPreviewTransform();
        });

        modalStage?.addEventListener('click', (e) => {
            if (e.target === modalStage) closePreviewModal();
        });
        modalStage?.addEventListener('dblclick', (e) => {
            if (e.target === modalImg) {
                if (zoomScale > 1.05) resetPreviewView();
                else setZoom(2.2);
            }
        });
        modalStage?.addEventListener('wheel', (e) => {
            if (!modal?.classList.contains('open')) return;
            e.preventDefault();
            const delta = e.deltaY < 0 ? 0.2 : -0.2;
            setZoom(zoomScale + delta);
        }, { passive: false });

        modalStage?.addEventListener('mousedown', (e) => {
            if (zoomScale <= 1 || e.target !== modalImg) return;
            isDragging = true;
            dragStartX = e.clientX - panX;
            dragStartY = e.clientY - panY;
            modalImg.classList.remove('transition-transform', 'duration-100');
            applyPreviewTransform();
        });
        window.addEventListener('mousemove', (e) => {
            if (!isDragging) return;
            panX = e.clientX - dragStartX;
            panY = e.clientY - dragStartY;
            applyPreviewTransform();
        });
        window.addEventListener('mouseup', () => {
            if (!isDragging) return;
            isDragging = false;
            modalImg?.classList.add('transition-transform', 'duration-100');
            applyPreviewTransform();
        });
        document.addEventListener('keydown', (e) => {
            if (!modal?.classList.contains('open')) return;
            if (e.key === 'Escape') closePreviewModal();
            else if (e.key === '+' || e.key === '=') setZoom(zoomScale + 0.3);
            else if (e.key === '-') setZoom(zoomScale - 0.3);
            else if (e.key === '0') resetPreviewView();
        });

        // --- Realtime Progress Engine ---
        let progressInterval = null;
        let scanStartTime = 0;
        let currentPct = 0;
        let autoEaseMode = false;

        function setProgress(msg, pct) {
            const clamped = Math.min(100, Math.max(5, Math.round(pct)));
            currentPct = Math.max(currentPct, clamped);
            statusWrap.classList.remove('hidden');
            if (msg) statusText.textContent = msg;
            if (percentText) percentText.textContent = `${Math.round(currentPct)}%`;
            progressBar.style.width = `${Math.round(currentPct)}%`;
        }

        function startRealtimeTicker(useServerSteps = false, mode = 'vision') {
            stopRealtimeTicker();
            scanStartTime = performance.now();
            currentPct = 8;
            autoEaseMode = useServerSteps;
            statusWrap.classList.remove('hidden');
            if (timerText) timerText.textContent = '0.0 dtk';
            if (percentText) percentText.textContent = '8%';
            progressBar.style.width = '8%';

            progressInterval = setInterval(() => {
                const elapsedSec = (performance.now() - scanStartTime) / 1000;
                if (timerText) timerText.textContent = `${elapsedSec.toFixed(1)} dtk`;

                if (autoEaseMode) {
                    // Asimptotik halus menuju 90% supaya terasa hidup & realtime
                    const tau = mode === 'local' ? 11.0 : 6.5;
                    const target = Math.min(90, 12 + (1 - Math.exp(-elapsedSec / tau)) * 78);
                    if (target > currentPct) {
                        currentPct = target;
                        if (percentText) percentText.textContent = `${Math.round(currentPct)}%`;
                        progressBar.style.width = `${currentPct.toFixed(1)}%`;
                    }

                    if (mode === 'local') {
                        if (elapsedSec < 2.5) {
                            statusText.textContent = 'Mengirim dokumen ke Sistem Lokal (OpenCV + RapidOCR)...';
                        } else if (elapsedSec < 8.5) {
                            statusText.textContent = 'Meluruskan kertas & meratakan bayangan (OpenCV)...';
                        } else if (elapsedSec < 18.0) {
                            statusText.textContent = 'Membaca kolom metrik Heart Rate, VE & SVE (RapidOCR)...';
                        } else {
                            statusText.textContent = 'Memetakan hasil pembacaan sistem lokal...';
                        }
                    } else {
                        if (elapsedSec < 2.2) {
                            statusText.textContent = 'Mengunggah dokumen ke Vision AI...';
                        } else if (elapsedSec < 6.0) {
                            statusText.textContent = 'Vision AI membaca metrik Heart Rate, VE & SVE...';
                        } else if (elapsedSec < 11.0) {
                            statusText.textContent = 'Mengekstrak identitas, stempel & catatan dokter...';
                        } else {
                            statusText.textContent = 'Menyelesaikan pembacaan dokumen...';
                        }
                    }
                }
            }, 100);
        }

        function stopRealtimeTicker() {
            if (progressInterval) {
                clearInterval(progressInterval);
                progressInterval = null;
            }
            autoEaseMode = false;
        }

        function updatePreviewSource(url, isBlob, fileName) {
            if (currentPreviewUrl && currentPreviewIsBlob && currentPreviewUrl !== url) {
                URL.revokeObjectURL(currentPreviewUrl);
            }
            currentPreviewUrl = url;
            currentPreviewIsBlob = isBlob;
            currentPreviewName = fileName || '';

            if (url) {
                previewImg.src = url;
                previewBtn?.classList.remove('hidden');
                openPreviewBtn?.classList.remove('hidden');
            } else {
                previewBtn?.classList.add('hidden');
                openPreviewBtn?.classList.add('hidden');
            }
        }

        let lastSourceMode = 'file'; // 'file' | 'camera-live' | 'camera-native'

        // --- Live Camera Modal (HP & Laptop WebRTC) ---
        const camModal = document.getElementById('holter-camera-modal');
        const camSubtitle = document.getElementById('holter-camera-subtitle');
        const camDeviceSelect = document.getElementById('holter-camera-device');
        const camTorchBtn = document.getElementById('holter-camera-torch');
        const camSwitchBtn = document.getElementById('holter-camera-switch');
        const camCloseBtn = document.getElementById('holter-camera-close');
        const camVideo = document.getElementById('holter-camera-video');
        const camSnapshotImg = document.getElementById('holter-camera-snapshot');
        const camGuide = document.getElementById('holter-camera-guide');
        const camCoach = document.getElementById('holter-camera-coach');
        const camCoachText = document.getElementById('holter-camera-coach-text');
        const camBtlBox = document.getElementById('holter-camera-btl-box');
        const camBtlGhost = document.getElementById('holter-camera-btl-ghost');
        const camBtlBadge = document.getElementById('holter-camera-btl-badge');
        const camScanline = document.getElementById('holter-camera-scanline');
        const camAutoToggle = document.getElementById('holter-camera-auto-toggle');
        const camAutoLabel = document.getElementById('holter-camera-auto-label');
        const camProgressRing = document.getElementById('holter-camera-progress-ring');
        const camUseLabel = document.getElementById('holter-camera-use-label');
        const camFlashFx = document.getElementById('holter-camera-flash-fx');
        const camLoading = document.getElementById('holter-camera-loading');
        const camErrorWrap = document.getElementById('holter-camera-error');
        const camErrorTitle = document.getElementById('holter-camera-error-title');
        const camErrorMsg = document.getElementById('holter-camera-error-msg');
        const camRetryBtn = document.getElementById('holter-camera-retry');
        const camFallbackBtn = document.getElementById('holter-camera-fallback-btn');
        const camLiveControls = document.getElementById('holter-camera-live-controls');
        const camPreviewControls = document.getElementById('holter-camera-preview-controls');
        const camCaptureBtn = document.getElementById('holter-camera-capture');
        const camNativeBtn = document.getElementById('holter-camera-native-btn');
        const camRetakeBtn = document.getElementById('holter-camera-retake');
        const camUseBtn = document.getElementById('holter-camera-use');

        let cameraStream = null;
        let cameraDevices = [];
        let activeDeviceId = '';
        let currentFacingMode = 'environment';
        let torchEnabled = false;
        let capturedBlob = null;
        let capturedBlobUrl = null;
        let cameraOpenToken = 0;
        let isCameraPreviewMode = false;

        // --- Live Guided BTL Logo Template Matcher (memakai BTL_LOGO_color_RGB_Blue_Logo.png) ---
        const RING_CIRCUMFERENCE = 2 * Math.PI * 31; // 194.78
        const READY_STREAK_TARGET = 5; // ~1.0 detik stabil & pas sebelum auto-jepret
        let autoCaptureEnabled = true;
        let liveAnalyzeTimer = null;
        let autoScanTimeout = null;
        let readyStreak = 0;
        let lastSharpOk = false;
        let prevMotionGrid = null;
        let liveScanCanvas = null;
        let liveScanCtx = null;

        // Multi-scale template BTL Logo yang diekstrak langsung dari file PNG
        let btlTemplates = null;
        let btlTemplateLoading = false;

        function ensureBtlLogoTemplates() {
            if (btlTemplates || btlTemplateLoading) return;
            const logoUrl = camModal?.dataset?.btlLogo;
            if (!logoUrl) return;
            btlTemplateLoading = true;

            const img = new Image();
            img.crossOrigin = 'anonymous';
            img.onload = () => {
                try {
                    const iw = img.naturalWidth || img.width;
                    const ih = img.naturalHeight || img.height;
                    if (!iw || !ih) return;

                    // 1) Gambar logo ke canvas sementara & crop otomatis pinggiran putih/transparan
                    const tmp = document.createElement('canvas');
                    tmp.width = iw;
                    tmp.height = ih;
                    const tctx = tmp.getContext('2d', { willReadFrequently: true });
                    tctx.fillStyle = '#ffffff';
                    tctx.fillRect(0, 0, iw, ih);
                    tctx.drawImage(img, 0, 0, iw, ih);
                    const raw = tctx.getImageData(0, 0, iw, ih).data;

                    let minX = iw, minY = ih, maxX = 0, maxY = 0;
                    for (let y = 0; y < ih; y++) {
                        for (let x = 0; x < iw; x++) {
                            const p = (y * iw + x) * 4;
                            const lum = 0.299 * raw[p] + 0.587 * raw[p + 1] + 0.114 * raw[p + 2];
                            if (lum < 210) {
                                if (x < minX) minX = x;
                                if (x > maxX) maxX = x;
                                if (y < minY) minY = y;
                                if (y > maxY) maxY = y;
                            }
                        }
                    }

                    if (maxX <= minX || maxY <= minY) return;
                    const cropW = maxX - minX + 1;
                    const cropH = maxY - minY + 1;
                    const aspect = cropW / cropH;

                    // 2) Buat 5 skala template normalized berbasis bentuk grayscale (cocok untuk print warna maupun hitam-putih)
                    const widths = [22, 30, 40, 52, 64];
                    const built = [];

                    widths.forEach((tw) => {
                        const th = Math.max(10, Math.round(tw / aspect));
                        const c = document.createElement('canvas');
                        c.width = tw;
                        c.height = th;
                        const cctx = c.getContext('2d', { willReadFrequently: true });
                        cctx.fillStyle = '#ffffff';
                        cctx.fillRect(0, 0, tw, th);
                        cctx.drawImage(tmp, minX, minY, cropW, cropH, 0, 0, tw, th);
                        const d = cctx.getImageData(0, 0, tw, th).data;

                        // Sampling tiap 2 piksel agar matching real-time super cepat (<5ms)
                        const step = 2;
                        const pts = [];
                        let sum = 0;
                        for (let y = 0; y < th; y += step) {
                            for (let x = 0; x < tw; x += step) {
                                const p = (y * tw + x) * 4;
                                const lum = 0.299 * d[p] + 0.587 * d[p + 1] + 0.114 * d[p + 2];
                                const val = 255 - lum; // tinggi pada garis logo BTL, 0 pada latar putih
                                pts.push({ x, y, val, isStroke: val > 75 });
                                sum += val;
                            }
                        }

                        const n = pts.length;
                        if (n < 16) return;
                        const mean = sum / n;
                        let sqSum = 0;
                        const normVals = new Float32Array(n);
                        for (let i = 0; i < n; i++) {
                            const v = pts[i].val - mean;
                            normVals[i] = v;
                            sqSum += v * v;
                        }
                        const denom = Math.sqrt(sqSum);
                        if (denom < 1e-3) return;
                        for (let i = 0; i < n; i++) {
                            normVals[i] /= denom;
                        }

                        built.push({
                            w: tw,
                            h: th,
                            xs: Int16Array.from(pts.map((p) => p.x)),
                            ys: Int16Array.from(pts.map((p) => p.y)),
                            norm: normVals,
                            isStroke: Uint8Array.from(pts.map((p) => (p.isStroke ? 1 : 0))),
                            count: n,
                        });
                    });

                    if (built.length > 0) {
                        btlTemplates = built;
                    }
                } catch (e) {
                    console.warn('Gagal menyiapkan template logo BTL:', e);
                } finally {
                    btlTemplateLoading = false;
                }
            };
            img.onerror = () => {
                btlTemplateLoading = false;
            };
            img.src = logoUrl;
        }

        /**
         * Cocokkan bentuk logo BTL (NCC multi-skala berbasis kontras bentuk, bekerja untuk print warna maupun hitam-putih)
         * di area pojok kiri atas dokumen.
         */
        function matchBtlLogoInTopLeft(scoreMap, grayMap, isBlueMap, isWhiteMap, rw, rh) {
            if (!btlTemplates || btlTemplates.length === 0) {
                return { ncc: 0, strokeBlueRatio: 0, bgWhiteRatio: 0, strokeContrast: 0 };
            }

            // Area pencarian sedikit lebih luas dari kotak target agar toleran gerak tangan
            const sx0 = 0;
            const sy0 = 0;
            const sx1 = Math.min(rw, Math.ceil(rw * 0.46));
            const sy1 = Math.min(rh, Math.ceil(rh * 0.28));

            let bestNcc = -1;
            let bestStrokeBlue = 0;
            let bestBgWhite = 0;
            let bestStrokeContrast = 0;

            for (let tIdx = 0; tIdx < btlTemplates.length; tIdx++) {
                const tpl = btlTemplates[tIdx];
                if (tpl.w >= sx1 - sx0 || tpl.h >= sy1 - sy0) continue;

                const maxX = sx1 - tpl.w;
                const maxY = sy1 - tpl.h;
                const stride = tpl.w >= 40 ? 3 : 2;
                const n = tpl.count;
                const xs = tpl.xs;
                const ys = tpl.ys;
                const norm = tpl.norm;

                for (let oy = sy0; oy <= maxY; oy += stride) {
                    for (let ox = sx0; ox <= maxX; ox += stride) {
                        let sum = 0;
                        let sumSq = 0;
                        let dot = 0;

                        for (let i = 0; i < n; i++) {
                            const v = scoreMap[(oy + ys[i]) * rw + (ox + xs[i])];
                            sum += v;
                            sumSq += v * v;
                            dot += v * norm[i];
                        }

                        const variance = sumSq - (sum * sum) / n;
                        if (variance < 140 * n) continue; // Abaikan area polos/tanpa kontras

                        const ncc = dot / Math.sqrt(variance);
                        if (ncc > bestNcc) {
                            bestNcc = ncc;
                            // Cek warna biru (jika print warna), latar putih, dan kontras tinta gelap vs kertas (untuk print hitam-putih)
                            let strokeTotal = 0;
                            let strokeBlue = 0;
                            let strokeLumSum = 0;
                            let bgTotal = 0;
                            let bgWhite = 0;
                            let bgLumSum = 0;
                            const isStroke = tpl.isStroke;
                            for (let i = 0; i < n; i++) {
                                const idx = (oy + ys[i]) * rw + (ox + xs[i]);
                                if (isStroke[i]) {
                                    strokeTotal++;
                                    strokeLumSum += grayMap[idx];
                                    if (isBlueMap[idx]) strokeBlue++;
                                } else {
                                    bgTotal++;
                                    bgLumSum += grayMap[idx];
                                    if (isWhiteMap[idx]) bgWhite++;
                                }
                            }
                            bestStrokeBlue = strokeTotal > 0 ? strokeBlue / strokeTotal : 0;
                            bestBgWhite = bgTotal > 0 ? bgWhite / bgTotal : 0;
                            const avgStrokeLum = strokeTotal > 0 ? strokeLumSum / strokeTotal : 255;
                            const avgBgLum = bgTotal > 0 ? bgLumSum / bgTotal : 0;
                            bestStrokeContrast = avgBgLum - avgStrokeLum;
                        }
                    }
                }
            }

            return {
                ncc: bestNcc,
                strokeBlueRatio: bestStrokeBlue,
                bgWhiteRatio: bestBgWhite,
                strokeContrast: bestStrokeContrast,
            };
        }

        function clearAutoScanTimeout() {
            if (autoScanTimeout) {
                clearTimeout(autoScanTimeout);
                autoScanTimeout = null;
            }
            if (camUseLabel) camUseLabel.textContent = 'Gunakan Foto & Scan';
        }

        function setShutterRingProgress(ratio) {
            if (!camProgressRing) return;
            const clamped = Math.max(0, Math.min(1, ratio));
            camProgressRing.style.strokeDashoffset = String(RING_CIRCUMFERENCE * (1 - clamped));
        }

        function updateAutoToggleUi() {
            if (!camAutoToggle) return;
            camAutoToggle.classList.toggle('bg-emerald-500/20', autoCaptureEnabled);
            camAutoToggle.classList.toggle('hover:bg-emerald-500/30', autoCaptureEnabled);
            camAutoToggle.classList.toggle('border-emerald-400/40', autoCaptureEnabled);
            camAutoToggle.classList.toggle('text-emerald-300', autoCaptureEnabled);
            camAutoToggle.classList.toggle('bg-white/10', !autoCaptureEnabled);
            camAutoToggle.classList.toggle('hover:bg-white/15', !autoCaptureEnabled);
            camAutoToggle.classList.toggle('border-white/15', !autoCaptureEnabled);
            camAutoToggle.classList.toggle('text-slate-300', !autoCaptureEnabled);
            if (camAutoLabel) {
                camAutoLabel.textContent = autoCaptureEnabled ? 'Auto: ON' : 'Auto: OFF';
            }
        }

        function updateCoachUi(tone, message) {
            // tone: 'idle' | 'warn' | 'ok'
            if (!camCoach) return;
            camCoach.classList.remove(
                'border-white/15', 'bg-slate-950/80',
                'border-amber-400/50', 'bg-amber-950/85',
                'border-emerald-400/60', 'bg-emerald-950/90'
            );

            if (tone === 'ok') {
                camCoach.classList.add('border-emerald-400/60', 'bg-emerald-950/90');
            } else if (tone === 'warn') {
                camCoach.classList.add('border-amber-400/50', 'bg-amber-950/85');
            } else {
                camCoach.classList.add('border-white/15', 'bg-slate-950/80');
            }
            if (camCoachText) camCoachText.textContent = message;
        }

        function updateBtlBoxUi(detected) {
            if (!camBtlBox) return;
            camBtlBox.classList.toggle('border-dashed', !detected);
            camBtlBox.classList.toggle('border-solid', detected);
            camBtlBox.classList.toggle('border-sky-400/85', !detected);
            camBtlBox.classList.toggle('bg-slate-950/35', !detected);
            camBtlBox.classList.toggle('border-emerald-400', detected);
            camBtlBox.classList.toggle('bg-emerald-500/20', detected);
            camBtlGhost?.classList.toggle('opacity-75', !detected);
            camBtlGhost?.classList.toggle('opacity-25', detected);
            camBtlBadge?.classList.toggle('hidden', !detected);
        }

        function resetLiveGuidanceUi() {
            readyStreak = 0;
            lastSharpOk = false;
            prevMotionGrid = null;
            setShutterRingProgress(0);
            if (camGuide) camGuide.dataset.state = 'idle';
            updateBtlBoxUi(false);
            updateCoachUi('idle', 'Posisikan logo BTL pada kotak pojok kiri atas');
            camScanline?.classList.remove('hidden');
        }

        function stopLiveGuidanceLoop() {
            if (liveAnalyzeTimer) {
                clearInterval(liveAnalyzeTimer);
                liveAnalyzeTimer = null;
            }
            readyStreak = 0;
            prevMotionGrid = null;
            setShutterRingProgress(0);
        }

        /**
         * Analisis frame live kamera secara lokal:
         * menolak wajah/kulit, memverifikasi kertas putih A4, mencocokkan bentuk & warna logo BTL
         * menggunakan template asli BTL_LOGO_color_RGB_Blue_Logo.png, fokus, dan kestabilan.
         */
        function analyzeLiveCameraFrame() {
            if (!camVideo || !cameraStream || isCameraPreviewMode || !camModal?.classList.contains('open')) return;
            const vw = camVideo.videoWidth;
            const vh = camVideo.videoHeight;
            if (!vw || !vh || camVideo.readyState < 2) return;

            ensureBtlLogoTemplates();

            const scale = Math.min(1, 360 / Math.max(vw, vh));
            const cw = Math.max(64, Math.round(vw * scale));
            const ch = Math.max(64, Math.round(vh * scale));

            if (!liveScanCanvas) {
                liveScanCanvas = document.createElement('canvas');
                liveScanCtx = liveScanCanvas.getContext('2d', { willReadFrequently: true });
            }
            if (liveScanCanvas.width !== cw || liveScanCanvas.height !== ch) {
                liveScanCanvas.width = cw;
                liveScanCanvas.height = ch;
            }

            liveScanCtx.drawImage(camVideo, 0, 0, cw, ch);
            const imgData = liveScanCtx.getImageData(0, 0, cw, ch).data;

            // Petakan kotak bingkai A4 di layar ke koordinat piksel pada frame video
            let rx0 = Math.floor(cw * 0.08);
            let ry0 = Math.floor(ch * 0.06);
            let rx1 = Math.ceil(cw * 0.92);
            let ry1 = Math.ceil(ch * 0.94);

            if (camGuide) {
                const vRect = camVideo.getBoundingClientRect();
                const gRect = camGuide.getBoundingClientRect();
                if (vRect.width > 20 && vRect.height > 20 && gRect.width > 20 && gRect.height > 20) {
                    const nx0 = Math.max(0, Math.min(0.95, (gRect.left - vRect.left) / vRect.width));
                    const ny0 = Math.max(0, Math.min(0.95, (gRect.top - vRect.top) / vRect.height));
                    const nx1 = Math.max(nx0 + 0.05, Math.min(1, (gRect.right - vRect.left) / vRect.width));
                    const ny1 = Math.max(ny0 + 0.05, Math.min(1, (gRect.bottom - vRect.top) / vRect.height));
                    rx0 = Math.floor(nx0 * cw);
                    ry0 = Math.floor(ny0 * ch);
                    rx1 = Math.ceil(nx1 * cw);
                    ry1 = Math.ceil(ny1 * ch);
                }
            }

            const rw = Math.max(32, rx1 - rx0);
            const rh = Math.max(32, ry1 - ry0);
            const totalPixels = rw * rh;

            const gray = new Float32Array(totalPixels);
            const scoreMap = new Float32Array(totalPixels);
            const isBlueMap = new Uint8Array(totalPixels);
            const isWhiteMap = new Uint8Array(totalPixels);

            let sumLum = 0;
            let glareCount = 0;
            let paperCount = 0;
            let skinCount = 0;
            const quadPaper = [0, 0, 0, 0];
            const quadTotal = [0, 0, 0, 0];

            let brPixels = 0;
            let brBlue = 0;
            let roiBlue = 0;
            let blueSumX = 0;
            let blueSumY = 0;

            const halfW = rw * 0.5;
            const halfH = rh * 0.5;

            for (let y = 0; y < rh; y++) {
                const sy = ry0 + y;
                const rowOffset = sy * cw;
                const ny = y / rh;
                const qRow = y < halfH ? 0 : 2;
                const dstRow = y * rw;
                for (let x = 0; x < rw; x++) {
                    const sx = rx0 + x;
                    const p = (rowOffset + sx) * 4;
                    const r = imgData[p];
                    const g = imgData[p + 1];
                    const b = imgData[p + 2];

                    const lum = 0.299 * r + 0.587 * g + 0.114 * b;
                    const maxC = r > g ? (r > b ? r : b) : (g > b ? g : b);
                    const minC = r < g ? (r < b ? r : b) : (g < b ? g : b);
                    const sat = maxC - minC;

                    const idx = dstRow + x;
                    gray[idx] = lum;
                    sumLum += lum;
                    if (lum > 250) glareCount++;

                    // Deteksi kulit / wajah manusia (tolak otomatis agar wajah tidak pernah lolos)
                    const isSkin = r > 90 && g > 40 && b > 20 && r > g + 8 && r > b + 16 && sat > 18;
                    if (isSkin) skinCount++;

                    // Kertas putih netral (bukan warna kulit/dinding gelap)
                    const isPaper = lum >= 126 && sat < 40 && !isSkin;
                    const qIdx = qRow + (x < halfW ? 0 : 1);
                    quadTotal[qIdx]++;
                    if (isPaper) {
                        paperCount++;
                        quadPaper[qIdx]++;
                        isWhiteMap[idx] = 1;
                    }

                    // Deteksi biru khas logo BTL + peta kontras untuk template matching
                    const isBtlBlue = b > r + 14 && b >= g + 2 && b > 48 && lum < 215;
                    if (isBtlBlue) {
                        isBlueMap[idx] = 1;
                        roiBlue++;
                        blueSumX += x / rw;
                        blueSumY += ny;
                    }

                    // Nilai skor tinggi pada tinta gelap / biru logo BTL, rendah pada kertas putih
                    const blueBoost = b > r ? (b - r) * 1.4 : 0;
                    scoreMap[idx] = Math.min(255, Math.max(0, (255 - lum) + blueBoost));

                    const nx = x / rw;
                    if (nx >= 0.66 && nx <= 0.99 && ny >= 0.80 && ny <= 0.99) {
                        brPixels++;
                        if (isBtlBlue) brBlue++;
                    }
                }
            }

            const meanLum = sumLum / totalPixels;
            const glareRatio = glareCount / totalPixels;
            const paperRatio = paperCount / totalPixels;
            const skinRatio = skinCount / totalPixels;
            const inkThresh = Math.max(66, meanLum - 34);

            // Hitung kepadatan tinta tulisan tercetak di seluruh dokumen
            let inkCount = 0;
            for (let i = 0; i < totalPixels; i++) {
                if (gray[i] < inkThresh) inkCount++;
            }
            const inkRatio = inkCount / totalPixels;
            const quadsOk = quadPaper.reduce((acc, cnt, i) => acc + (quadTotal[i] > 0 && cnt / quadTotal[i] >= 0.36 ? 1 : 0), 0);

            // Ketajaman Laplacian di 70% area tengah dokumen
            const lx0 = Math.max(1, Math.floor(rw * 0.15));
            const lx1 = Math.min(rw - 1, Math.ceil(rw * 0.85));
            const ly0 = Math.max(1, Math.floor(rh * 0.15));
            const ly1 = Math.min(rh - 1, Math.ceil(rh * 0.85));
            let lapSum = 0;
            let lapSqSum = 0;
            let lapCount = 0;

            for (let y = ly0; y < ly1; y++) {
                const row = y * rw;
                for (let x = lx0; x < lx1; x++) {
                    const idx = row + x;
                    const lap = 4 * gray[idx] - gray[idx - 1] - gray[idx + 1] - gray[idx - rw] - gray[idx + rw];
                    lapSum += lap;
                    lapSqSum += lap * lap;
                    lapCount++;
                }
            }
            const meanLap = lapCount > 0 ? lapSum / lapCount : 0;
            const lapVar = lapCount > 0 ? (lapSqSum / lapCount) - (meanLap * meanLap) : 0;

            // Kestabilan gerakan (motion grid 24x24)
            const gridSize = 24;
            const currGrid = new Float32Array(gridSize * gridSize);
            for (let gy = 0; gy < gridSize; gy++) {
                const py = Math.min(rh - 1, Math.floor(((gy + 0.5) / gridSize) * rh));
                const row = py * rw;
                for (let gx = 0; gx < gridSize; gx++) {
                    const px = Math.min(rw - 1, Math.floor(((gx + 0.5) / gridSize) * rw));
                    currGrid[gy * gridSize + gx] = gray[row + px];
                }
            }
            let motionDiff = 0;
            if (prevMotionGrid) {
                for (let i = 0; i < currGrid.length; i++) {
                    motionDiff += Math.abs(currGrid[i] - prevMotionGrid[i]);
                }
                motionDiff /= currGrid.length;
            }
            prevMotionGrid = currGrid;

            // Evaluasi syarat ketat (anti wajah & wajib cocok template Logo BTL)
            const hasFaceOrSkin = skinRatio > 0.12;
            const tooDark = meanLum < 72;
            const tooBright = meanLum > 244 || glareRatio > 0.45;
            const lightOk = !tooDark && !tooBright;

            const paperOk = !hasFaceOrSkin && paperRatio >= 0.50 && inkRatio >= 0.015 && inkRatio <= 0.38 && quadsOk >= 4;

            // Template Matching langsung terhadap bentuk logo BTL_LOGO_color_RGB_Blue_Logo.png (warna & hitam-putih)
            const tplMatch = paperOk
                ? matchBtlLogoInTopLeft(scoreMap, gray, isBlueMap, isWhiteMap, rw, rh)
                : { ncc: 0, strokeBlueRatio: 0, bgWhiteRatio: 0, strokeContrast: 0 };

            const brBlueRatio = brPixels > 0 ? brBlue / brPixels : 0;
            const roiBlueRatio = roiBlue / totalPixels;

            let btlOk = false;
            let btlHint = 'Paskan logo BTL tepat pada bayangan pojok kiri atas';

            if (paperOk) {
                const colorLogoMatch = tplMatch.strokeBlueRatio >= 0.10 && tplMatch.ncc >= 0.33 && tplMatch.bgWhiteRatio >= 0.36;
                const monoLogoMatch = tplMatch.ncc >= 0.38 && tplMatch.bgWhiteRatio >= 0.42 && tplMatch.strokeContrast >= 26;

                if (colorLogoMatch || monoLogoMatch) {
                    btlOk = true;
                } else if (brBlueRatio >= 0.008) {
                    btlHint = 'Kertas terbalik — putar logo BTL ke pojok kiri atas';
                } else if (roiBlueRatio >= 0.003) {
                    const avgBx = blueSumX / roiBlue;
                    const avgBy = blueSumY / roiBlue;
                    if (avgBy > 0.34) {
                        btlHint = 'Geser kamera sedikit ke bawah agar logo BTL masuk kotak';
                    } else if (avgBx > 0.44) {
                        btlHint = 'Geser kamera sedikit ke kanan agar logo BTL masuk kotak';
                    } else {
                        btlHint = 'Paskan logo BTL sesuai bayangan di pojok kiri atas';
                    }
                }
            }

            const sharpOk = lastSharpOk ? lapVar >= 26 : lapVar >= 36;
            lastSharpOk = sharpOk;
            const focusAndLightOk = lightOk && sharpOk;
            const steadyOk = motionDiff < 6.5;

            updateBtlBoxUi(btlOk);

            const allReady = paperOk && btlOk && focusAndLightOk && steadyOk;

            if (allReady) {
                readyStreak = Math.min(READY_STREAK_TARGET, readyStreak + 1);
                if (camGuide) camGuide.dataset.state = 'ready';
                camScanline?.classList.add('hidden');
                setShutterRingProgress(autoCaptureEnabled ? readyStreak / READY_STREAK_TARGET : 1);

                if (autoCaptureEnabled) {
                    if (readyStreak >= READY_STREAK_TARGET) {
                        updateCoachUi('ok', 'Logo BTL cocok! Mengambil foto...');
                        try { navigator.vibrate?.(45); } catch (_) {}
                        captureCameraPhoto({ autoTriggered: true });
                        return;
                    }
                    updateCoachUi('ok', 'Logo BTL cocok — tahan sebentar...');
                } else {
                    updateCoachUi('ok', 'Logo BTL cocok — tekan tombol kamera');
                }
            } else {
                readyStreak = Math.max(0, readyStreak - 2);
                setShutterRingProgress(autoCaptureEnabled ? readyStreak / READY_STREAK_TARGET : 0);
                camScanline?.classList.remove('hidden');
                if (camGuide) camGuide.dataset.state = paperOk ? 'adjust' : 'idle';

                if (hasFaceOrSkin) {
                    updateCoachUi('idle', 'Arahkan kamera ke lembar kertas BTL Holter');
                } else if (tooDark) {
                    updateCoachUi('warn', 'Terlalu gelap — nyalakan Flash atau tambah cahaya');
                } else if (tooBright) {
                    updateCoachUi('warn', 'Terlalu silau — miringkan sedikit agar tidak memantul');
                } else if (!paperOk) {
                    if (paperRatio < 0.50) {
                        updateCoachUi('idle', 'Arahkan kamera ke kertas hasil BTL Holter');
                    } else if (inkRatio < 0.015) {
                        updateCoachUi('warn', 'Terlalu jauh — dekatkan agar tulisan & logo BTL terbaca');
                    } else {
                        updateCoachUi('warn', 'Luruskan seluruh lembar kertas ke dalam bingkai');
                    }
                } else if (!btlOk) {
                    updateCoachUi('warn', btlHint);
                } else if (!sharpOk) {
                    updateCoachUi('warn', 'Masih buram — atur jarak sedikit agar fokus');
                } else if (!steadyOk) {
                    updateCoachUi('warn', 'Tahan posisi kamera, jangan goyang...');
                }
            }
        }

        function startLiveGuidanceLoop() {
            stopLiveGuidanceLoop();
            ensureBtlLogoTemplates();
            resetLiveGuidanceUi();
            liveAnalyzeTimer = setInterval(analyzeLiveCameraFrame, 210);
        }

        function clearCapturedSnapshot() {
            if (capturedBlobUrl) {
                URL.revokeObjectURL(capturedBlobUrl);
                capturedBlobUrl = null;
            }
            capturedBlob = null;
            if (camSnapshotImg) camSnapshotImg.src = '';
        }

        function stopCameraStream() {
            stopLiveGuidanceLoop();
            clearAutoScanTimeout();
            torchEnabled = false;
            updateTorchUi(false, false);
            if (cameraStream) {
                cameraStream.getTracks().forEach((t) => {
                    try { t.stop(); } catch (_) {}
                });
                cameraStream = null;
            }
            if (camVideo) {
                camVideo.srcObject = null;
            }
        }

        function updateTorchUi(supported, active) {
            if (!camTorchBtn) return;
            camTorchBtn.classList.toggle('hidden', !supported);
            camTorchBtn.classList.toggle('bg-amber-400', active);
            camTorchBtn.classList.toggle('text-slate-950', active);
            camTorchBtn.classList.toggle('hover:bg-amber-300', active);
            camTorchBtn.classList.toggle('bg-white/10', !active);
            camTorchBtn.classList.toggle('text-white', !active);
            camTorchBtn.classList.toggle('hover:bg-white/20', !active);
            camTorchBtn.title = active ? 'Matikan Lampu Flash' : 'Nyalakan Lampu Flash';
        }

        function setCameraUiState(state, errTitle = '', errMsg = '') {
            // state: 'loading' | 'live' | 'preview' | 'error'
            isCameraPreviewMode = state === 'preview';
            camLoading?.classList.toggle('hidden', state !== 'loading');
            camErrorWrap?.classList.toggle('hidden', state !== 'error');
            camVideo?.classList.toggle('hidden', state !== 'live');
            camGuide?.classList.toggle('hidden', state !== 'live');
            camCoach?.classList.toggle('hidden', state !== 'live');
            camSnapshotImg?.classList.toggle('hidden', state !== 'preview');
            camLiveControls?.classList.toggle('hidden', state === 'preview');
            camPreviewControls?.classList.toggle('hidden', state !== 'preview');
            if (camCaptureBtn) camCaptureBtn.disabled = state !== 'live';

            if (state === 'live') {
                startLiveGuidanceLoop();
            } else {
                stopLiveGuidanceLoop();
            }

            if (state === 'error') {
                if (camErrorTitle) camErrorTitle.textContent = errTitle || 'Kamera Tidak Dapat Diakses';
                if (camErrorMsg) camErrorMsg.textContent = errMsg || 'Pastikan kamera terhubung dan izin akses kamera di browser diaktifkan.';
            } else if (state === 'preview') {
                if (camSubtitle) camSubtitle.textContent = 'Periksa ketajaman foto sebelum diproses scan';
            } else if (state === 'live') {
                if (camSubtitle) camSubtitle.textContent = 'Posisikan logo BTL di pojok kiri atas — foto otomatis saat pas';
            } else {
                if (camSubtitle) camSubtitle.textContent = 'Menyiapkan perangkat kamera...';
            }
        }

        async function refreshCameraDevices(currentTrack) {
            if (!navigator.mediaDevices?.enumerateDevices) return;
            try {
                const all = await navigator.mediaDevices.enumerateDevices();
                cameraDevices = all.filter((d) => d.kind === 'videoinput');
                const currentSettings = currentTrack?.getSettings?.() || {};
                if (currentSettings.deviceId) {
                    activeDeviceId = currentSettings.deviceId;
                }

                if (camDeviceSelect) {
                    camDeviceSelect.innerHTML = '';
                    cameraDevices.forEach((dev, idx) => {
                        const opt = document.createElement('option');
                        opt.value = dev.deviceId;
                        opt.textContent = dev.label || `Kamera ${idx + 1}`;
                        opt.className = 'bg-slate-900 text-white';
                        if (dev.deviceId === activeDeviceId) opt.selected = true;
                        camDeviceSelect.appendChild(opt);
                    });
                    camDeviceSelect.classList.toggle('hidden', cameraDevices.length <= 1);
                }

                const isCoarsePointer = window.matchMedia?.('(pointer: coarse)')?.matches;
                if (camSwitchBtn) {
                    camSwitchBtn.classList.toggle('hidden', cameraDevices.length <= 1 && !isCoarsePointer);
                }
            } catch (_) {
                // Abaikan jika browser membatasi enumerateDevices
            }
        }

        async function startCameraStream({ deviceId = '', facingMode = 'environment' } = {}) {
            if (!camModal) return;
            const token = ++cameraOpenToken;
            clearCapturedSnapshot();
            stopCameraStream();
            setCameraUiState('loading');

            if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
                setCameraUiState(
                    'error',
                    'Live Kamera & Auto-Scan Membutuhkan HTTPS',
                    `Halaman ini dibuka lewat ${window.location.origin} (HTTP), sehingga browser memblokir fitur panduan bingkai & auto-jepret. Buka lewat HTTPS (mis. ngrok) untuk fitur Live Scan BTL, atau klik "Kamera Bawaan" di bawah.`
                );
                return;
            }

            const buildVideoConstraints = () => {
                if (deviceId) {
                    return {
                        deviceId: { exact: deviceId },
                        width: { ideal: 1920 },
                        height: { ideal: 1080 },
                    };
                }
                return {
                    facingMode: { ideal: facingMode },
                    width: { ideal: 1920 },
                    height: { ideal: 1080 },
                };
            };

            let stream = null;
            try {
                stream = await navigator.mediaDevices.getUserMedia({
                    video: buildVideoConstraints(),
                    audio: false,
                });
            } catch (firstErr) {
                if (firstErr?.name === 'OverconstrainedError' || firstErr?.name === 'NotFoundError') {
                    try {
                        stream = await navigator.mediaDevices.getUserMedia({ video: true, audio: false });
                    } catch (fallbackErr) {
                        handleCameraError(fallbackErr, token);
                        return;
                    }
                } else {
                    handleCameraError(firstErr, token);
                    return;
                }
            }

            // Jika modal sudah ditutup atau permintaan lebih baru berjalan, hentikan stream lama
            if (token !== cameraOpenToken || !camModal.classList.contains('open')) {
                stream.getTracks().forEach((t) => {
                    try { t.stop(); } catch (_) {}
                });
                return;
            }

            cameraStream = stream;
            const videoTrack = stream.getVideoTracks()[0];
            if (camVideo) {
                camVideo.srcObject = stream;
                try {
                    await camVideo.play();
                } catch (_) {}
            }

            const settings = videoTrack?.getSettings?.() || {};
            if (settings.facingMode) {
                currentFacingMode = settings.facingMode;
            }

            // Cek dukungan lampu flash / torch (umumnya kamera belakang HP)
            const caps = typeof videoTrack?.getCapabilities === 'function' ? videoTrack.getCapabilities() : {};
            torchEnabled = false;
            updateTorchUi(Boolean(caps?.torch), false);

            setCameraUiState('live');
            await refreshCameraDevices(videoTrack);
        }

        function handleCameraError(err, token) {
            if (token !== cameraOpenToken) return;
            const name = err?.name || '';
            if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
                setCameraUiState(
                    'error',
                    'Izin Kamera Ditolak',
                    'Aktifkan izin kamera pada ikon gembok di address bar browser Anda, lalu klik Coba Lagi.'
                );
            } else if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
                setCameraUiState(
                    'error',
                    'Kamera Tidak Ditemukan',
                    'Perangkat ini tidak memiliki kamera aktif atau webcam belum terpasang.'
                );
            } else if (name === 'NotReadableError' || name === 'TrackStartError') {
                setCameraUiState(
                    'error',
                    'Kamera Sedang Digunakan',
                    'Kamera sedang dipakai aplikasi lain (mis. Zoom/Meet/Kamera Windows). Tutup aplikasi tersebut lalu coba lagi.'
                );
            } else {
                setCameraUiState(
                    'error',
                    'Gagal Membuka Kamera',
                    err?.message || 'Terjadi kendala saat mengakses kamera perangkat.'
                );
            }
        }

        function openCameraModal() {
            if (!camModal) {
                cameraInput?.click();
                return;
            }

            camModal.classList.add('open');
            camModal.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
            startCameraStream({ deviceId: activeDeviceId, facingMode: currentFacingMode });
        }

        function closeCameraModal() {
            if (!camModal) return;
            cameraOpenToken++;
            stopCameraStream();
            clearCapturedSnapshot();
            camModal.classList.remove('open');
            camModal.setAttribute('aria-hidden', 'true');
            document.body.style.overflow = '';
        }

        function captureCameraPhoto({ autoTriggered = false } = {}) {
            if (!camVideo || !cameraStream || isCameraPreviewMode) return;
            const w = camVideo.videoWidth;
            const h = camVideo.videoHeight;
            if (!w || !h) return;

            stopLiveGuidanceLoop();
            clearAutoScanTimeout();

            // Efek flash singkat saat jepret
            if (camFlashFx) {
                camFlashFx.classList.remove('hidden', 'camera-shutter-flash');
                void camFlashFx.offsetWidth;
                camFlashFx.classList.add('camera-shutter-flash');
                setTimeout(() => camFlashFx.classList.add('hidden'), 280);
            }

            const canvas = document.createElement('canvas');
            canvas.width = w;
            canvas.height = h;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(camVideo, 0, 0, w, h);

            canvas.toBlob((blob) => {
                if (!blob) return;
                clearCapturedSnapshot();
                capturedBlob = blob;
                capturedBlobUrl = URL.createObjectURL(blob);
                if (camSnapshotImg) camSnapshotImg.src = capturedBlobUrl;
                camVideo.pause();
                setCameraUiState('preview');

                // Jika jepret otomatis, langsung proses scan setelah 1.1 detik (tetap bisa klik Foto Ulang untuk membatalkan)
                if (autoTriggered) {
                    if (camSubtitle) camSubtitle.textContent = 'Foto pas terdeteksi! Otomatis memproses scan...';
                    if (camUseLabel) camUseLabel.textContent = 'Memproses Scan...';
                    autoScanTimeout = setTimeout(() => {
                        if (isCameraPreviewMode && capturedBlob) {
                            confirmCameraPhoto();
                        }
                    }, 1100);
                }
            }, 'image/jpeg', 0.92);
        }

        function retakeCameraPhoto() {
            clearAutoScanTimeout();
            clearCapturedSnapshot();
            if (cameraStream && camVideo) {
                camVideo.play().catch(() => {});
                setCameraUiState('live');
            } else {
                startCameraStream({ deviceId: activeDeviceId, facingMode: currentFacingMode });
            }
        }

        function confirmCameraPhoto() {
            clearAutoScanTimeout();
            if (!capturedBlob) return;
            const now = new Date();
            const pad = (n) => String(n).padStart(2, '0');
            const stamp = `${now.getFullYear()}${pad(now.getMonth() + 1)}${pad(now.getDate())}-${pad(now.getHours())}${pad(now.getMinutes())}${pad(now.getSeconds())}`;
            const photoFile = new File([capturedBlob], `holter-kamera-${stamp}.jpg`, {
                type: 'image/jpeg',
                lastModified: Date.now(),
            });

            closeCameraModal();
            processFile(photoFile, 'camera-live');
        }

        updateAutoToggleUi();
        camAutoToggle?.addEventListener('click', () => {
            autoCaptureEnabled = !autoCaptureEnabled;
            readyStreak = 0;
            setShutterRingProgress(0);
            updateAutoToggleUi();
        });

        openCameraBtn?.addEventListener('click', openCameraModal);
        camCloseBtn?.addEventListener('click', closeCameraModal);
        camCaptureBtn?.addEventListener('click', () => captureCameraPhoto({ autoTriggered: false }));
        camRetakeBtn?.addEventListener('click', retakeCameraPhoto);
        camUseBtn?.addEventListener('click', confirmCameraPhoto);
        camRetryBtn?.addEventListener('click', () => startCameraStream({ deviceId: activeDeviceId, facingMode: currentFacingMode }));

        const triggerNativeCameraFallback = () => {
            closeCameraModal();
            cameraInput?.click();
        };
        camFallbackBtn?.addEventListener('click', triggerNativeCameraFallback);
        camNativeBtn?.addEventListener('click', triggerNativeCameraFallback);

        camDeviceSelect?.addEventListener('change', (e) => {
            activeDeviceId = e.target.value || '';
            startCameraStream({ deviceId: activeDeviceId, facingMode: currentFacingMode });
        });

        camSwitchBtn?.addEventListener('click', () => {
            if (cameraDevices.length > 1) {
                const idx = cameraDevices.findIndex((d) => d.deviceId === activeDeviceId);
                const next = cameraDevices[(idx + 1) % cameraDevices.length];
                activeDeviceId = next?.deviceId || '';
                startCameraStream({ deviceId: activeDeviceId });
            } else {
                activeDeviceId = '';
                currentFacingMode = currentFacingMode === 'environment' ? 'user' : 'environment';
                startCameraStream({ facingMode: currentFacingMode });
            }
        });

        camTorchBtn?.addEventListener('click', async () => {
            const track = cameraStream?.getVideoTracks?.()[0];
            if (!track) return;
            try {
                const nextTorch = !torchEnabled;
                await track.applyConstraints({ advanced: [{ torch: nextTorch }] });
                torchEnabled = nextTorch;
                updateTorchUi(true, torchEnabled);
            } catch (_) {
                updateTorchUi(false, false);
            }
        });

        document.addEventListener('keydown', (e) => {
            if (!camModal?.classList.contains('open')) return;
            if (e.key === 'Escape') {
                e.preventDefault();
                closeCameraModal();
            } else if ((e.key === ' ' || e.code === 'Space') && !isCameraPreviewMode && !camCaptureBtn?.disabled) {
                const tag = document.activeElement?.tagName;
                if (tag !== 'SELECT' && tag !== 'BUTTON') {
                    e.preventDefault();
                    captureCameraPhoto();
                }
            }
        });

        window.addEventListener('pagehide', stopCameraStream);

        async function triggerRetake() {
            if (lastSourceMode === 'camera-live') {
                openCameraModal();
            } else if (lastSourceMode === 'camera-native') {
                cameraInput?.click();
            } else {
                fileInput?.click();
            }
        }

        /**
         * Modal Alert Kualitas Foto (menggunakan standar unified rspadAlert)
         */
        function showQualityModal({
            tag = 'Kualitas Foto',
            title = 'Foto Kurang Jelas',
            description = '',
            areas = [],
            tip = 'Posisikan kamera tegak lurus, fokus, dan hindari pantulan cahaya.',
            confirmText = 'Foto / Upload Ulang',
            cancelText = 'Tutup',
            tone = 'amber',
        }) {
            return window.rspadAlert({
                illustration: tone === 'amber' ? 'action' : 'notify',
                tag,
                title,
                text: description,
                areas,
                tip,
                tone,
                confirmTone: 'blue',
                showCancelButton: true,
                confirmText,
                cancelText,
                width: 400,
            });
        }

        async function processFile(file, sourceMode = null) {
            if (!file) return;
            if (sourceMode) lastSourceMode = sourceMode;

            const isPdf = file.type === 'application/pdf' || /\.pdf$/i.test(file.name);
            const isImg = /^image\/(jpeg|png|webp)$/i.test(file.type) || /\.(jpe?g|png|webp)$/i.test(file.name);

            if (!isPdf && !isImg) {
                window.rspadAlert({
                    illustration: 'action',
                    tag: 'Format File',
                    title: 'Format Tidak Didukung',
                    text: 'Unggah file PDF atau gambar berformat JPG, PNG, atau WEBP.',
                    tone: 'amber',
                    confirmTone: 'blue',
                    confirmText: 'Mengerti',
                });
                return;
            }

            // Lapisan 1: Cek cepat kualitas foto (blur / terlalu gelap / resolusi rendah) sebelum diproses
            if (isImg) {
                const qCheck = await assessImageQuality(file);
                if (!qCheck.ok) {
                    const ask = await showQualityModal({
                        tag: 'Deteksi Kualitas Foto',
                        title: 'Foto Terlihat Kurang Jelas',
                        description: qCheck.reasons.join(' '),
                        tip: 'Pastikan kamera fokus, cahaya merata tanpa silau, dan seluruh kertas BTL masuk dalam frame.',
                        confirmText: 'Foto / Pilih Ulang',
                        cancelText: 'Tetap Proses',
                        tone: 'amber',
                    });

                    if (ask.isConfirmed) {
                        if (fileInput) fileInput.value = '';
                        if (cameraInput) cameraInput.value = '';
                        triggerRetake();
                        return;
                    }
                }
            }

            lastScannedFile = file;
            const activeMode = selectedScanMode;
            const shouldUseServerScan = Boolean(scanUrl) && (
                (activeMode === 'vision' && aiEnabled)
                || (activeMode === 'local' && localPythonReady)
            );

            resultWrap.classList.add('hidden');
            rawContainer.classList.add('hidden');
            startRealtimeTicker(shouldUseServerScan, activeMode);

            try {
                let extractedData = null;
                let rawText = '';
                let previewUrl = isImg ? URL.createObjectURL(file) : null;
                let previewIsBlob = isImg;
                let methodLabel = '';
                let fallbackNote = '';

                // 1) Kirim ke backend (Vision AI utama atau Sistem Lokal Python sesuai pilihan user)
                if (shouldUseServerScan) {
                    try {
                        const uploadFile = isImg ? await optimizeImageForUpload(file) : file;
                        const fd = new FormData();
                        fd.append('file', uploadFile);
                        fd.append('engine_mode', activeMode);

                        const res = await fetch(scanUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                'X-CSRF-TOKEN': csrfToken,
                                'X-Requested-With': 'XMLHttpRequest',
                                'Accept': 'application/json',
                            },
                            body: fd,
                        });

                        if (res.ok) {
                            const json = await res.json();
                            if (json.mode === 'ai' && json.data) {
                                extractedData = json.data;
                                rawText = json.raw_text || JSON.stringify(json.data, null, 2);
                                const providerNames = {
                                    gemini: 'Gemini',
                                    groq: 'Groq Vision',
                                    openrouter: 'OpenRouter',
                                    'fallback-ai': 'AI Cadangan',
                                    'local-python-ocr': 'OCR Python Lokal',
                                };
                                const baseProvider = providerNames[json.provider] || 'AI Vision';
                                methodLabel = json.model ? `${baseProvider} · ${json.model}` : baseProvider;
                                if (json.notice) {
                                    fallbackNote = json.notice;
                                }
                                if (isPdf) {
                                    previewUrl = await renderPdfPagePreview(file);
                                    previewIsBlob = false;
                                }
                            } else if (json.message) {
                                fallbackNote = json.message;
                            }
                        } else if (res.status === 419) {
                            fallbackNote = 'Sesi halaman kadaluarsa (419), silakan refresh halaman untuk memakai Gemini';
                        } else if (res.status === 401) {
                            fallbackNote = 'Sesi login berakhir, silakan login ulang';
                        } else {
                            fallbackNote = `Server AI mengembalikan HTTP ${res.status}, beralih ke OCR lokal`;
                        }
                    } catch (fetchErr) {
                        console.warn('Gagal menghubungi endpoint AI scan, beralih ke OCR lokal:', fetchErr);
                        fallbackNote = 'Koneksi ke server AI terputus, beralih ke OCR lokal';
                    }
                }

                // 2) Mode lokal (atau fallback): PDF.js untuk PDF & Tesseract.js untuk Gambar
                if (!extractedData) {
                    autoEaseMode = false;
                    const localRes = isPdf
                        ? await extractFromPdf(file, setProgress)
                        : await extractFromImage(file, setProgress);

                    rawText = localRes.fullText || '';
                    if (!previewUrl && localRes.previewDataUrl) {
                        previewUrl = localRes.previewDataUrl;
                        previewIsBlob = false;
                    }
                    extractedData = parseBtlHolterText(localRes.fullText, localRes.leftText, localRes.rightText);
                    methodLabel = localRes.source === 'pdf-text' ? 'PDF Reader' : 'OCR Lokal';
                }

                const kualitas = extractedData?.kualitas_dokumen || null;
                const statusKualitas = kualitas?.status || null;
                const skorKualitas = typeof kualitas?.skor === 'number' ? kualitas.skor : null;
                const bagianBuram = Array.isArray(kualitas?.bagian_buram) ? kualitas.bagian_buram.filter(Boolean) : [];
                const pesanKualitas = kualitas?.pesan || '';

                autoEaseMode = false;
                setProgress('Mengisi kolom formulir...', 100);
                const filledCount = statusKualitas === 'tidak_terbaca'
                    ? 0
                    : applyExtractedDataToForm(extractedData);

                const totalSec = ((performance.now() - scanStartTime) / 1000).toFixed(1);
                stopRealtimeTicker();

                statusWrap.classList.add('hidden');
                resultWrap.classList.remove('hidden');

                updatePreviewSource(previewUrl, previewIsBlob, file.name);
                rawTextPre.textContent = rawText || '(Tidak ada teks terbaca)';
                if (aiHandwritingBtn && cloudAiReady && lastScannedFile) {
                    aiHandwritingBtn.classList.remove('hidden');
                }

                const noteHtml = fallbackNote
                    ? ` <span class="text-amber-600">(${escapeHtml(fallbackNote)})</span>`
                    : '';
                const safeName = escapeHtml(file.name);

                if (filledCount > 0) {
                    resultSummary.innerHTML = `<span class="font-semibold text-slate-900">${filledCount} kolom</span> terisi otomatis dari <span class="font-medium text-medblue">${safeName}</span> (${methodLabel}, ${totalSec} dtk).${noteHtml}`;
                } else {
                    resultSummary.innerHTML = `File <span class="font-medium text-slate-800">${safeName}</span> kurang jelas / tidak terbaca (${methodLabel}). Silakan foto ulang dengan pencahayaan dan fokus yang lebih baik.${noteHtml}`;
                }

                // Lapisan 2: Alert kualitas dari AI Vision / jumlah field terlalu sedikit
                if (statusKualitas === 'tidak_terbaca' || filledCount < 5) {
                    const retake = await showQualityModal({
                        tag: 'Pembacaan Gagal',
                        title: 'Foto Tidak Dapat Dibaca',
                        description: pesanKualitas || 'Dokumen terlalu buram, gelap, terpotong, atau bukan lembar hasil BTL Holter ECG.',
                        tip: 'Ambil foto ulang dari posisi tegak lurus dengan pencahayaan terang dan fokus tajam.',
                        confirmText: 'Foto / Upload Ulang',
                        cancelText: 'Tutup',
                        tone: 'amber',
                    });
                    if (retake.isConfirmed) triggerRetake();
                } else if (statusKualitas === 'kurang_jelas' || (skorKualitas !== null && skorKualitas < 75)) {
                    const retake = await showQualityModal({
                        tag: 'Perlu Pemeriksaan Ulang',
                        title: 'Sebagian Foto Kurang Jelas',
                        description: pesanKualitas || `${filledCount} kolom berhasil terisi, namun beberapa bagian terlihat kurang tajam.`,
                        areas: bagianBuram,
                        tip: 'Anda bisa memfoto ulang agar lebih akurat atau langsung mengecek kolom yang terisi.',
                        confirmText: 'Foto / Upload Ulang',
                        cancelText: 'Periksa Manual',
                        tone: 'blue',
                    });
                    if (retake.isConfirmed) triggerRetake();
                } else {
                    window.rspadToast?.({
                        title: 'Scan Selesai & Berhasil Diisi',
                        text: `${filledCount} kolom terisi otomatis (${totalSec} dtk)`,
                        timer: 3400,
                    });
                }
            } catch (err) {
                console.error(err);
                stopRealtimeTicker();
                statusWrap.classList.add('hidden');
                window.rspadAlert({
                    illustration: 'action',
                    tag: 'Terjadi Kesalahan',
                    title: 'Gagal Membaca File',
                    text: err.message || 'Terjadi kesalahan saat memproses dokumen.',
                    tone: 'danger',
                    confirmTone: 'blue',
                    confirmText: 'Mengerti',
                });
            } finally {
                if (fileInput) fileInput.value = '';
                if (cameraInput) cameraInput.value = '';
            }
        }

        fileInput?.addEventListener('change', (e) => processFile(e.target.files?.[0], 'file'));
        cameraInput?.addEventListener('change', (e) => processFile(e.target.files?.[0], 'camera-native'));

        rawToggleBtn?.addEventListener('click', () => {
            const hidden = rawContainer.classList.toggle('hidden');
            rawToggleBtn.textContent = hidden ? 'Detail' : 'Tutup';
        });

        // Drag & Drop support pada seluruh card
        if (box) {
            ['dragenter', 'dragover'].forEach((ev) => {
                box.addEventListener(ev, (e) => {
                    e.preventDefault();
                    box.classList.add('border-medblue', 'ring-2', 'ring-medblue/15');
                    dropzone?.classList.add('bg-sky-50/40');
                });
            });
            ['dragleave', 'drop'].forEach((ev) => {
                box.addEventListener(ev, (e) => {
                    e.preventDefault();
                    box.classList.remove('border-medblue', 'ring-2', 'ring-medblue/15');
                    dropzone?.classList.remove('bg-sky-50/40');
                });
            });
            box.addEventListener('drop', (e) => {
                const file = e.dataTransfer?.files?.[0];
                if (file) processFile(file, 'file');
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initHolterScanner);
    } else {
        initHolterScanner();
    }
})();
