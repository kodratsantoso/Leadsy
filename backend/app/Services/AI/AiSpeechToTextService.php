<?php

namespace App\Services\AI;

use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiRequest;
use Illuminate\Support\Facades\Log;

/**
 * AI Speech-to-Text Service
 *
 * Uses Leadsy's existing configured AI Engine (AiFeatureRoute -> Global Routing -> active AiProvider)
 * to automatically transcribe uploaded Audio and Video meeting recordings into clean text.
 *
 * Supported providers:
 *   - Google Gemini (audio & video natively, via inline_data <= 15MB or Files API > 15MB)
 *   - OpenAI (audio/mp4/webm <= 25MB via /audio/transcriptions using whisper-1 / transcribe models)
 *   - OpenRouter (audio <= 15MB via multimodal chat completions when audio-capable model is routed)
 */
class AiSpeechToTextService
{
    private const INLINE_LIMIT_BYTES = 15 * 1024 * 1024; // 15 MB
    private const OPENAI_WHISPER_LIMIT_BYTES = 25 * 1024 * 1024; // 25 MB

    public function __construct(
        private AIPriorityResolverService $priorityResolver,
    ) {}

    /**
     * Transcribe an audio or video file on disk using Leadsy's configured AI Engine.
     *
     * @return array{success: bool, text: ?string, provider: ?string, model: ?string, error: ?string}
     */
    public function transcribe(
        string $filePath,
        string $mimeType,
        ?string $originalFilename = null,
        string $sourceType = 'audio'
    ): array {
        if (! file_exists($filePath) || ! is_readable($filePath)) {
            return $this->fail('Media file not found or unreadable on worker storage.');
        }

        $fileSize = filesize($filePath);
        if (! $fileSize || $fileSize <= 0) {
            return $this->fail('Uploaded media file is empty.');
        }

        $filename = $originalFilename ?: basename($filePath);
        $normalizedMime = $this->normalizeMimeType($mimeType, $filename, $sourceType);
        $isVideo = str_starts_with($normalizedMime, 'video/') || $sourceType === 'video';

        $candidates = $this->resolveTranscriptionCandidates($isVideo);

        if (empty($candidates)) {
            return $this->fail(
                'Tidak ada AI Engine yang mendukung Speech-to-Text (Google Gemini atau OpenAI) aktif di AI Settings. '
                . 'Aktifkan provider Google Gemini (mendukung audio & video) atau OpenAI di Settings → AI Defaults.'
            );
        }

        $errors = [];

        foreach ($candidates as $index => $candidate) {
            /** @var AiProvider $provider */
            $provider = $candidate['provider'];
            /** @var AiModel|null $model */
            $model = $candidate['model'];
            $modelName = $candidate['model_name'];
            $slug = strtolower($provider->provider_type ?: $provider->slug);
            $isFallback = $index > 0;

            $startMs = hrtime(true);

            try {
                if (in_array($slug, ['google', 'gemini'], true)) {
                    $result = $this->transcribeWithGemini($provider, $modelName, $filePath, $normalizedMime, $filename, $fileSize);
                } elseif ($slug === 'openai') {
                    if ($fileSize > self::OPENAI_WHISPER_LIMIT_BYTES) {
                        $errors[] = "{$provider->name}: ukuran file melebihi batas 25MB OpenAI Audio API";
                        continue;
                    }
                    $result = $this->transcribeWithOpenAi($provider, $modelName, $filePath, $normalizedMime, $filename);
                } elseif ($slug === 'openrouter') {
                    if ($isVideo) {
                        $errors[] = "{$provider->name}: OpenRouter tidak mendukung input video mentah";
                        continue;
                    }
                    if ($fileSize > self::INLINE_LIMIT_BYTES) {
                        $errors[] = "{$provider->name}: ukuran audio melebihi batas inline 15MB";
                        continue;
                    }
                    $result = $this->transcribeWithOpenRouterAudio($provider, $modelName, $filePath, $normalizedMime, $filename);
                } else {
                    continue;
                }

                $latencyMs = (int) ((hrtime(true) - $startMs) / 1_000_000);

                if ($result['success'] && ! empty(trim((string) $result['text']))) {
                    $this->logAiRequest(
                        $model,
                        $provider,
                        $result['model'] ?? $modelName,
                        $result['prompt_tokens'] ?? null,
                        $result['completion_tokens'] ?? null,
                        $latencyMs,
                        'success',
                        null,
                        $isFallback
                    );

                    return [
                        'success' => true,
                        'text' => trim((string) $result['text']),
                        'provider' => $provider->name,
                        'model' => $result['model'] ?? $modelName,
                        'error' => null,
                    ];
                }

                $errMsg = $result['error'] ?? 'Empty transcription returned';
                $errors[] = "{$provider->name} ({$modelName}): {$errMsg}";

                $this->logAiRequest(
                    $model,
                    $provider,
                    $modelName,
                    null,
                    null,
                    $latencyMs,
                    'failure',
                    $errMsg,
                    $isFallback
                );
            } catch (\Throwable $e) {
                $latencyMs = (int) ((hrtime(true) - $startMs) / 1_000_000);
                $errors[] = "{$provider->name} ({$modelName}): {$e->getMessage()}";

                Log::warning('AiSpeechToTextService candidate failed', [
                    'provider' => $provider->name,
                    'model' => $modelName,
                    'error' => $e->getMessage(),
                ]);

                $this->logAiRequest(
                    $model,
                    $provider,
                    $modelName,
                    null,
                    null,
                    $latencyMs,
                    'failure',
                    $e->getMessage(),
                    $isFallback
                );
            }
        }

        return $this->fail('Transkripsi AI gagal pada semua engine tersedia: ' . implode(' | ', $errors));
    }

