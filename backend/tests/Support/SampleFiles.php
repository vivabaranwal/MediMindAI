<?php

namespace Tests\Support;

/**
 * Real files for upload tests, generated in the test (no network, no fixtures). The PDFs are written by
 * hand (a minimal valid PDF 1.4), images with GD.
 */
final class SampleFiles
{
    /** A PDF whose pages have a real text layer. */
    public static function textPdf(array $pages = ['Hemoglobin 9.1 g/dL 12.0 - 16.0']): string
    {
        return self::pdf(array_map(fn ($text) => ['text' => $text], $pages));
    }

    /** A PDF whose only page is a picture (no text layer), like a scanner produces. */
    public static function scannedPdf(): string
    {
        $jpeg = self::jpg(600, 400);
        [$w, $h] = getimagesizefromstring($jpeg);

        return self::pdf([['jpeg' => $jpeg, 'w' => $w, 'h' => $h]]);
    }

    public static function manyPagesPdf(int $pages): string
    {
        return self::pdf(array_fill(0, $pages, ['text' => 'Page text']));
    }

    /** Has an /Encrypt entry in the trailer, as a password-protected PDF does. */
    public static function encryptedPdf(): string
    {
        $pdf = self::textPdf();

        return str_replace("trailer\n<< /Size", "trailer\n<< /Encrypt 99 0 R /Size", $pdf);
    }

    public static function corruptPdf(): string
    {
        return "%PDF-1.7\n1 0 obj << /Type /Catalog garbage that never ends";
    }

    public static function exeRenamed(): string
    {
        return "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xFF\xFF" . str_repeat("\x00", 200) . 'This program cannot be run in DOS mode.';
    }

    public static function png(int $w = 300, int $h = 200): string
    {
        return self::gd($w, $h, fn ($img) => imagepng($img));
    }

    public static function jpg(int $w = 300, int $h = 200): string
    {
        return self::gd($w, $h, fn ($img) => imagejpeg($img, null, 85));
    }

    private static function gd(int $w, int $h, callable $encode): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        imagestring($img, 5, 10, 10, 'Hemoglobin 9.1 g/dL 12.0 - 16.0', imagecolorallocate($img, 0, 0, 0));
        ob_start();
        $encode($img);
        imagedestroy($img);

        return (string) ob_get_clean();
    }

    /** @param array<int, array{text?: string, jpeg?: string, w?: int, h?: int}> $pages */
    private static function pdf(array $pages): string
    {
        $objects = [];
        $pageIds = [];
        $next = 3; // 1 = catalog, 2 = pages
        $font = $next++;
        $objects[$font] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';

        foreach ($pages as $i => $page) {
            $pageId = $next++;
            $contentId = $next++;
            $resources = "/Font << /F1 {$font} 0 R >>";
            if (isset($page['jpeg'])) {
                $imgId = $next++;
                $objects[$imgId] = "<< /Type /XObject /Subtype /Image /Width {$page['w']} /Height {$page['h']} /ColorSpace /DeviceRGB "
                    . "/BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($page['jpeg']) . " >>\nstream\n{$page['jpeg']}\nendstream";
                $resources .= " /XObject << /Im1 {$imgId} 0 R >>";
                $stream = "q 500 0 0 333 50 400 cm /Im1 Do Q";
            } else {
                $text = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $page['text']);
                $stream = "BT /F1 12 Tf 50 750 Td ({$text}) Tj ET";
            }
            $objects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n{$stream}\nendstream";
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << {$resources} >> /Contents {$contentId} 0 R >>";
            $pageIds[] = $pageId;
        }

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', array_map(fn ($id) => "{$id} 0 R", $pageIds)) . '] /Count ' . count($pageIds) . ' >>';
        ksort($objects);

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($out);
            $out .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }

        return $out . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }
}
