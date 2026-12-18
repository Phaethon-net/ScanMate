<?php
declare(strict_types=1);

/** Writes JPEG pages into a PDF without any extension or library (JPEG is embedded as-is). */
final class PdfWriter
{
    /** @return array{w:int, h:int, c:int} */
    public static function jpegInfo(string $jpg): array
    {
        $len = strlen($jpg);
        $i = 2;
        while ($i + 9 < $len) {
            if ($jpg[$i] !== "\xFF") { $i++; continue; }
            $marker = ord($jpg[$i + 1]);
            if ($marker === 0xFF) { $i++; continue; }
            if ($marker === 0xD8 || $marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) { $i += 2; continue; }
            $segLen = unpack('n', substr($jpg, $i + 2, 2))[1];
            // SOF0..SOF15 except DHT(C4), JPG(C8), DAC(CC)
            if ($marker >= 0xC0 && $marker <= 0xCF && !in_array($marker, [0xC4, 0xC8, 0xCC], true)) {
                $h = unpack('n', substr($jpg, $i + 5, 2))[1];
                $w = unpack('n', substr($jpg, $i + 7, 2))[1];
                $c = ord($jpg[$i + 9]);
                return ['w' => $w, 'h' => $h, 'c' => $c];
            }
            $i += 2 + $segLen;
        }
        throw new Problem('A scanned page could not be read (damaged JPEG).', 'scan');
    }

    /** @param list<string> $jpegs */
    public static function build(array $jpegs, int $dpi, string $title = ''): string
    {
        $objs = [];      // index => body (1-based object numbers)
        $kids = [];
        $n = count($jpegs);
        // 1 = catalog, 2 = pages, 3 = info, then per page: page, content, image
        $next = 4;
        foreach ($jpegs as $k => $jpg) {
            $info = self::jpegInfo($jpg);
            $wPt = round($info['w'] * 72 / $dpi, 2);
            $hPt = round($info['h'] * 72 / $dpi, 2);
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
        $objs[3] = '<< /Producer (ScanMate Web) /Title ' . self::str($title) . ' /CreationDate (D:' . date('YmdHis') . ') >>';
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

    private static function str(string $s): string
    {
        $s = preg_replace('/[^\x20-\x7E]/', '?', $s) ?? '';
        return '(' . strtr($s, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']) . ')';
    }
}