    /**
     * Resolve ordered list of STT-capable provider/model candidates from Leadsy's AI configuration.
     *
     * @return array<int, array{provider: AiProvider, model: ?AiModel, model_name: string}>
     */
    private function resolveTranscriptionCandidates(bool $isVideo): array
    {
        $candidates = [];
        $seenKeys = [];

        $addCandidate = function (AiProvider $provider, ?AiModel $model, string $modelName) use (&$candidates, &$seenKeys, $isVideo): void {
            $slug = strtolower($provider->provider_type ?: $provider->slug);
            if (! in_array($slug, ['google', 'gemini', 'openai', 'openrouter'], true)) {
                return;
            }
            if ($slug === 'openrouter' && $isVideo) {
                return;
            }
            $key = $provider->id . ':' . $modelName;
            if (isset($seenKeys[$key])) {
                return;
            }
            $seenKeys[$key] = true;
            $candidates[] = [
                'provider' => $provider,
                'model' => $model,
                'model_name' => $modelName,
            ];
        };

        // 1. Respect configured feature routes ('meeting_transcription') + Global AI Routing chain
        $routes = $this->priorityResolver->getRoutesForFeature('meeting_transcription');
        foreach ($routes as $route) {
            $model = $route->aiModel;
            $provider = $model?->provider;
            if (! $provider || ! $provider->hasConfiguredKey()) {
                continue;
            }
            $slug = strtolower($provider->provider_type ?: $provider->slug);
            if ($slug === 'openai') {
                // For OpenAI chat models in global routing, map to whisper-1 for /audio/transcriptions
                $sttModel = (str_contains(strtolower($model->name), 'whisper') || str_contains(strtolower($model->name), 'transcribe'))
                    ? $model->name
                    : 'whisper-1';
                $addCandidate($provider, $model, $sttModel);
            } elseif (in_array($slug, ['google', 'gemini'], true)) {
                $addCandidate($provider, $model, $model->name);
            } elseif ($slug === 'openrouter' && ! $isVideo) {
                $lower = strtolower($model->name);
                if (str_contains($lower, 'gemini') || str_contains($lower, 'audio')) {
                    $addCandidate($provider, $model, $model->name);
                }
            }
        }

        // 2. Fallback to any other active Google Gemini or OpenAI provider configured in AI Settings
        $fallbackProviders = AiProvider::with(['models' => fn ($q) => $q->where('status', 'active')])
            ->where('status', 'active')
            ->get()
            ->filter(fn (AiProvider $p) => $p->hasConfiguredKey());

        // Prefer Gemini first for video & large files, then OpenAI
        $sortedFallbacks = $fallbackProviders->sortBy(function (AiProvider $p) {
            $slug = strtolower($p->provider_type ?: $p->slug);

            return match ($slug) {
                'google', 'gemini' => 1,
                'openai' => 2,
                default => 9,
            };
        });

        foreach ($sortedFallbacks as $provider) {
            $slug = strtolower($provider->provider_type ?: $provider->slug);
            if (in_array($slug, ['google', 'gemini'], true)) {
                $preferredModel = $provider->models->first(fn (AiModel $m) => str_contains(strtolower($m->name), 'flash'))
                    ?? $provider->models->first();
                $modelName = $preferredModel?->name ?: ($provider->default_model ?: 'gemini-2.5-flash');
                $addCandidate($provider, $preferredModel, $modelName);
            } elseif ($slug === 'openai') {
                $preferredModel = $provider->models->first(fn (AiModel $m) => str_contains(strtolower($m->name), 'whisper') || str_contains(strtolower($m->name), 'transcribe'))
                    ?? $provider->models->first();
                $modelName = ($preferredModel && (str_contains(strtolower($preferredModel->name), 'whisper') || str_contains(strtolower($preferredModel->name), 'transcribe')))
                    ? $preferredModel->name
                    : 'whisper-1';
                $addCandidate($provider, $preferredModel, $modelName);
            }
        }

        return $candidates;
    }

