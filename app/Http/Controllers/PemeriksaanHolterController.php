<?php

namespace App\Http\Controllers;

use App\Http\Requests\SimpanPemeriksaanHolterRequest;
use App\Models\Dokter;
use App\Models\PemeriksaanHolter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

class PemeriksaanHolterController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = PemeriksaanHolter::query()->latest('tanggal_tes');

        if ($request->filled('search')) {
            $cari = $request->search;
            $query->where(function ($q) use ($cari) {
                $q->where('nama_pasien', 'like', "%{$cari}%")
                  ->orWhere('no_rm', 'like', "%{$cari}%");
            });
        }

        $dataHolter = $query->paginate(10)->withQueryString();

        return view('kardiologi.holter.index', compact('dataHolter'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $metrik = PemeriksaanHolter::defaultRingkasanMesin();
        $daftarDokter = Dokter::aktif()->orderBy('nama')->get();

        return view('kardiologi.holter.create', compact('metrik', 'daftarDokter'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(SimpanPemeriksaanHolterRequest $request)
    {
        $data = $this->siapkanDataDokter($request->validated());
        $data['durasi_rekam'] = PemeriksaanHolter::hitungDurasi(
            $data['waktu_mulai'],
            $data['waktu_selesai']
        );
        $data['ringkasan_mesin'] = array_replace_recursive(
            PemeriksaanHolter::defaultRingkasanMesin(),
            $data['ringkasan_mesin'] ?? []
        );

        PemeriksaanHolter::create($data);

        return redirect()
            ->route('kardiologi.holter.index')
            ->with('success', 'Data pemeriksaan Holter ECG berhasil disimpan.');
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(PemeriksaanHolter $holter)
    {
        $metrik = array_replace_recursive(
            PemeriksaanHolter::defaultRingkasanMesin(),
            $holter->ringkasan_mesin ?? []
        );
        $daftarDokter = Dokter::aktif()->orderBy('nama')->get();

        return view('kardiologi.holter.edit', compact('holter', 'metrik', 'daftarDokter'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(SimpanPemeriksaanHolterRequest $request, PemeriksaanHolter $holter)
    {
        $data = $this->siapkanDataDokter($request->validated());
        $data['durasi_rekam'] = PemeriksaanHolter::hitungDurasi(
            $data['waktu_mulai'],
            $data['waktu_selesai']
        );
        $data['ringkasan_mesin'] = array_replace_recursive(
            PemeriksaanHolter::defaultRingkasanMesin(),
            $data['ringkasan_mesin'] ?? []
        );

        $holter->update($data);

        return redirect()
            ->route('kardiologi.holter.index')
            ->with('success', 'Data pemeriksaan Holter ECG berhasil diperbarui.');
    }

    private function siapkanDataDokter(array $data): array
    {
        if (!empty($data['dokter_id'])) {
            $dokter = Dokter::find($data['dokter_id']);
            if ($dokter) {
                $data['nama_dokter'] = $dokter->nama;
                if (blank($data['jabatan_dokter'] ?? null)) {
                    $data['jabatan_dokter'] = $dokter->jabatan;
                }
                if (blank($data['sip_dokter'] ?? null)) {
                    $data['sip_dokter'] = $dokter->sip;
                }
            }
        }

        return $data;
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(PemeriksaanHolter $holter)
    {
        $holter->delete();

        return redirect()
            ->route('kardiologi.holter.index')
            ->with('success', 'Data pemeriksaan Holter ECG berhasil dihapus.');
    }

    public function cetak(PemeriksaanHolter $holter)
    {
        $metrik = array_replace_recursive(
            PemeriksaanHolter::defaultRingkasanMesin(),
            $holter->ringkasan_mesin ?? []
        );

        return view('kardiologi.holter.cetak', compact('holter', 'metrik'));
    }

    /**
     * Ekstraksi otomatis hasil BTL Holter ECG dari file PDF atau gambar (foto/scan)
     * menggunakan Gemini Vision API jika GEMINI_API_KEY tersedia; jika belum dikonfigurasi,
     * mengembalikan mode fallback agar browser menjalankan PDF.js + Tesseract OCR lokal.
     */
    public function scan(Request $request): JsonResponse
    {
        @set_time_limit(120);

        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:15360'],
            'engine_mode' => ['nullable', 'in:vision,local'],
            'scan_scope' => ['nullable', 'in:full,handwriting_stamp'],
        ], [
            'file.required' => 'Pilih file PDF atau gambar hasil Holter terlebih dahulu.',
            'file.mimes' => 'Format file harus PDF, JPG, JPEG, PNG, atau WEBP.',
            'file.max' => 'Ukuran file maksimal 15 MB.',
        ]);

        $requestedMode = (string) $request->input('engine_mode', 'vision');
        $scanScope = (string) $request->input('scan_scope', 'full');
        $preferLocalOnly = $requestedMode === 'local' && $scanScope !== 'handwriting_stamp';

        $geminiEnabled = (bool) config('services.gemini.enabled', true);
        $geminiApiKeys = array_values(array_unique(array_filter(array_merge(
            (array) config('services.gemini.api_keys', []),
            [(string) config('services.gemini.api_key', '')]
        ))));

        $groqEnabled = (bool) config('services.groq.enabled', true);
        $groqBaseUrl = (string) config('services.groq.base_url', 'https://api.groq.com/openai/v1');
        $groqApiKey = (string) config('services.groq.api_key', '');
        $groqModels = (array) config('services.groq.models', []);
        $hasGroq = $groqEnabled && filled($groqBaseUrl) && filled($groqApiKey) && !empty($groqModels);

        $openRouterEnabled = (bool) config('services.openrouter.enabled', true);
        $openRouterBaseUrl = (string) config('services.openrouter.base_url', 'https://openrouter.ai/api/v1');
        $openRouterApiKey = (string) config('services.openrouter.api_key', '');
        $openRouterModels = (array) config('services.openrouter.models', []);
        $hasOpenRouter = $openRouterEnabled && filled($openRouterBaseUrl) && filled($openRouterApiKey) && !empty($openRouterModels);

        $fallbackBaseUrl = (string) config('services.ai_fallback.base_url', '');
        $fallbackApiKey = (string) config('services.ai_fallback.api_key', '');
        $fallbackModel = (string) config('services.ai_fallback.model', '');
        $hasFallbackAi = filled($fallbackBaseUrl) && filled($fallbackApiKey) && filled($fallbackModel);

        $hasGemini = !$preferLocalOnly && $geminiEnabled && !empty($geminiApiKeys);
        $hasGroq = !$preferLocalOnly && $hasGroq;
        $hasOpenRouter = !$preferLocalOnly && $hasOpenRouter;
        $hasFallbackAi = !$preferLocalOnly && $hasFallbackAi;
        $hasCloudAi = $hasGemini || $hasGroq || $hasOpenRouter || $hasFallbackAi;

        $localOcrEnabled = (bool) config('services.local_ocr.enabled', true);
        $localOcrHttpUrl = (string) config('services.local_ocr.http_url', '');
        $localOcrScript = (string) config('services.local_ocr.script', base_path('python/holter_ocr/holter_ocr.py'));
        $hasLocalPythonOcr = $localOcrEnabled && (filled($localOcrHttpUrl) || is_file($localOcrScript));

        if (!$hasCloudAi && !$hasLocalPythonOcr) {
            return response()->json([
                'mode' => 'fallback',
                'message' => $preferLocalOnly
                    ? 'Menggunakan pembacaan sistem lokal browser (PDF.js / OCR).'
                    : 'Menggunakan pembacaan lokal (PDF.js / OCR browser).',
            ]);
        }

        $file = $request->file('file');
        $mimeType = $file->getMimeType() ?: 'application/octet-stream';
        $base64 = base64_encode(file_get_contents($file->getRealPath()));
        $primaryModel = (string) config('services.gemini.model', 'gemini-3.5-flash');
        $configuredFallbacks = (array) config('services.gemini.fallback_models', []);
        $geminiTimeout = (int) config('services.gemini.timeout', 25);
        $autoDiscover = (bool) config('services.gemini.auto_discover', true);
        $daftarDokterList = Dokter::aktif()->orderBy('nama')->pluck('nama')->values()->all();
        $daftarNamaDokter = implode('; ', $daftarDokterList);

        // Rantai fallback model yang dapat diatur lewat .env (GEMINI_MODEL & GEMINI_FALLBACK_MODELS)
        $modelCandidates = array_values(array_unique(array_filter(array_merge(
            [$primaryModel],
            $configuredFallbacks
        ))));

        $prompt = <<<PROMPT
Anda adalah sistem ekstraksi data medis BTL CardioPoint Holter ECG (RSPAD Gatot Soebroto).
Baca dokumen (PDF atau foto/scan kertas hasil pemeriksaan BTL CardioPoint Holter ECG, termasuk tulisan tangan dokter dan stempel dokter) lalu ekstrak ke dalam JSON valid SAJA tanpa markdown atau penjelasan tambahan.

Struktur khas kertas BTL CardioPoint RSPAD:
- Kiri atas: Logo BTL, baris 1 = nama pasien, baris 2 = ID (no_rm), Born (DD/MM/YYYY) + (Male/Female umur), baris 3 = Test Date (DD/MM/YYYY HH:MM:SS), PCM (pacemaker).
- 3 kotak atas: "Patient Info" (Sex, Weight, Height, Smoker, Pacemaker), "Recording Info" (Start, End, Duration, Leads, Signal Quality), "Operating staff" (Physician, Technician).
- 3 kotak di bawahnya (sering tulisan tangan): "Medications" -> obat_rutin, "Reason for admission" -> alasan_pemeriksaan, "Medical history" -> riwayat_medis.
- Kotak besar berlabel "Conclusion" berisi 2 kolom metrik mesin:
  * Kiri: Heart Rate (Beats total, paced %, HR max/min, HR Avg dengan simbol Ø, Sinus HR Max/Min, HR Avg Awake/Sleep, Circadian index, Tachy/Brady), Pauses (RR Max, Pauses >2000ms), Atrial fibrilation / Flutter, Bradycardia (Slowest & Longest dengan Ø bpm dan waktu/durasi HH:MM:SS), ST (ST Elevation Max + lead, ST Depression Max + lead).
  * Kanan: Ventricular Ectopy (V Total + %, V/Hour Max, V Tach Episodes/Fastest, V Sequence Longest, Triplets/Runs, Couplets, Bigeminy format "68 Σ 272 beats" -> bigeminy_ep=68 & bigeminy_beats=272, Trigeminy format "46 Σ 117 beats" -> trigeminy_ep=46 & trigeminy_beats=117), Supraventricular Ectopy (S All + %, SV Tach Episodes/Fastest, S Sequence Longest, Triplets/Runs, Couplets).
- Stempel + tanda tangan (TTD) dokter di kanan bawah (di bawah Supraventricular Ectopy): biasanya berupa stempel tinta biru/berwarna yang TERTIMPA coretan tanda tangan pulpen hitam. Baca teks stempel DI BAWAH coretan tanda tangan tersebut dengan teliti: nama lengkap + gelar (nama_dokter), jabatan/subspesialis (jabatan_dokter, misal "Konsultan Intervensi dan Aritmia"), dan nomor SIP lengkap (sip_dokter, misal "SIP.48/B ..."). Jika di Operating staff Physician hanya tertulis "BTL", AMBIL nama_dokter, jabatan_dokter, dan sip_dokter dari stempel dokter tersebut!
- Bagian paling bawah berlabel "Medical Findings" (FORMAT TIAP DOKTER BISA BERBEDA — JANGAN DIPAKSA SERAGAM):
  * Dokter sering menulis tangan dalam bahasa Inggris/Indonesia dengan istilah kardiologi (contoh: Basic rhythm, sinus rhythm, chronotropic competence, AV node conduction, tachy/brady episode, infrequent/frequent PVC/PAC, RVOT, bigeminy, trigeminy, ST-T changes, OMT, ablasi, palpitation, simbol "∅" / "0" = tidak ada).
  * HANYA isi field "conclusion" jika dokter BENAR-BENAR menulis judul/label "Conclusion", "Kesimpulan", atau "Kesan" di dalam area Medical Findings. (PENTING: "conclusion" adalah kesimpulan klinis tulisan dokter di bagian bawah, BUKAN judul kotak tabel metrik di tengah halaman.)
  * HANYA isi field "suggestion" jika dokter BENAR-BENAR menulis judul/label "Suggestion", "Saran", atau "Anjuran" di dalam area Medical Findings.
  * Jika dokter menulis seluruh temuan dalam satu catatan bebas (baik sisi kiri saja maupun melebar ke kanan) TANPA menulis judul "Conclusion" atau "Suggestion", masukkan SELURUH catatan dokter tersebut ke field "medical_findings", dan isi "conclusion": null serta "suggestion": null!
- Footer paling bawah: info software/perangkat BTL CardioPoint -> info_perangkat.

Daftar dokter yang terdaftar di database sistem (HANYA gunakan penulisan dari daftar ini jika NAMA ORANG-nya benar-benar sama dengan dokter di dokumen; JANGAN mengganti ke dokter lain hanya karena gelarnya mirip—jika tidak ada di daftar, tulis persis seperti di stempel dokumen):
{$daftarNamaDokter}

Kembalikan JSON dengan struktur persis berikut (isi null jika tidak ditemukan):
{
  "kualitas_dokumen": {
    "status": "jelas | kurang_jelas | tidak_terbaca",
    "skor": 95,
    "bagian_buram": [],
    "pesan": null
  },
  "no_rm": null,
  "nama_pasien": null,
  "tanggal_lahir": "YYYY-MM-DD atau null",
  "jenis_kelamin": "L atau P atau null",
  "berat_badan": null,
  "tinggi_badan": null,
  "perokok": "Tidak | Ya | Tidak Diketahui | null",
  "pacemaker": null,
  "obat_rutin": null,
  "alasan_pemeriksaan": null,
  "riwayat_medis": null,
  "tanggal_tes": "YYYY-MM-DD HH:MM atau null",
  "waktu_mulai": "YYYY-MM-DD HH:MM atau null",
  "waktu_selesai": "YYYY-MM-DD HH:MM atau null",
  "jumlah_lead": null,
  "kualitas_sinyal": null,
  "nama_teknisi": null,
  "info_perangkat": null,
  "nama_dokter": null,
  "jabatan_dokter": null,
  "sip_dokter": null,
  "medical_findings": null,
  "conclusion": null,
  "suggestion": null,
  "ringkasan_mesin": {
    "hr": {
      "beats_total": null,
      "paced_pct": null,
      "hr_max": null,
      "hr_min": null,
      "hr_avg": null,
      "sinus_max": null,
      "sinus_min": null,
      "avg_awake": null,
      "avg_sleep": null,
      "tachy_pct": null,
      "brady_pct": null,
      "circadian_index": null
    },
    "pauses": {
      "rr_max_ms": null,
      "pauses_gt_2000ms": null
    },
    "af": {
      "af_total": null,
      "af_hr_max": null,
      "af_longest": null
    },
    "bradycardia": {
      "slowest_bpm": null,
      "slowest_time": null,
      "longest_bpm": null,
      "longest_duration": null
    },
    "st": {
      "elevation_max_mv": null,
      "elevation_lead": null,
      "depression_max_mv": null,
      "depression_lead": null
    },
    "ve": {
      "v_total": null,
      "v_total_pct": null,
      "v_hour_max": null,
      "vtach_episodes": null,
      "vtach_fastest": null,
      "v_seq_longest": null,
      "triplets_runs": null,
      "couplets": null,
      "bigeminy_ep": null,
      "bigeminy_beats": null,
      "trigeminy_ep": null,
      "trigeminy_beats": null
    },
    "sve": {
      "s_all": null,
      "s_all_pct": null,
      "svtach_episodes": null,
      "svtach_fastest": null,
      "s_seq_longest": null,
      "triplets_runs": null,
      "couplets": null
    }
  }
}

Aturan format nilai:
- Semua tanggal pada kertas BTL menggunakan format DD/MM/YYYY (contoh: 04/05/1981 -> "1981-05-04", 09/12/2026 11:27 -> "2026-12-09 11:27").
- Field angka murni (hr_max, hr_min, hr_avg, sinus_max, sinus_min, avg_awake, avg_sleep, pauses_gt_2000ms, af_hr_max, slowest_bpm, longest_bpm, jumlah_lead, kualitas_sinyal, berat_badan, tinggi_badan, bigeminy_ep, bigeminy_beats, trigeminy_ep, trigeminy_beats): angka saja tanpa simbol Ø/bpm/%.
- Field persentase (paced_pct, tachy_pct, brady_pct, v_total_pct, s_all_pct): PERTAHANKAN simbol "<" dan "%" persis seperti tercetak (contoh: "0%", "5%", "10%", "<1%", JANGAN hilangkan "<" atau "%").
- Untuk beats_total dan rr_max_ms: simpan dengan pemisah spasi seperti tercetak (contoh: "109 680", "1 560").
- Untuk triplets_runs & couplets: simpan seperti "0 Σ 0 beats".
- Untuk medical_findings, conclusion, suggestion: pertahankan baris baru ("\n") untuk setiap poin/bullet sesuai tulisan pada kertas.
- Untuk jenis_kelamin: "Male"/"Laki-laki" -> "L", "Female"/"Perempuan" -> "P".
- Penilaian kualitas_dokumen (WAJIB jujur menilai keterbacaan foto/dokumen):
  * "jelas" (skor 80-100): seluruh angka metrik utama & identitas terbaca jelas. bagian_buram=[], pesan=null.
  * "kurang_jelas" (skor 40-79): sebagian area blur/buram, gelap, terkena silau/flash, terpotong, atau meragukan. Sebutkan nama bagiannya di bagian_buram (misal ["Heart Rate", "Tulisan tangan Medical Findings"]) dan beri pesan singkat agar dicek atau difoto ulang.
  * "tidak_terbaca" (skor 0-39): foto terlalu blur/buram, sangat gelap, terpotong parah, atau bukan lembar hasil Holter ECG. Beri pesan jelas untuk memfoto ulang.
- Jangan mengarang nilai; jika kosong atau tidak terbaca jelas, isi null saja.
PROMPT;

        if ($scanScope === 'handwriting_stamp') {
            $prompt = <<<PROMPT
Anda adalah sistem pembacaan tulisan tangan dokter kardiologi & stempel dokter pada lembar BTL CardioPoint Holter ECG (RSPAD Gatot Soebroto).
FOKUS HANYA membaca bagian tulisan tangan dokter dan stempel di bawah tanda tangan (TTD), lalu kembalikan JSON valid SAJA tanpa markdown atau penjelasan tambahan.

Yang WAJIB Anda periksa dengan sangat teliti:
1. Tiga kotak catatan di atas tabel metrik:
   - "Medications" -> obat_rutin
   - "Reason for admission" -> alasan_pemeriksaan (mis. "Palpitation", "Syncope", "Dizziness", dll.)
   - "Medical history" -> riwayat_medis (mis. "Post ablasi PVC (4%) from anterior RVOT", dll.)
2. Stempel + Tanda Tangan (TTD) dokter di kanan bawah (di bawah kotak Supraventricular Ectopy):
   - Teks stempel (biasanya tinta biru/berwarna) sering tertimpa coretan tanda tangan (TTD) pulpen hitam. Abaikan coretan TTD hitam dan baca teks stempel di bawahnya secara lengkap & presisi:
     * nama_dokter: nama lengkap beserta gelar sesuai stempel (cocokkan ke daftar dokter terdaftar HANYA jika nama orangnya benar-benar sama).
     * jabatan_dokter: jabatan/subspesialis (mis. "Konsultan Intervensi dan Aritmia").
     * sip_dokter: nomor SIP lengkap pada baris paling bawah stempel.
3. Kotak "Medical Findings" di bagian paling bawah (FORMAT TIAP DOKTER BISA BERBEDA):
   - Baca tulisan tangan sambung kardiologi dengan konteks medis akurat (contoh istilah umum: Basic rhythm, sinus rhythm, chronotropic competence, AV node conduction, tachy episode, brady episode, PVC, PAC, RVOT, LVOT, lateral mid/apex, bigeminy, trigeminy, ST-T changes, OMT, evaluate cardiac function, exclude ischemic and metabolic factor, simbol ∅/⊖ = 0 / tidak ada).
   - HANYA isi "conclusion" jika dokter BENAR-BENAR menulis judul "Conclusion" / "Kesimpulan" / "Kesan".
   - HANYA isi "suggestion" jika dokter BENAR-BENAR menulis judul "Suggestion" / "Saran" / "Anjuran".
   - Jika dokter menulis semua temuan secara bebas TANPA judul Conclusion/Suggestion, masukkan SEMUA catatan ke "medical_findings" dan isi "conclusion": null, "suggestion": null!

Daftar dokter terdaftar di database sistem:
{$daftarNamaDokter}

Kembalikan JSON dengan struktur persis berikut (isi null jika kosong/tidak ada):
{
  "kualitas_dokumen": {
    "status": "jelas | kurang_jelas | tidak_terbaca",
    "skor": 90,
    "bagian_buram": [],
    "pesan": null
  },
  "obat_rutin": null,
  "alasan_pemeriksaan": null,
  "riwayat_medis": null,
  "nama_dokter": null,
  "jabatan_dokter": null,
  "sip_dokter": null,
  "medical_findings": null,
  "conclusion": null,
  "suggestion": null
}
PROMPT;
        }

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt],
                        [
                            'inline_data' => [
                                'mime_type' => $mimeType,
                                'data' => $base64,
                            ],
                        ],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.1,
                'responseMimeType' => 'application/json',
            ],
        ];

        $lastError = 'Tidak ada respons dari layanan AI Vision';

        // Lapis 1: Multi-Model Google Gemini Free Tier (mendukung multi-key & auto-cooldown)
        if ($hasGemini) {
            foreach ($geminiApiKeys as $apiKey) {
                $geminiResult = $this->tryGeminiModels($modelCandidates, $apiKey, $payload, $geminiTimeout);
                if ($geminiResult['ok']) {
                    return response()->json([
                        'mode' => 'ai',
                        'provider' => 'gemini',
                        'model' => $geminiResult['model'],
                        'data' => $geminiResult['data'],
                        'raw_text' => $geminiResult['raw_text'],
                    ]);
                }

                $lastError = $geminiResult['error'];

                // Jika ada model 404/deprecated atau terkena limit 429 dan bukan error API key,
                // coba auto-discover model Vision aktif lain dari ListModels (di-cache 6 jam).
                if (
                    $autoDiscover
                    && ($geminiResult['has_not_found'] || $geminiResult['has_rate_limit'])
                    && !$geminiResult['invalid_api_key']
                ) {
                    $discoveredModels = array_values(array_diff(
                        $this->discoverActiveGeminiFlashModels($apiKey),
                        $modelCandidates
                    ));

                    if (!empty($discoveredModels)) {
                        $retryResult = $this->tryGeminiModels(
                            array_slice($discoveredModels, 0, 5),
                            $apiKey,
                            $payload,
                            $geminiTimeout
                        );

                        if ($retryResult['ok']) {
                            return response()->json([
                                'mode' => 'ai',
                                'provider' => 'gemini',
                                'model' => $retryResult['model'],
                                'data' => $retryResult['data'],
                                'raw_text' => $retryResult['raw_text'],
                            ]);
                        }

                        $lastError = $retryResult['error'];
                    }
                }
            }
        }

        // Lapis 2: Groq Vision API (Free Tier super cepat untuk gambar JPG/PNG/WEBP)
        if ($hasGroq && str_starts_with($mimeType, 'image/')) {
            $groqResult = $this->tryOpenAiCompatibleModels(
                'groq',
                $groqBaseUrl,
                $groqApiKey,
                $groqModels,
                $prompt,
                $mimeType,
                $base64,
                (int) config('services.groq.timeout', 25)
            );

            if ($groqResult['ok']) {
                return response()->json([
                    'mode' => 'ai',
                    'provider' => 'groq',
                    'model' => $groqResult['model'],
                    'data' => $groqResult['data'],
                    'raw_text' => $groqResult['raw_text'],
                ]);
            }

            $lastError = $groqResult['error'];
        }

        // Lapis 3: OpenRouter Vision API (Free Tier cadangan multi-model untuk gambar)
        if ($hasOpenRouter && str_starts_with($mimeType, 'image/')) {
            $openRouterResult = $this->tryOpenAiCompatibleModels(
                'openrouter',
                $openRouterBaseUrl,
                $openRouterApiKey,
                $openRouterModels,
                $prompt,
                $mimeType,
                $base64,
                (int) config('services.openrouter.timeout', 30),
                [
                    'HTTP-Referer' => (string) config('app.url', 'http://localhost'),
                    'X-Title' => (string) config('app.name', 'Kardiologi RSPAD'),
                ]
            );

            if ($openRouterResult['ok']) {
                return response()->json([
                    'mode' => 'ai',
                    'provider' => 'openrouter',
                    'model' => $openRouterResult['model'],
                    'data' => $openRouterResult['data'],
                    'raw_text' => $openRouterResult['raw_text'],
                ]);
            }

            $lastError = $openRouterResult['error'];
        }

        // Lapis 4: Provider AI cadangan kustom (OpenAI-compatible: Ollama lokal, OpenAI, vLLM, dll)
        if ($hasFallbackAi && str_starts_with($mimeType, 'image/')) {
            $fallbackResult = $this->tryOpenAiCompatibleModels(
                'fallback-ai',
                $fallbackBaseUrl,
                $fallbackApiKey,
                [$fallbackModel],
                $prompt,
                $mimeType,
                $base64,
                (int) config('services.ai_fallback.timeout', 30)
            );

            if ($fallbackResult['ok']) {
                return response()->json([
                    'mode' => 'ai',
                    'provider' => 'fallback-ai',
                    'model' => $fallbackResult['model'],
                    'data' => $fallbackResult['data'],
                    'raw_text' => $fallbackResult['raw_text'],
                ]);
            }

            $lastError = $fallbackResult['error'];
        }

        // Lapis 5: OCR Lokal Python (OpenCV + RapidOCR + Spatial Parser — 100% offline, tanpa limit)
        if ($hasLocalPythonOcr) {
            $localPyResult = $this->tryPythonLocalOcr(
                $file->getRealPath(),
                $file->getClientOriginalExtension() ?: ($mimeType === 'application/pdf' ? 'pdf' : 'jpg'),
                $daftarDokterList,
                $localOcrHttpUrl,
                $localOcrScript,
                (int) config('services.local_ocr.timeout', 45)
            );

            if ($localPyResult['ok']) {
                return response()->json([
                    'mode' => 'ai',
                    'provider' => 'local-python-ocr',
                    'model' => 'RapidOCR + OpenCV',
                    'data' => $localPyResult['data'],
                    'raw_text' => $localPyResult['raw_text'],
                    'notice' => (!$preferLocalOnly && $hasCloudAi)
                        ? "AI Vision sedang limit/gagal ({$lastError}), dialihkan ke OCR Python Lokal."
                        : null,
                ]);
            }

            $lastError = (!$preferLocalOnly && $hasCloudAi)
                ? "{$lastError}; OCR Python: {$localPyResult['error']}"
                : "OCR Python: {$localPyResult['error']}";
        }

        return response()->json([
            'mode' => 'fallback',
            'message' => $preferLocalOnly
                ? "OCR Python lokal tidak tersedia ({$lastError}), beralih ke OCR lokal browser."
                : "AI Vision & OCR Python gagal ({$lastError}), beralih ke pembacaan lokal browser.",
        ]);
    }

    /**
     * Mencoba daftar kandidat model Gemini secara berurutan dengan cache cooldown otomatis.
     */
    private function tryGeminiModels(array $models, string $apiKey, array $payload, int $timeout): array
    {
        $lastError = 'Tidak ada respons dari Gemini API';
        $hasNotFound = false;
        $hasRateLimit = false;
        $invalidApiKey = false;
        $keyFingerprint = substr(sha1($apiKey), 0, 10);

        foreach ($models as $candidateModel) {
            $cooldownReason = $this->getModelCooldown('gemini', $keyFingerprint, $candidateModel);
            if ($cooldownReason !== null) {
                $lastError = "{$candidateModel}: {$cooldownReason} (cooldown)";
                if (str_contains($cooldownReason, '429') || str_contains(strtolower($cooldownReason), 'limit')) {
                    $hasRateLimit = true;
                }
                if (str_contains($cooldownReason, '404') || str_contains(strtolower($cooldownReason), 'not found')) {
                    $hasNotFound = true;
                }
                continue;
            }

            try {
                $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$candidateModel}:generateContent";
                $requestPayload = $payload;

                // Model Gemma terkadang tidak mendukung responseMimeType JSON secara ketat
                if (str_starts_with($candidateModel, 'gemma-')) {
                    unset($requestPayload['generationConfig']['responseMimeType']);
                }

                $response = Http::withHeaders([
                    'x-goog-api-key' => $apiKey,
                ])
                    ->withOptions(['force_ip_resolve' => 'v4'])
                    ->connectTimeout(10)
                    ->timeout($timeout)
                    ->post($endpoint, $requestPayload);

                if (!$response->successful()) {
                    $status = $response->status();
                    $errMsg = data_get($response->json(), 'error.message', 'HTTP ' . $status);
                    $shortErr = $this->summarizeAiError($status, $errMsg);
                    $lastError = "{$candidateModel}: {$shortErr}";

                    Log::warning('Holter AI scan model failed', [
                        'provider' => 'gemini',
                        'model' => $candidateModel,
                        'status' => $status,
                        'message' => $errMsg,
                    ]);

                    if ($status === 404 || str_contains(strtolower($errMsg), 'not found') || str_contains(strtolower($errMsg), 'deprecated')) {
                        $hasNotFound = true;
                        $this->putModelCooldown('gemini', $keyFingerprint, $candidateModel, 86400, 'HTTP 404 (tidak tersedia)');
                    } elseif ($status === 429) {
                        $hasRateLimit = true;
                        $cooldownSec = $this->computeRateLimitCooldownSeconds($errMsg);
                        $this->putModelCooldown('gemini', $keyFingerprint, $candidateModel, $cooldownSec, 'HTTP 429 (kuota/rate limit)');
                    } elseif ($status === 503) {
                        $this->putModelCooldown('gemini', $keyFingerprint, $candidateModel, 120, 'HTTP 503 (sedang sibuk)');
                    }

                    // Jika API key salah/ditolak (400/401/403), tidak perlu mencoba model lain pada key ini
                    if (in_array($status, [400, 401, 403], true) && str_contains(strtolower($errMsg), 'api key')) {
                        $invalidApiKey = true;
                        break;
                    }

                    continue;
                }

                $rawText = $this->extractGeminiResponseText($response->json());
                [$parsed, $cleanJson] = $this->decodeJsonFromAiText($rawText);

                if (!is_array($parsed)) {
                    $lastError = "{$candidateModel}: Format JSON tidak valid";
                    Log::warning('Holter AI scan invalid JSON', [
                        'provider' => 'gemini',
                        'model' => $candidateModel,
                        'sample' => mb_substr($rawText, 0, 200),
                    ]);
                    continue;
                }

                return [
                    'ok' => true,
                    'model' => $candidateModel,
                    'data' => $parsed,
                    'raw_text' => $cleanJson,
                ];
            } catch (\Throwable $e) {
                $lastError = "{$candidateModel}: " . $e->getMessage();
                Log::warning('Holter AI scan exception', [
                    'provider' => 'gemini',
                    'model' => $candidateModel,
                    'error' => $e->getMessage(),
                ]);

                if (str_contains(strtolower($e->getMessage()), 'timed out')) {
                    $this->putModelCooldown('gemini', $keyFingerprint, $candidateModel, 90, 'Timeout');
                }
                continue;
            }
        }

        return [
            'ok' => false,
            'error' => $lastError,
            'has_not_found' => $hasNotFound,
            'has_rate_limit' => $hasRateLimit,
            'invalid_api_key' => $invalidApiKey,
        ];
    }

    /**
     * Auto-discovery model Gemini Flash & Gemma 4 aktif yang mendukung generateContent (di-cache 6 jam).
     * Mengecualikan model omni (limit 0 di free tier), TTS, audio, image-generation, dan model legacy.
     */
    private function discoverActiveGeminiFlashModels(string $apiKey): array
    {
        $keyFingerprint = substr(sha1($apiKey), 0, 10);

        return Cache::remember("gemini_active_flash_models_v2:{$keyFingerprint}", now()->addHours(6), function () use ($apiKey) {
            try {
                $response = Http::withHeaders([
                    'x-goog-api-key' => $apiKey,
                ])
                    ->withOptions(['force_ip_resolve' => 'v4'])
                    ->connectTimeout(8)
                    ->timeout(15)
                    ->get('https://generativelanguage.googleapis.com/v1beta/models', [
                        'pageSize' => 100,
                    ]);

                if (!$response->successful()) {
                    return [];
                }

                $models = $response->json('models', []);
                $excludedTokens = [
                    'omni',
                    'tts',
                    'audio',
                    'transcribe',
                    'lyria',
                    'robotics',
                    'computer-use',
                    'deep-research',
                    'antigravity',
                    'live',
                    'decision',
                    '-image',
                    'image-generation',
                    'gemini-2.0',
                    'gemini-2.5',
                ];

                $candidates = [];

                foreach ($models as $item) {
                    $name = (string) ($item['name'] ?? '');
                    $shortName = str_starts_with($name, 'models/') ? substr($name, 7) : $name;
                    $lower = strtolower($shortName);
                    $methods = (array) ($item['supportedGenerationMethods'] ?? []);

                    if (!in_array('generateContent', $methods, true)) {
                        continue;
                    }

                    $isEligibleFamily = (str_contains($lower, 'gemini') && str_contains($lower, 'flash'))
                        || str_starts_with($lower, 'gemma-4-');

                    if (!$isEligibleFamily) {
                        continue;
                    }

                    $isExcluded = false;
                    foreach ($excludedTokens as $token) {
                        if (str_contains($lower, $token)) {
                            $isExcluded = true;
                            break;
                        }
                    }

                    if (!$isExcluded) {
                        $candidates[] = $shortName;
                    }
                }

                $candidates = array_values(array_unique($candidates));

                // Urutkan: Gemini Flash versi terbaru -> Flash-Lite -> alias latest -> Gemma 4
                usort($candidates, function (string $a, string $b): int {
                    $score = function (string $m): array {
                        $isGemini = str_starts_with($m, 'gemini-') ? 1 : 0;
                        $isLatestAlias = str_ends_with($m, '-latest') ? 0 : 1;
                        $isLite = str_contains($m, 'lite') ? 0 : 1;
                        $ver = 0.0;
                        if (preg_match('/(\d+(?:\.\d+)?)/', $m, $matches)) {
                            $ver = (float) $matches[1];
                        }
                        return [$isGemini, $isLatestAlias, $ver, $isLite];
                    };

                    return $score($b) <=> $score($a);
                });

                return $candidates;
            } catch (\Throwable $e) {
                Log::warning('Gemini auto-discover models failed', ['error' => $e->getMessage()]);
                return [];
            }
        });
    }

    /**
     * Mencoba daftar model pada provider OpenAI-compatible Vision API (Groq, OpenRouter, Ollama, OpenAI, dll).
     */
    private function tryOpenAiCompatibleModels(
        string $provider,
        string $baseUrl,
        string $apiKey,
        array $models,
        string $prompt,
        string $mimeType,
        string $base64,
        int $timeout,
        array $extraHeaders = []
    ): array {
        $lastError = "Tidak ada respons dari {$provider}";
        $keyFingerprint = substr(sha1($apiKey), 0, 10);

        foreach ($models as $model) {
            $cooldownReason = $this->getModelCooldown($provider, $keyFingerprint, $model);
            if ($cooldownReason !== null) {
                $lastError = "{$provider} ({$model}): {$cooldownReason} (cooldown)";
                continue;
            }

            $res = $this->trySingleOpenAiCompatibleVision(
                $provider,
                $baseUrl,
                $apiKey,
                $model,
                $prompt,
                $mimeType,
                $base64,
                $timeout,
                $extraHeaders,
                true
            );

            // Beberapa model gratis menolak response_format json_object (HTTP 400); coba ulang tanpa parameter tersebut
            if (!$res['ok'] && ($res['status'] ?? 0) === 400 && str_contains(strtolower((string) ($res['raw_error'] ?? '')), 'response_format')) {
                $res = $this->trySingleOpenAiCompatibleVision(
                    $provider,
                    $baseUrl,
                    $apiKey,
                    $model,
                    $prompt,
                    $mimeType,
                    $base64,
                    $timeout,
                    $extraHeaders,
                    false
                );
            }

            if ($res['ok']) {
                return [
                    'ok' => true,
                    'model' => $model,
                    'data' => $res['data'],
                    'raw_text' => $res['raw_text'],
                ];
            }

            $status = (int) ($res['status'] ?? 0);
            $rawError = (string) ($res['raw_error'] ?? '');
            $lastError = $res['error'];

            if ($status === 404) {
                $this->putModelCooldown($provider, $keyFingerprint, $model, 86400, 'HTTP 404 (tidak tersedia)');
            } elseif ($status === 429) {
                $cooldownSec = $this->computeRateLimitCooldownSeconds($rawError);
                $this->putModelCooldown($provider, $keyFingerprint, $model, $cooldownSec, 'HTTP 429 (rate limit)');
            } elseif ($status === 503) {
                $this->putModelCooldown($provider, $keyFingerprint, $model, 120, 'HTTP 503 (sedang sibuk)');
            } elseif (in_array($status, [401, 403], true)) {
                // API key invalid/ditolak, hentikan percobaan pada provider ini
                break;
            }
        }

        return [
            'ok' => false,
            'error' => $lastError,
        ];
    }

    /**
     * Eksekusi 1 request ke endpoint OpenAI-compatible /chat/completions dengan gambar base64.
     */
    private function trySingleOpenAiCompatibleVision(
        string $provider,
        string $baseUrl,
        string $apiKey,
        string $model,
        string $prompt,
        string $mimeType,
        string $base64,
        int $timeout,
        array $extraHeaders = [],
        bool $useJsonResponseFormat = true
    ): array {
        try {
            $endpoint = rtrim($baseUrl, '/') . '/chat/completions';

            $body = [
                'model' => $model,
                'temperature' => 0.1,
                'messages' => [
                    [
                        'role' => 'user',
                        'content' => [
                            ['type' => 'text', 'text' => $prompt],
                            [
                                'type' => 'image_url',
                                'image_url' => [
                                    'url' => "data:{$mimeType};base64,{$base64}",
                                ],
                            ],
                        ],
                    ],
                ],
            ];

            if ($useJsonResponseFormat) {
                $body['response_format'] = ['type' => 'json_object'];
            }

            $request = Http::withToken($apiKey)
                ->withOptions(['force_ip_resolve' => 'v4'])
                ->connectTimeout(10)
                ->timeout($timeout);

            if (!empty($extraHeaders)) {
                $request = $request->withHeaders($extraHeaders);
            }

            $response = $request->post($endpoint, $body);

            if (!$response->successful()) {
                $status = $response->status();
                $errMsg = (string) data_get($response->json(), 'error.message', 'HTTP ' . $status);
                Log::warning('Holter fallback AI provider failed', [
                    'provider' => $provider,
                    'model' => $model,
                    'status' => $status,
                    'message' => $errMsg,
                ]);

                return [
                    'ok' => false,
                    'status' => $status,
                    'raw_error' => $errMsg,
                    'error' => "{$provider} ({$model}): " . $this->summarizeAiError($status, $errMsg),
                ];
            }

            $content = data_get($response->json(), 'choices.0.message.content', '');
            if (is_array($content)) {
                $rawText = collect($content)
                    ->map(fn ($part) => is_array($part) ? (string) ($part['text'] ?? '') : (string) $part)
                    ->implode("\n");
            } else {
                $rawText = (string) $content;
            }

            [$parsed, $cleanJson] = $this->decodeJsonFromAiText($rawText);

            if (!is_array($parsed)) {
                return [
                    'ok' => false,
                    'status' => 200,
                    'raw_error' => 'Invalid JSON',
                    'error' => "{$provider} ({$model}): Format JSON tidak valid",
                ];
            }

            return [
                'ok' => true,
                'data' => $parsed,
                'raw_text' => $cleanJson,
            ];
        } catch (\Throwable $e) {
            Log::warning('Holter fallback AI provider exception', [
                'provider' => $provider,
                'model' => $model,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'status' => 0,
                'raw_error' => $e->getMessage(),
                'error' => "{$provider} ({$model}): " . $e->getMessage(),
            ];
        }
    }

    /**
     * Ekstrak teks output utama dari respons Gemini (mengabaikan part internal `thought`).
     */
    private function extractGeminiResponseText(?array $json): string
    {
        $parts = (array) data_get($json, 'candidates.0.content.parts', []);
        $nonThought = [];
        $allText = [];

        foreach ($parts as $part) {
            if (!is_array($part) || !isset($part['text'])) {
                continue;
            }
            $text = (string) $part['text'];
            $allText[] = $text;
            if (empty($part['thought'])) {
                $nonThought[] = $text;
            }
        }

        return trim(!empty($nonThought) ? implode("\n", $nonThought) : implode("\n", $allText));
    }

    /**
     * Decode JSON secara toleran dari teks keluaran AI (mendukung markdown fence maupun teks pengantar).
     *
     * @return array{0: array|null, 1: string}
     */
    private function decodeJsonFromAiText(string $rawText): array
    {
        $trimmed = trim($rawText);
        if ($trimmed === '') {
            return [null, ''];
        }

        $clean = trim(preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $trimmed));
        $parsed = json_decode($clean, true);
        if (is_array($parsed)) {
            return [$parsed, $clean];
        }

        // Jika masih ada blok ```json ... ``` di tengah teks (mis. model thinking / Gemma)
        if (preg_match('/```(?:json)?\s*(\{[\s\S]*\})\s*```/i', $trimmed, $m)) {
            $candidate = trim($m[1]);
            $parsed = json_decode($candidate, true);
            if (is_array($parsed)) {
                return [$parsed, $candidate];
            }
        }

        // Fallback: ambil substring dari kurung kurawal pertama sampai terakhir
        $firstBrace = strpos($trimmed, '{');
        $lastBrace = strrpos($trimmed, '}');
        if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
            $candidate = substr($trimmed, $firstBrace, $lastBrace - $firstBrace + 1);
            $parsed = json_decode($candidate, true);
            if (is_array($parsed)) {
                return [$parsed, $candidate];
            }
        }

        return [null, $clean];
    }

    private function aiModelCooldownKey(string $provider, string $keyFingerprint, string $model): string
    {
        return "holter_ai_cooldown:{$provider}:{$keyFingerprint}:" . md5($model);
    }

    private function getModelCooldown(string $provider, string $keyFingerprint, string $model): ?string
    {
        $val = Cache::get($this->aiModelCooldownKey($provider, $keyFingerprint, $model));
        return is_string($val) ? $val : null;
    }

    private function putModelCooldown(string $provider, string $keyFingerprint, string $model, int $seconds, string $reason): void
    {
        Cache::put(
            $this->aiModelCooldownKey($provider, $keyFingerprint, $model),
            $reason,
            now()->addSeconds(max(30, $seconds))
        );
    }

    private function computeRateLimitCooldownSeconds(string $errMsg): int
    {
        $lower = strtolower($errMsg);

        // Model yang tidak mendapat kuota Free Tier sama sekali (limit: 0)
        if (preg_match('/limit:\s*0\b/', $lower)) {
            return 21600; // 6 jam
        }

        // Parse petunjuk "Please retry in 6h2m23s" dari Google API jika ada
        if (preg_match('/retry\s+in\s+(?:(\d+)h)?(?:(\d+)m)?(?:(\d+(?:\.\d+)?)s)?/i', $errMsg, $m)) {
            $sec = ((int) ($m[1] ?? 0) * 3600) + ((int) ($m[2] ?? 0) * 60) + (int) round((float) ($m[3] ?? 0));
            if ($sec > 0) {
                return max(60, min(21600, $sec));
            }
        }

        // Limit harian (RPD)
        if (str_contains($lower, 'per day') || str_contains($lower, 'daily')) {
            return 1800; // 30 menit
        }

        // Limit per menit (RPM / TPM)
        return 65;
    }

    private function summarizeAiError(int $status, string $errMsg): string
    {
        $singleLine = trim(preg_replace('/\s+/', ' ', $errMsg));
        if ($status === 429) {
            if (preg_match('/retry\s+in\s+([0-9hms.]+)/i', $singleLine, $m)) {
                return "Kuota habis (429, coba lagi dalam {$m[1]})";
            }
            return 'Kuota / rate limit tercapai (429)';
        }
        if ($status === 404) {
            return 'Model tidak tersedia (404)';
        }
        if ($status === 503) {
            return 'Server AI sedang padat (503)';
        }

        return mb_strlen($singleLine) > 160 ? mb_substr($singleLine, 0, 157) . '...' : $singleLine;
    }

    /**
     * Lapis 5: Ekstraksi offline menggunakan engine Python lokal (OpenCV + RapidOCR + Spatial Parser).
     * Mendukung mode HTTP server hangat (LOCAL_OCR_HTTP_URL) maupun eksekusi CLI langsung via Process::run.
     */
    private function tryPythonLocalOcr(
        string $realPath,
        string $extension,
        array $doctors,
        string $httpUrl,
        string $scriptPath,
        int $timeout
    ): array {
        $safeExt = preg_replace('/[^a-z0-9]/i', '', strtolower($extension)) ?: 'jpg';

        // 1) Jika server HTTP Python lokal (mode hangat 1-2 dtk) dikonfigurasi, gunakan itu terlebih dahulu
        if (filled($httpUrl)) {
            try {
                $response = Http::withOptions(['force_ip_resolve' => 'v4'])
                    ->connectTimeout(3)
                    ->timeout($timeout)
                    ->post($httpUrl, [
                        'file_base64' => base64_encode((string) file_get_contents($realPath)),
                        'extension' => $safeExt,
                        'doctors' => $doctors,
                    ]);

                if ($response->successful()) {
                    $json = $response->json();
                    if (!empty($json['ok']) && is_array($json['data'] ?? null)) {
                        return [
                            'ok' => true,
                            'data' => $json['data'],
                            'raw_text' => (string) ($json['raw_text'] ?? ''),
                        ];
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Holter local Python OCR HTTP server unavailable, falling back to CLI', [
                    'url' => $httpUrl,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // 2) Eksekusi CLI langsung melalui virtualenv lokal python/holter_ocr/.venv
        if (!is_file($scriptPath)) {
            return ['ok' => false, 'error' => 'Skrip Python OCR tidak ditemukan'];
        }

        $pythonBin = $this->resolveLocalPythonBinary();
        $tempDir = storage_path('app/tmp_ocr');
        if (!is_dir($tempDir)) {
            @mkdir($tempDir, 0775, true);
        }

        $tempFile = $tempDir . DIRECTORY_SEPARATOR . 'holter_' . uniqid('', true) . '.' . $safeExt;
        if (!@copy($realPath, $tempFile)) {
            return ['ok' => false, 'error' => 'Gagal menyalin file sementara untuk OCR Python'];
        }

        try {
            $env = [
                'PYTHONIOENCODING' => 'utf-8',
                'PYTHONUTF8' => '1',
            ];

            // Di Windows (XAMPP/Laragon/php artisan serve), child process sering kehilangan SystemRoot
            // sehingga Python gagal di _Py_HashRandomization_Init saat mengakses Windows CryptoAPI.
            if (PHP_OS_FAMILY === 'Windows') {
                $sysRoot = getenv('SystemRoot') ?: getenv('SYSTEMROOT') ?: getenv('WINDIR') ?: 'C:\\Windows';
                $sysDrive = getenv('SystemDrive') ?: 'C:';
                $userProfile = getenv('USERPROFILE') ?: dirname($tempDir);

                $env['SystemRoot'] = $sysRoot;
                $env['SYSTEMROOT'] = $sysRoot;
                $env['WINDIR'] = $sysRoot;
                $env['SystemDrive'] = $sysDrive;
                $env['TEMP'] = getenv('TEMP') ?: sys_get_temp_dir();
                $env['TMP'] = getenv('TMP') ?: sys_get_temp_dir();
                $env['USERPROFILE'] = $userProfile;
                $env['LOCALAPPDATA'] = getenv('LOCALAPPDATA') ?: ($userProfile . '\\AppData\\Local');
                $env['APPDATA'] = getenv('APPDATA') ?: ($userProfile . '\\AppData\\Roaming');
                $env['ProgramData'] = getenv('ProgramData') ?: ($sysDrive . '\\ProgramData');
                $env['ComSpec'] = getenv('ComSpec') ?: ($sysRoot . '\\System32\\cmd.exe');
                $env['PATH'] = getenv('PATH') ?: ($sysRoot . '\\System32;' . $sysRoot . ';' . $sysRoot . '\\System32\\WindowsPowerShell\\v1.0');
            }

            $result = Process::timeout($timeout)->env($env)->run([
                $pythonBin,
                $scriptPath,
                '--file',
                $tempFile,
                '--doctors-json',
                json_encode(array_values($doctors), JSON_UNESCAPED_UNICODE),
            ]);

            $stdout = trim($result->output());
            $decoded = json_decode($stdout, true);

            if ($result->successful() && is_array($decoded) && !empty($decoded['ok']) && is_array($decoded['data'] ?? null)) {
                return [
                    'ok' => true,
                    'data' => $decoded['data'],
                    'raw_text' => (string) ($decoded['raw_text'] ?? ''),
                ];
            }

            $err = is_array($decoded)
                ? (string) ($decoded['error'] ?? 'Gagal memproses OCR')
                : trim($result->errorOutput() ?: $stdout ?: 'Exit code ' . $result->exitCode());

            Log::warning('Holter local Python OCR CLI failed', [
                'python' => $pythonBin,
                'exit_code' => $result->exitCode(),
                'error' => mb_substr($err, 0, 300),
            ]);

            return [
                'ok' => false,
                'error' => mb_strlen($err) > 140 ? mb_substr($err, 0, 137) . '...' : $err,
            ];
        } catch (\Throwable $e) {
            Log::warning('Holter local Python OCR exception', [
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'error' => $e->getMessage()];
        } finally {
            @unlink($tempFile);
        }
    }

    private function resolveLocalPythonBinary(): string
    {
        $configured = trim((string) config('services.local_ocr.python_bin', ''));
        if ($configured !== '') {
            return $configured;
        }

        $venvWin = base_path('python/holter_ocr/.venv/Scripts/python.exe');
        if (is_file($venvWin)) {
            return $venvWin;
        }

        $venvUnix = base_path('python/holter_ocr/.venv/bin/python');
        if (is_file($venvUnix)) {
            return $venvUnix;
        }

        return PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3';
    }
}
