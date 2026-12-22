<?php
declare(strict_types=1);

/** Writes JPEG pages into a PDF without any extension or library (JPEG is embedded as-is). */
final class PdfWriter
{
    /**
     * Size, colour components and (if the JPEG says) resolution of a JPEG.
     * dpi comes from the JFIF header; null if absent, not in dots per inch/cm, or implausible.
     * @return array{w:int, h:int, c:int, dpi:?int}
     */
    public static function jpegInfo(string $jpg): array
    {
        $len = strlen($jpg);
        $i = 2;
        $dpi = null;
        while ($i + 9 < $len) {
            if ($jpg[$i] !== "\xFF") { $i++; continue; }
            $marker = ord($jpg[$i + 1]);
            if ($marker === 0xFF) { $i++; continue; }
            if ($marker === 0xD8 || $marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) { $i += 2; continue; }
            $segLen = unpack('n', substr($jpg, $i + 2, 2))[1];
            // APP0 JFIF: "JFIF\0", version (2), units (1: 1 = dots/inch, 2 = dots/cm), Xdensity (2), Ydensity (2)
            if ($marker === 0xE0 && $segLen >= 14 && substr($jpg, $i + 4, 5) === "JFIF\0") {
                $units = ord($jpg[$i + 11]);
                $x = unpack('n', substr($jpg, $i + 12, 2))[1];
                $d = match ($units) { 1 => $x, 2 => (int)round($x * 2.54), default => 0 };
                if ($d >= 50 && $d <= 2400) $dpi = $d;
            }
            // SOF0..SOF15 except DHT(C4), JPG(C8), DAC(CC)
            if ($marker >= 0xC0 && $marker <= 0xCF && !in_array($marker, [0xC4, 0xC8, 0xCC], true)) {
                $h = unpack('n', substr($jpg, $i + 5, 2))[1];
                $w = unpack('n', substr($jpg, $i + 7, 2))[1];
                $c = ord($jpg[$i + 9]);
                return ['w' => $w, 'h' => $h, 'c' => $c, 'dpi' => $dpi];
            }
            $i += 2 + $segLen;
        }
        throw new Problem('A scanned page could not be read (damaged JPEG).', 'scan');
    }

    /**
     * @param list<string> $jpegs
     * @param int $dpi resolution that was asked for; used only for a page whose JPEG doesn't say
     *                 its own (the scanner may not deliver what was asked for, and then the PDF
     *                 page would come out the wrong physical size).
     */
    public static function build(array $jpegs, int $dpi, string $title = '', string $author = ''): string
    {
        $objs = [];      // index => body (1-based object numbers)
        $kids = [];
        $n = count($jpegs);
        // 1 = catalog, 2 = pages, 3 = info, then per page: page, content, image
        $next = 4;
        foreach ($jpegs as $k => $jpg) {
            $info = self::jpegInfo($jpg);
            $pageDpi = $info['dpi'] ?? $dpi;
            $wPt = round($info['w'] * 72 / $pageDpi, 2);
            $hPt = round($info['h'] * 72 / $pageDpi, 2);
            $page = $next++; $content = $next++; $img = $next++;
            $kids[] = "$page 0 R";
            $cs = match ($info['c']) { 1 => '/DeviceGray', 4 => '/DeviceCMYK /Decode [1 0 1 0 1 0 1 0]', default => '/DeviceRGB' };
            $stream = "q $wPt 0 0 $hPt 0 0 cm /Im0 Do Q";
            $objs[$page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $wPt $hPt] /Resources << /XObject << /Im0 $img 0 R >> >> /Contents $content 0 R >>";
            $objs[$content] = "<< /Length " . strlen($stream) . " >>\nstream\n$stream\nendstream";
            $objs[$img] = "<< /Type /XObject /Subtype /Image /Width {$info['w']} /Height {$info['h']} /ColorSpace $cs /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($jpg) . " >>\nstream\n" . $jpg . "\nendstream";
        }
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . "] /Count $n >>";
        $objs[3] = '<< /Producer (ScanMate Web) /Title ' . self::str($title)
                 . ($author !== '' ? ' /Author ' . self::str($author) : '')
                 . ' /CreationDate (D:' . date('YmdHis') . ') >>';
        ksort($objs);

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $num => $body) {
            $offsets[$num] = strlen($out);
            $out .= "$num 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($out);
        $count = count($objs) + 1;
        $out .= "xref\n0 $count\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) $out .= sprintf("%010d 00000 n \n", $offsets[$i]);
        $out .= "trailer\n<< /Size $count /Root 1 0 R /Info 3 0 R >>\nstartxref\n$xref\n%%EOF\n";
        return $out;
    }

    /** A PDF text string: plain ASCII as a literal, anything else (e.g. "Siân") as UTF-16 hex. */
    public static function str(string $s): string
    {
        $s = preg_replace('/[\x00-\x1F\x7F]/', ' ', $s) ?? '';
        if (preg_match('/^[\x20-\x7E]*$/', $s)) {
            return '(' . strtr($s, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']) . ')';
        }
        $utf16 = function_exists('iconv') ? @iconv('UTF-8', 'UTF-16BE//IGNORE', $s) : false;
        if ($utf16 === false) {
            return self::str(preg_replace('/[^\x20-\x7E]/', '?', $s) ?? '');
        }
        return '<FEFF' . strtoupper(bin2hex($utf16)) . '>';
    }
}
