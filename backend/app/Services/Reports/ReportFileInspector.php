<?php

namespace App\Services\Reports;

use Illuminate\Validation\ValidationException;

/**
 * Checks an uploaded report by its bytes before anything is stored. The extension and the browser's
 * Content-Type are ignored. The engine checks again (and parses fully) before OCR.
 */
class ReportFileInspector
{
    public const TYPES = [
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'webp' => 'image/webp',
    ];

    /** @return array{extension: string, mime: string} */
    public function inspect(string $bytes): array
    {
        $max = (int) config('reports.max_bytes');
        if ($bytes === '') {
            $this->fail('The file is empty.');
        }
        if (strlen($bytes) > $max) {
            $this->fail('The file is larger than ' . intdiv($max, 1024 * 1024) . ' MB.');
        }

        $extension = $this->sniff($bytes);
        if ($extension === null) {
            $this->fail('Unsupported file type. Upload a PDF, JPG, PNG or WEBP report.');
        }

        // finfo must agree with our magic-number check (a second, independent look at the bytes).
        $finfo = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
        if ($finfo !== self::TYPES[$extension] && ! ($extension === 'pdf' && $finfo === 'application/octet-stream')) {
            $this->fail('The file content does not match a supported report type.');
        }

        $extension === 'pdf' ? $this->checkPdf($bytes) : $this->checkImage($bytes);

        return ['extension' => $extension, 'mime' => self::TYPES[$extension]];
    }

    public function sniff(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, '%PDF-') => 'pdf',
            str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => 'png',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'jpg',
            strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP' => 'webp',
            default => null,
        };
    }

    private function checkPdf(string $bytes): void
    {
        if (! str_contains(substr($bytes, -2048), '%%EOF')) {
            $this->fail('The PDF is corrupt or incomplete.');
        }
        if (preg_match('/\/Encrypt\s/', $bytes)) {
            $this->fail('Password-protected or encrypted PDFs are not supported. Upload an unprotected copy.');
        }
        // A cheap page count (leaf /Type /Page objects). The engine counts exactly with a real parser.
        $pages = preg_match_all('/\/Type\s*\/Page(?![s\w])/', $bytes);
        $limit = (int) config('reports.max_pdf_pages');
        if ($pages > $limit) {
            $this->fail("The PDF has more than {$limit} pages.");
        }
    }

    private function checkImage(string $bytes): void
    {
        $size = @getimagesizefromstring($bytes);
        if ($size === false) {
            $this->fail('The image is corrupt or unreadable.');
        }
        if ($size[0] * $size[1] > (int) config('reports.max_image_pixels')) {
            $this->fail('The image has too many pixels.');
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => [$message]]);
    }
}
