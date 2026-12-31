<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class HolterAiFailoverTest extends TestCase
{
    use RefreshDatabase;

    private function sampleExtractionJson(): string
    {
        return json_encode([
            'kualitas_dokumen' => [
                'status' => 'jelas',
                'skor' => 96,
                'bagian_buram' => [],
                'pesan' => null,
            ],
            'no_rm' => '123456',
            'nama_pasien' => 'BUDI SANTOSO',
        ]);
    }

    public function test_gemini_falls_back_on_429_and_caches_cooldown(): void
    {
        Cache::flush();

        config([
            'services.gemini.enabled' => true,
            'services.gemini.api_key' => 'test-gemini-key',
            'services.gemini.api_keys' => ['test-gemini-key'],
            'services.gemini.model' => 'gemini-3-flash-preview',
            'services.gemini.fallback_models' => ['gemini-3.5-flash-lite'],
            'services.gemini.auto_discover' => false,
            'services.groq.api_key' => null,
            'services.openrouter.api_key' => null,
            'services.ai_fallback.base_url' => '',
            'services.local_ocr.enabled' => false,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-3-flash-preview:generateContent' => Http::response([
                'error' => [
                    'message' => 'You exceeded your current quota. Per day limit exceeded. Please retry in 2h10m0s.',
                ],
            ], 429),
            'generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => 'thinking step...', 'thought' => true],
                                ['text' => $this->sampleExtractionJson()],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $user = User::factory()->create();

        $response1 = $this->actingAs($user)->post('/kardiologi/holter/scan', [
            'file' => UploadedFile::fake()->image('holter.jpg', 100, 100),
        ]);

        $response1->assertOk()
            ->assertJson([
                'mode' => 'ai',
                'provider' => 'gemini',
                'model' => 'gemini-3.5-flash-lite',
                'data' => [
                    'no_rm' => '123456',
                    'nama_pasien' => 'BUDI SANTOSO',
                ],
            ]);

        // Request ke-2 harus langsung skip gemini-3-flash-preview (karena cooldown) dan langsung tembak gemini-3.5-flash-lite
        $response2 = $this->actingAs($user)->post('/kardiologi/holter/scan', [
            'file' => UploadedFile::fake()->image('holter2.jpg', 100, 100),
        ]);

        $response2->assertOk()
            ->assertJson([
                'mode' => 'ai',
                'provider' => 'gemini',
                'model' => 'gemini-3.5-flash-lite',
            ]);

        Http::assertSentCount(3);
    }

    public function test_auto_discover_excludes_omni_and_image_models(): void
    {
        Cache::flush();

        config([
            'services.gemini.enabled' => true,
            'services.gemini.api_key' => 'test-discover-key',
            'services.gemini.api_keys' => ['test-discover-key'],
            'services.gemini.model' => 'gemini-2.5-flash',
            'services.gemini.fallback_models' => [],
            'services.gemini.auto_discover' => true,
            'services.groq.api_key' => null,
            'services.openrouter.api_key' => null,
            'services.ai_fallback.base_url' => '',
            'services.local_ocr.enabled' => false,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent' => Http::response([
                'error' => ['message' => 'This model is no longer available.'],
            ], 404),
            'generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => "```json\n" . $this->sampleExtractionJson() . "\n```"],
                            ],
                        ],
                    ],
                ],
            ], 200),
            'generativelanguage.googleapis.com/v1beta/models*' => Http::response([
                'models' => [
                    ['name' => 'models/gemini-omni-flash-preview', 'supportedGenerationMethods' => ['generateContent']],
                    ['name' => 'models/gemini-omni-1.2-flash', 'supportedGenerationMethods' => ['generateContent']],
                    ['name' => 'models/gemini-3.1-flash-image', 'supportedGenerationMethods' => ['generateContent']],
                    ['name' => 'models/gemini-3.5-flash-lite', 'supportedGenerationMethods' => ['generateContent']],
                ],
            ], 200),
        ]);

        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/kardiologi/holter/scan', [
            'file' => UploadedFile::fake()->image('holter.jpg', 100, 100),
        ]);

        $response->assertOk()
            ->assertJson([
                'mode' => 'ai',
                'provider' => 'gemini',
                'model' => 'gemini-3.5-flash-lite',
            ]);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'gemini-omni'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'flash-image'));
    }

    public function test_falls_back_to_groq_then_openrouter_when_gemini_exhausted(): void
    {
        Cache::flush();

        config([
            'services.gemini.enabled' => true,
            'services.gemini.api_key' => 'test-gemini-exhausted',
            'services.gemini.api_keys' => ['test-gemini-exhausted'],
            'services.gemini.model' => 'gemini-3.5-flash',
            'services.gemini.fallback_models' => [],
            'services.gemini.auto_discover' => false,
            'services.groq.enabled' => true,
            'services.groq.base_url' => 'https://api.groq.com/openai/v1',
            'services.groq.api_key' => 'test-groq-key',
            'services.groq.models' => ['meta-llama/llama-4-scout-17b-16e-instruct'],
            'services.openrouter.enabled' => true,
            'services.openrouter.base_url' => 'https://openrouter.ai/api/v1',
            'services.openrouter.api_key' => 'test-openrouter-key',
            'services.openrouter.models' => ['qwen/qwen2.5-vl-72b-instruct:free'],
            'services.ai_fallback.base_url' => '',
            'services.local_ocr.enabled' => false,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['message' => 'Quota exceeded'],
            ], 429),
            'api.groq.com/openai/v1/chat/completions' => Http::response([
                'error' => ['message' => 'Rate limit reached'],
            ], 429),
            'openrouter.ai/api/v1/chat/completions' => Http::sequence()
                ->push(['error' => ['message' => 'response_format json_object is not supported']], 400)
                ->push([
                    'choices' => [
                        [
                            'message' => [
                                'content' => "Berikut hasil ekstraksi:\n" . $this->sampleExtractionJson(),
                            ],
                        ],
                    ],
                ], 200),
        ]);

        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/kardiologi/holter/scan', [
            'file' => UploadedFile::fake()->image('holter.jpg', 100, 100),
        ]);

        $response->assertOk()
            ->assertJson([
                'mode' => 'ai',
                'provider' => 'openrouter',
                'model' => 'qwen/qwen2.5-vl-72b-instruct:free',
                'data' => [
                    'no_rm' => '123456',
                    'nama_pasien' => 'BUDI SANTOSO',
                ],
            ]);
    }

    public function test_falls_back_to_python_local_ocr_when_cloud_ai_exhausted(): void
    {
        Cache::flush();

        config([
            'services.gemini.enabled' => true,
            'services.gemini.api_key' => 'test-gemini-down',
            'services.gemini.api_keys' => ['test-gemini-down'],
            'services.gemini.model' => 'gemini-3.5-flash',
            'services.gemini.fallback_models' => [],
            'services.gemini.auto_discover' => false,
            'services.groq.api_key' => null,
            'services.openrouter.api_key' => null,
            'services.ai_fallback.base_url' => '',
            'services.local_ocr.enabled' => true,
            'services.local_ocr.http_url' => '',
            'services.local_ocr.script' => base_path('python/holter_ocr/holter_ocr.py'),
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['message' => 'Quota exceeded'],
            ], 429),
        ]);

        Process::fake([
            '*' => Process::result(
                output: json_encode([
                    'ok' => true,
                    'engine' => 'rapidocr-opencv',
                    'data' => json_decode($this->sampleExtractionJson(), true),
                    'raw_text' => '[HEADER] BUDI SANTOSO ID: 123456',
                ]),
                exitCode: 0
            ),
        ]);

        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/kardiologi/holter/scan', [
            'file' => UploadedFile::fake()->image('holter.jpg', 100, 100),
        ]);

        $response->assertOk()
            ->assertJson([
                'mode' => 'ai',
                'provider' => 'local-python-ocr',
                'model' => 'RapidOCR + OpenCV',
                'data' => [
                    'no_rm' => '123456',
                    'nama_pasien' => 'BUDI SANTOSO',
                ],
            ]);

        $this->assertNotEmpty($response->json('notice'));
    }

    public function test_engine_mode_local_skips_cloud_ai_and_uses_python_local_ocr(): void
    {
        Cache::flush();

        config([
            'services.gemini.enabled' => true,
            'services.gemini.api_key' => 'test-gemini-active',
            'services.gemini.api_keys' => ['test-gemini-active'],
            'services.gemini.model' => 'gemini-3.5-flash',
            'services.groq.api_key' => 'test-groq-active',
            'services.openrouter.api_key' => 'test-openrouter-active',
            'services.local_ocr.enabled' => true,
            'services.local_ocr.http_url' => '',
            'services.local_ocr.script' => base_path('python/holter_ocr/holter_ocr.py'),
        ]);

        Http::fake();

        Process::fake([
            '*' => Process::result(
                output: json_encode([
                    'ok' => true,
                    'engine' => 'rapidocr-opencv',
                    'data' => json_decode($this->sampleExtractionJson(), true),
                    'raw_text' => '[HEADER] BUDI SANTOSO ID: 123456',
                ]),
                exitCode: 0
            ),
        ]);

        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/kardiologi/holter/scan', [
            'file' => UploadedFile::fake()->image('holter.jpg', 100, 100),
            'engine_mode' => 'local',
        ]);

        $response->assertOk()
            ->assertJson([
                'mode' => 'ai',
                'provider' => 'local-python-ocr',
                'model' => 'RapidOCR + OpenCV',
                'notice' => null,
                'data' => [
                    'no_rm' => '123456',
                    'nama_pasien' => 'BUDI SANTOSO',
                ],
            ]);

        Http::assertNothingSent();
    }

    public function test_scan_scope_handwriting_stamp_targets_doctor_notes_and_stamp(): void
    {
        Cache::flush();

        config([
            'services.gemini.enabled' => true,
            'services.gemini.api_key' => 'test-hw-key',
            'services.gemini.api_keys' => ['test-hw-key'],
            'services.gemini.model' => 'gemini-3.5-flash',
            'services.gemini.fallback_models' => [],
            'services.gemini.auto_discover' => false,
            'services.local_ocr.enabled' => false,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash:generateContent' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                [
                                    'text' => json_encode([
                                        'kualitas_dokumen' => ['status' => 'jelas', 'skor' => 95, 'bagian_buram' => [], 'pesan' => null],
                                        'alasan_pemeriksaan' => 'Palpitation',
                                        'riwayat_medis' => 'Post ablasi PVC (4%) from anterior RVOT',
                                        'nama_dokter' => 'Dr. dr. Agus Harsoyo, Sp.JP(K)',
                                        'jabatan_dokter' => 'Konsultan Intervensi dan Aritmia',
                                        'sip_dokter' => 'SIP.48/B 51.1/31.71.04.1001.7.HK/4/TM.09.74/e/2026',
                                        'medical_findings' => 'Basic rhythm: sinus rhythm',
                                        'conclusion' => null,
                                        'suggestion' => null,
                                    ]),
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/kardiologi/holter/scan', [
            'file' => UploadedFile::fake()->image('holter.jpg', 100, 100),
            'engine_mode' => 'vision',
            'scan_scope' => 'handwriting_stamp',
        ]);

        $response->assertOk()
            ->assertJson([
                'mode' => 'ai',
                'provider' => 'gemini',
                'data' => [
                    'alasan_pemeriksaan' => 'Palpitation',
                    'medical_findings' => 'Basic rhythm: sinus rhythm',
                    'conclusion' => null,
                    'suggestion' => null,
                ],
            ]);
    }
}
