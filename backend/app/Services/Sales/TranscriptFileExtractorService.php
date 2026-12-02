<?php

namespace App\Services\Sales;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Smalot\PdfParser\Parser as PdfParser;
use ZipArchive;

/**
 * Extracts and normalizes readable text from transcript and WhatsApp export files
 * (.txt, .vtt, .srt, .docx, .pdf, and WhatsApp .zip exports containing _chat.txt).
 */
class TranscriptFileExtractorService
{
    public const TEXT_EXTENSIONS = ['txt', 'vtt', 'srt', 'docx', 'pdf', 'zip'];
    public const AUDIO_EXTENSIONS = ['mp3', 'wav', 'm4a', 'ogg', 'aac', 'flac', 'opus', 'amr'];
    public const VIDEO_EXTENSIONS = ['mp4', 'mov', 'webm', 'mkv'];

    public function extractFromUploadedFile(UploadedFile $file): ?string
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $realPath = $file->getRealPath();

        if (! $realPath || ! is_readable($realPath)) {
            return null;
        }

        return match ($extension) {
            'txt' => $this->normalizePlainText((string) file_get_contents($realPath)),
            'vtt', 'srt' => $this->cleanSubtitleTranscript((string) file_get_contents($realPath)),
            'docx' => $this->extractFromDocx($realPath),
            'pdf' => $this->extractFromPdf($realPath),
            'zip' => $this->extractFromWhatsAppZip($realPath),
            default => null,
        };
    }

    /**
     * Normalize plain text / WhatsApp chat exports (remove UTF-8 BOM, invisible directional characters, excess blanks).
     */
    public function normalizePlainText(string $text): ?string
    {
        // Strip UTF-8 BOM
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        // Strip WhatsApp directional/invisible formatting markers (LRM, RLM, LRE..PDF, BOM)
        $text = preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{FEFF}]/u', '', $text) ?? $text;
        // Normalize CRLF / CR to LF
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // Collapse 3+ consecutive blank lines
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        $trimmed = trim($text);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Strip WEBVTT headers, cue sequence numbers, and timestamp arrows to save AI tokens and prevent timeouts.
     */
    public function cleanSubtitleTranscript(string $raw): ?string
    {
        $normalized = $this->normalizePlainText($raw);
        if (! $normalized) {
            return null;
        }

        $lines = explode("\n", $normalized);
        $cleaned = [];
        $lastLine = null;

        foreach ($lines as $line) {
            $trim = trim($line);

            if ($trim === '' || strtoupper($trim) === 'WEBVTT' || str_starts_with(strtoupper($trim), 'NOTE ')) {
                continue;
            }

            // Skip SRT/VTT cue numbers (digits only)
            if (preg_match('/^\d+$/', $trim)) {
                continue;
            }

            // Skip timestamp lines like 00:01:23.450 --> 00:01:26.120 or 00:01:23,450 --> 00:01:26,120
            if (preg_match('/^\d{1,2}:\d{2}(?::\d{2})?[.,]\d{3}\s*-->\s*\d{1,2}:\d{2}(?::\d{2})?[.,]\d{3}/', $trim)) {
                continue;
            }

            // Convert VTT speaker voice tags <v Speaker Name>Hello</v> -> Speaker Name: Hello
            $trim = preg_replace('/<v\s+([^>]+)>/i', '$1: ', $trim) ?? $trim;
            $trim = strip_tags($trim);
            $trim = trim($trim);

            if ($trim === '' || $trim === $lastLine) {
                continue;
            }

            $cleaned[] = $trim;
            $lastLine = $trim;
        }

        $joined = trim(implode("\n", $cleaned));

        return $joined !== '' ? $joined : null;
    }

    private function extractFromDocx(string $path): ?string
    {
        if (! class_exists(ZipArchive::class)) {
            return null;
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return null;
        }

        try {
            $xmlContent = $zip->getFromName('word/document.xml');
            if ($xmlContent === false) {
                return null;
            }

            // Preserve paragraph and line breaks before stripping XML tags
            $xmlContent = preg_replace('/<\/w:p>/', "\n", $xmlContent) ?? $xmlContent;
            $xmlContent = preg_replace('/<w:br\s*\/>/', "\n", $xmlContent) ?? $xmlContent;
            $xmlContent = preg_replace('/<w:tab\s*\/>/', ' ', $xmlContent) ?? $xmlContent;

            $plain = html_entity_decode(strip_tags($xmlContent), ENT_QUOTES | ENT_XML1, 'UTF-8');

            return $this->normalizePlainText($plain);
        } finally {
            $zip->close();
        }
    }

    private function extractFromPdf(string $path): ?string
    {
        try {
            $parser = new PdfParser();
            $pdf = $parser->parseFile($path);
            $text = $pdf->getText();

            return $this->normalizePlainText($text);
        } catch (\Throwable $e) {
            Log::warning('TranscriptFileExtractorService failed to parse PDF', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function extractFromWhatsAppZip(string $path): ?string
    {
        if (! class_exists(ZipArchive::class)) {
            return null;
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return null;
        }

        try {
            $preferredEntry = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_starts_with($name, '__MACOSX/') || str_ends_with($name, '/')) {
                    continue;
                }
                if (strtolower(basename($name)) === '_chat.txt') {
                    $preferredEntry = $name;
                    break;
                }
                if (str_ends_with(strtolower($name), '.txt') && $preferredEntry === null) {
                    $preferredEntry = $name;
                }
            }

            if ($preferredEntry === null) {
                return null;
            }

            $content = $zip->getFromName($preferredEntry);
            if ($content === false) {
                return null;
            }

            return $this->normalizePlainText($content);
        } finally {
            $zip->close();
        }
    }
}