    /**
     * Transcribe audio or video natively via Google Gemini API.
     */
    private function transcribeWithGemini(
        AiProvider $provider,
        string $modelName,
        string $filePath,
        string $mimeType,
        string $filename,
        int $fileSize
    ): array {
        $apiKey = $provider->decrypted_api_key;
        $baseUrl = rtrim($provider->base_url ?: 'https://generativelanguage.googleapis.com/v1beta', '/');
        $uploadedFileName = null;

        try {
            if ($fileSize <= self::INLINE_LIMIT_BYTES) {
                $rawBytes = file_get_contents($filePath);
                if ($rawBytes === false) {
                    return ['success' => false, 'error' => 'Failed to read media file bytes'];
                }
                $mediaPart = [
                    'inline_data' => [
                        'mime_type' => $mimeType,
                        'data' => base64_encode($rawBytes),
                    ],
                ];
            } else {
                $upload = $this->uploadToGeminiFilesApi($baseUrl, $apiKey, $filePath, $mimeType, $filename, $fileSize);
                if (! $upload['success']) {
                    return ['success' => false, 'error' => $upload['error']];
                }
                $uploadedFileName = $upload['name'];
                $mediaPart = [
                    'file_data' => [
                        'mime_type' => $mimeType,
                        'file_uri' => $upload['uri'],
                    ],
                ];
            }

            $prompt = "Transcribe this meeting recording accurately and verbatim in its original spoken language(s) (Indonesian, English, or mixed).\n"
                . "Rules:\n"
                . "1. Label speaker turns clearly when distinct speakers are audible (e.g., Speaker 1:, Speaker 2:, or actual names if introduced).\n"
                . "2. Preserve key business details, numbers, product names, dates, budgets, and commitments accurately.\n"
                . "3. Do NOT summarize, do NOT add commentary, and do NOT wrap in markdown code fences. Return ONLY the clean plain-text transcript.";

            $body = [
                'contents' => [
                    [
                        'parts' => [
                            $mediaPart,
                            ['text' => $prompt],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'temperature' => 0.1,
                    'maxOutputTokens' => 8192,
                ],
            ];

            $endpoint = "{$baseUrl}/models/{$modelName}:generateContent";
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $endpoint,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_TIMEOUT => 180,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_POSTFIELDS => json_encode($body),
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    "x-goog-api-key: {$apiKey}",
                ],
            ]);

            $response = curl_exec($ch);
            $httpStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($response === false) {
                return ['success' => false, 'error' => 'Gemini cURL error: ' . $curlError];
            }

            $decoded = json_decode($response, true);
            if ($httpStatus < 200 || $httpStatus >= 300 || ! is_array($decoded)) {
                $msg = $decoded['error']['message'] ?? substr(strip_tags((string) $response), 0, 200);

                return ['success' => false, 'error' => "Gemini HTTP {$httpStatus}: {$msg}"];
            }

            $parts = $decoded['candidates'][0]['content']['parts'] ?? [];
            $text = collect($parts)->pluck('text')->filter()->implode("\n");

            if (trim($text) === '') {
                return ['success' => false, 'error' => 'Gemini returned an empty transcript.'];
            }

            return [
                'success' => true,
                'text' => $text,
                'model' => $modelName,
                'prompt_tokens' => $decoded['usageMetadata']['promptTokenCount'] ?? null,
                'completion_tokens' => $decoded['usageMetadata']['candidatesTokenCount'] ?? null,
            ];
        } finally {
            if ($uploadedFileName) {
                $this->deleteGeminiFile($baseUrl, $apiKey, $uploadedFileName);
            }
        }
    }

    /**
     * Stream-upload large audio/video (> 15MB) to Gemini Files API and wait until ACTIVE.
     */
    private function uploadToGeminiFilesApi(
        string $baseUrl,
        string $apiKey,
        string $filePath,
        string $mimeType,
        string $filename,
        int $fileSize
    ): array {
        $uploadRoot = preg_replace('#/v1beta$#', '', $baseUrl) . '/upload/v1beta/files';

        // 1. Initiate resumable upload session
        $responseHeaders = [];
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $uploadRoot,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_POSTFIELDS => json_encode(['file' => ['display_name' => $filename]]),
            CURLOPT_HTTPHEADER => [
                "x-goog-api-key: {$apiKey}",
                'X-Goog-Upload-Protocol: resumable',
                'X-Goog-Upload-Command: start',
                "X-Goog-Upload-Header-Content-Length: {$fileSize}",
                "X-Goog-Upload-Header-Content-Type: {$mimeType}",
                'Content-Type: application/json',
            ],
            CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$responseHeaders) {
                $parts = explode(':', $header, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($header);
            },
        ]);

        $initBody = curl_exec($ch);
        $initStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $initError = curl_error($ch);
        curl_close($ch);

        if ($initBody === false || $initStatus < 200 || $initStatus >= 300) {
            return ['success' => false, 'error' => "Gemini File API init failed (HTTP {$initStatus}): " . ($initError ?: substr((string) $initBody, 0, 150))];
        }

        $uploadUrl = $responseHeaders['x-goog-upload-url'] ?? null;
        if (! $uploadUrl) {
            return ['success' => false, 'error' => 'Gemini File API did not return upload URL.'];
        }

        // 2. Stream binary file directly from disk
        $fp = fopen($filePath, 'rb');
        if (! $fp) {
            return ['success' => false, 'error' => 'Unable to open media file for streaming upload.'];
        }

        try {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $uploadUrl,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_PUT => true,
                CURLOPT_INFILE => $fp,
                CURLOPT_INFILESIZE => $fileSize,
                CURLOPT_TIMEOUT => 150,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_HTTPHEADER => [
                    "Content-Length: {$fileSize}",
                    'X-Goog-Upload-Offset: 0',
                    'X-Goog-Upload-Command: upload, finalize',
                ],
            ]);

            $uploadBody = curl_exec($ch);
            $uploadStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $uploadError = curl_error($ch);
            curl_close($ch);
        } finally {
            fclose($fp);
        }

        if ($uploadBody === false || $uploadStatus < 200 || $uploadStatus >= 300) {
            return ['success' => false, 'error' => "Gemini File upload failed (HTTP {$uploadStatus}): " . ($uploadError ?: substr((string) $uploadBody, 0, 150))];
        }

        $fileInfo = json_decode($uploadBody, true)['file'] ?? null;
        if (! $fileInfo || empty($fileInfo['uri']) || empty($fileInfo['name'])) {
            return ['success' => false, 'error' => 'Gemini File upload response missing URI/name.'];
        }

        // 3. Poll until file processing state is ACTIVE (videos require server-side processing)
        $state = $fileInfo['state'] ?? 'ACTIVE';
        $fileName = $fileInfo['name'];
        $attempts = 0;

        while ($state === 'PROCESSING' && $attempts < 20) {
            sleep(3);
            $attempts++;

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => "{$baseUrl}/{$fileName}",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPHEADER => ["x-goog-api-key: {$apiKey}"],
            ]);
            $pollBody = curl_exec($ch);
            curl_close($ch);

            $pollDecoded = json_decode((string) $pollBody, true);
            $state = $pollDecoded['state'] ?? 'FAILED';
            if ($state === 'FAILED') {
                return ['success' => false, 'error' => 'Gemini failed to process uploaded media file.'];
            }
        }

        if ($state !== 'ACTIVE') {
            return ['success' => false, 'error' => "Gemini media processing timed out (state: {$state})."];
        }

        return [
            'success' => true,
            'uri' => $fileInfo['uri'],
            'name' => $fileName,
        ];
    }

    private function deleteGeminiFile(string $baseUrl, string $apiKey, string $fileName): void
    {
        try {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => "{$baseUrl}/{$fileName}",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => 'DELETE',
                CURLOPT_TIMEOUT => 15,
                CURLOPT_HTTPHEADER => ["x-goog-api-key: {$apiKey}"],
            ]);
            curl_exec($ch);
            curl_close($ch);
        } catch (\Throwable) {
            // Best-effort cleanup
        }
    }

    /**
     * Transcribe audio/mp4/webm via OpenAI /audio/transcriptions API.
     */
    private function transcribeWithOpenAi(
        AiProvider $provider,
        string $modelName,
        string $filePath,
        string $mimeType,
        string $filename
    ): array {
        $apiKey = $provider->decrypted_api_key;
        $baseUrl = rtrim($provider->base_url ?: 'https://api.openai.com/v1', '/');
        $endpoint = "{$baseUrl}/audio/transcriptions";

        $cfile = new \CURLFile($filePath, $mimeType, $filename);
        $postFields = [
            'file' => $cfile,
            'model' => $modelName,
            'response_format' => 'text',
        ];

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $endpoint,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_POSTFIELDS => $postFields,
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$apiKey}",
            ],
        ]);

        $response = curl_exec($ch);
        $httpStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return ['success' => false, 'error' => 'OpenAI cURL error: ' . $curlError];
        }

        if ($httpStatus < 200 || $httpStatus >= 300) {
            $decoded = json_decode((string) $response, true);
            $msg = $decoded['error']['message'] ?? substr(strip_tags((string) $response), 0, 200);

            return ['success' => false, 'error' => "OpenAI HTTP {$httpStatus}: {$msg}"];
        }

        $text = trim((string) $response);
        if ($text === '') {
            return ['success' => false, 'error' => 'OpenAI returned an empty transcript.'];
        }

        return [
            'success' => true,
            'text' => $text,
            'model' => $modelName,
        ];
    }

    /**
     * Transcribe audio via OpenRouter multimodal chat completions (input_audio).
     */
    private function transcribeWithOpenRouterAudio(
        AiProvider $provider,
        string $modelName,
        string $filePath,
        string $mimeType,
        string $filename
    ): array {
        $apiKey = $provider->decrypted_api_key;
        $baseUrl = rtrim($provider->base_url ?: 'https://openrouter.ai/api/v1', '/');
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $format = in_array($ext, ['wav', 'mp3', 'm4a', 'ogg', 'aac', 'flac'], true) ? $ext : 'mp3';

        $rawBytes = file_get_contents($filePath);
        if ($rawBytes === false) {
            return ['success' => false, 'error' => 'Failed to read audio file bytes.'];
        }

        $body = [
            'model' => $modelName,
            'messages' => [
                [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'Transcribe this meeting audio verbatim in its original spoken language(s) with speaker labels (e.g. Speaker 1:, Speaker 2:). Return ONLY the plain text transcript without markdown or summary.',
                        ],
                        [
                            'type' => 'input_audio',
                            'input_audio' => [
                                'data' => base64_encode($rawBytes),
                                'format' => $format,
                            ],
                        ],
                    ],
                ],
            ],
            'max_tokens' => 8192,
        ];

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => "{$baseUrl}/chat/completions",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                "Authorization: Bearer {$apiKey}",
            ],
        ]);

        $response = curl_exec($ch);
        $httpStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return ['success' => false, 'error' => 'OpenRouter cURL error: ' . $curlError];
        }

        $decoded = json_decode((string) $response, true);
        if ($httpStatus < 200 || $httpStatus >= 300 || ! is_array($decoded)) {
            $msg = $decoded['error']['message'] ?? substr(strip_tags((string) $response), 0, 200);

            return ['success' => false, 'error' => "OpenRouter HTTP {$httpStatus}: {$msg}"];
        }

        $text = trim((string) ($decoded['choices'][0]['message']['content'] ?? ''));
        if ($text === '') {
            return ['success' => false, 'error' => 'OpenRouter returned an empty transcript.'];
        }

        return [
            'success' => true,
            'text' => $text,
            'model' => $modelName,
            'prompt_tokens' => $decoded['usage']['prompt_tokens'] ?? null,
            'completion_tokens' => $decoded['usage']['completion_tokens'] ?? null,
        ];
    }

    private function normalizeMimeType(string $mimeType, string $filename, string $sourceType): string
    {
        if ($mimeType && $mimeType !== 'application/octet-stream') {
            return $mimeType;
        }

        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return match ($ext) {
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'm4a' => 'audio/mp4',
            'ogg', 'opus' => 'audio/ogg',
            'aac' => 'audio/aac',
            'flac' => 'audio/flac',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'webm' => $sourceType === 'audio' ? 'audio/webm' : 'video/webm',
            'mkv' => 'video/x-matroska',
            default => $sourceType === 'video' ? 'video/mp4' : 'audio/mpeg',
        };
    }

    private function logAiRequest(
        ?AiModel $model,
        AiProvider $provider,
        string $modelName,
        ?int $promptTokens,
        ?int $completionTokens,
        int $latencyMs,
        string $status,
        ?string $error,
        bool $isFallback
    ): void {
        try {
            if ($model) {
                AiRequest::create([
                    'ai_model_id' => $model->id,
                    'user_id' => auth()->id(),
                    'function_name' => 'meeting_transcription',
                    'prompt_tokens' => $promptTokens,
                    'completion_tokens' => $completionTokens,
                    'estimated_cost_usd' => 0,
                    'pricing_basis' => 'estimated',
                    'cost_currency_code' => 'USD',
                    'cost_converted' => 0,
                    'exchange_rate_snapshot' => 1.0,
                    'latency_ms' => $latencyMs,
                    'status' => $status,
                    'error_message' => $error,
                    'fallback_used' => $isFallback,
                ]);
            }

            $provider->forceFill([
                'last_used_at' => now(),
                'last_used_model' => $modelName,
            ])->save();
        } catch (\Throwable $e) {
            Log::warning('Failed to log meeting_transcription AI request', ['error' => $e->getMessage()]);
        }
    }

    private function fail(string $error): array
    {
        return [
            'success' => false,
            'text' => null,
            'provider' => null,
            'model' => null,
            'error' => $error,
        ];
    }
}
