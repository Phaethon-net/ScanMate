<?php
declare(strict_types=1);

/**
 * Minimal eSCL (AirScan / Mopria scan) client. eSCL is plain HTTP + XML:
 *   GET  {base}/ScannerCapabilities
 *   GET  {base}/ScannerStatus
 *   POST {base}/ScanJobs              (ScanSettings XML) -> 201 + Location
 *   GET  {job}/NextDocument           -> one page (200), not ready (503), no more pages (404)
 *   DELETE {job}
 */
final class Escl
{
    private string $base;
    private ?array $caps = null;
    /** Resolution actually used by the last scan (may differ from config if unsupported). */
    public int $lastDpi = 300;

    public function __construct(private array $cfg)
    {
        $this->base = rtrim((string)$cfg['scanner_url'], '/');
    }

    // ---------------------------------------------------------------- HTTP

    /** @return array{status:int, body:string, headers:array<string,string>} */
    private function request(string $method, string $url, ?string $body = null, int $timeout = 15): array
    {
        $ch = curl_init($url);
        $headers = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => (bool)$this->cfg['scanner_verify_tls'],
            CURLOPT_SSL_VERIFYHOST => $this->cfg['scanner_verify_tls'] ? 2 : 0,
            CURLOPT_PROXY => '',                  // scanner is on the LAN: never use a proxy
            CURLOPT_NOPROXY => '*',
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
                $p = strpos($line, ':');
                if ($p !== false) $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            // application/xml, not text/xml: Brother (MFC-J6540DW, MFC-L2710DW) accept a
            // text/xml ScanJobs POST with 201 but ignore the whole body and scan at their
            // defaults (200 dpi colour, Letter-sized area), whatever resolution, colour or
            // region was asked for. Both honour the same settings sent as application/xml.
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/xml']);
        }
        $res = curl_exec($ch);
        if ($res === false) {
            $err = curl_error($ch);
            $no = curl_errno($ch);
            curl_close($ch);
            scanmate_log("eSCL $method $url failed: $err");
            if ($no === CURLE_OPERATION_TIMEDOUT) {
                throw new Problem('The scanner stopped responding part-way through. Check it is switched on and not showing an error, then try again.', 'scan');
            }
            throw new Problem("Can't reach the scanner ({$this->cfg['scanner_name']}). Check it is switched on and connected to the network, and that its address in config.php is right. ($err)", 'scan');
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => (string)$res, 'headers' => $headers];
    }

    private static function xml(string $body): DOMXPath
    {
        $doc = new DOMDocument();
        if ($body === '' || !@$doc->loadXML($body, LIBXML_NONET)) {
            throw new Problem('The scanner sent a reply ScanMate could not understand. Does the scanner url in config.php point at its eSCL address (ending /eSCL)?', 'scan');
        }
        return new DOMXPath($doc);
    }

    /** First text value of an element by local name, anywhere under $ctx. */
    private static function val(DOMXPath $x, string $name, ?DOMNode $ctx = null): ?string
    {
        $n = $x->query(".//*[local-name()='$name']", $ctx ?? $x->document->documentElement);
        return ($n && $n->length) ? trim($n->item(0)->textContent) : null;
    }

    // ---------------------------------------------------------------- capabilities / status

    public function capabilities(): array
    {
        if ($this->caps !== null) return $this->caps;
        $r = $this->request('GET', $this->base . '/ScannerCapabilities');
        if ($r['status'] !== 200) {
            throw new Problem("The scanner answered but not as an eSCL scanner (HTTP {$r['status']}). Check the scanner url in config.php ends with /eSCL.", 'scan');
        }
        $x = self::xml($r['body']);
        $caps = [
            'version' => self::val($x, 'Version') ?? '2.0',
            'make_model' => self::val($x, 'MakeAndModel') ?? '',
            'sources' => [],
        ];
        foreach (['Platen' => 'PlatenInputCaps', 'Feeder' => 'AdfSimplexInputCaps', 'FeederDuplex' => 'AdfDuplexInputCaps'] as $key => $el) {
            $nodes = $x->query("//*[local-name()='$el']");
            if (!$nodes->length) continue;
            $n = $nodes->item(0);
            $res = [];
            foreach ($x->query(".//*[local-name()='XResolution']", $n) as $r2) $res[] = (int)trim($r2->textContent);
            $modes = [];
            foreach ($x->query(".//*[local-name()='ColorMode']", $n) as $m) $modes[] = trim($m->textContent);
            $formats = [];
            foreach ($x->query(".//*[local-name()='DocumentFormat' or local-name()='DocumentFormatExt']", $n) as $f) $formats[] = trim($f->textContent);
            $caps['sources'][$key] = [
                'max_width' => (int)(self::val($x, 'MaxWidth', $n) ?? 0),
                'max_height' => (int)(self::val($x, 'MaxHeight', $n) ?? 0),
                'resolutions' => array_values(array_unique($res)),
                'colour_modes' => array_values(array_unique($modes)),
                'formats' => array_values(array_unique($formats)),
            ];
        }
        // Brother and others put Duplex support as a flag under Adf.
        if (!isset($caps['sources']['FeederDuplex']) && isset($caps['sources']['Feeder'])) {
            $opt = $x->query("//*[local-name()='Adf']//*[local-name()='AdfOptions']/*[local-name()='AdfOption']");
            foreach ($opt as $o) if (trim($o->textContent) === 'Duplex') $caps['sources']['FeederDuplex'] = $caps['sources']['Feeder'];
        }
        return $this->caps = $caps;
    }

    /** @return array{state:string, adf:?string} */
    public function status(): array
    {
        $r = $this->request('GET', $this->base . '/ScannerStatus');
        if ($r['status'] !== 200) throw new Problem("The scanner's status page didn't answer (HTTP {$r['status']}).", 'scan');
        $x = self::xml($r['body']);
        return ['state' => self::val($x, 'State') ?? 'Unknown', 'adf' => self::val($x, 'AdfState')];
    }

    public static function adfProblem(?string $adf): ?string
    {
        return match ($adf) {
            'ScannerAdfJam' => 'Paper is jammed in the document feeder. Clear it, then try again.',
            'ScannerAdfDoorOpen', 'ScannerAdfHatchOpen' => 'The document feeder cover is open. Close it, then try again.',
            'ScannerAdfEmpty' => 'The document feeder is empty. Load the pages face up, then try again.',
            'ScannerAdfMispick', 'ScannerAdfMultipickDetected' => 'The feeder picked up the pages wrongly. Reload them, then try again.',
            default => null,
        };
    }

    // ---------------------------------------------------------------- scanning

    /**
     * Scan and return the pages as JPEG byte strings.
     * @return list<string>
     */
    public function scan(): array
    {
        $cfg = $this->cfg;
        $caps = $this->capabilities();
        $feeder = $cfg['source'] === 'Feeder';
        $duplex = $feeder && $cfg['duplex'];
        $key = $duplex && isset($caps['sources']['FeederDuplex']) ? 'FeederDuplex' : ($feeder ? 'Feeder' : 'Platen');
        if (!isset($caps['sources'][$key])) {
            $key = array_key_first($caps['sources']) ?? 'Platen';
            if ($feeder && $key !== 'Feeder') throw new Problem('This scanner has no document feeder. Set source to Platen in config.php.', 'scan');
        }
        $src = $caps['sources'][$key] ?? ['max_width' => 0, 'max_height' => 0, 'resolutions' => [], 'colour_modes' => [], 'formats' => []];

        $status = $this->status();
        if ($status['state'] === 'Down' || $status['state'] === 'Stopped') {
            throw new Problem('The scanner says it is not ready (' . $status['state'] . '). Check its screen for an error such as a paper jam, open cover or ink problem.', 'scan');
        }
        // Don't pre-block on 'empty': some scanners only update AdfState once a job starts.
        if ($feeder && $status['adf'] !== 'ScannerAdfEmpty' && ($p = self::adfProblem($status['adf']))) throw new Problem($p, 'scan');
        if (!$feeder && in_array($status['adf'], ['ScannerAdfLoaded'], true)) {
            // Many scanners scan from the feeder whenever paper is in it, whatever we ask.
            throw new Problem('There is paper in the document feeder. Take it out (ScanMate is set to scan from the glass), then try again.', 'scan');
        }

        $dpi = (int)$cfg['dpi'];
        if ($src['resolutions'] && !in_array($dpi, $src['resolutions'], true)) {
            $dpi = self::closest($dpi, $src['resolutions']);
        }
        $this->lastDpi = $dpi;
        $mode = $cfg['colour'];
        if ($src['colour_modes'] && !in_array($mode, $src['colour_modes'], true)) $mode = $src['colour_modes'][0];

        // Region in 1/300 inch.
        [$w, $h] = $cfg['paper'] === 'Letter' ? [2550, 3300] : [2480, 3508];
        if ($src['max_width']) $w = min($w, $src['max_width']);
        if ($src['max_height']) $h = min($h, $src['max_height']);

        $inputSource = $feeder ? 'Feeder' : 'Platen';
        $duplexXml = $feeder ? '<scan:Duplex>' . ($duplex ? 'true' : 'false') . '</scan:Duplex>' : '';
        $compression = $cfg['jpeg_quality'] !== null
            ? '<scan:CompressionFactor>' . max(0, min(100, 100 - (int)$cfg['jpeg_quality'])) . '</scan:CompressionFactor>' : '';
        $version = htmlspecialchars($caps['version']);
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<scan:ScanSettings xmlns:scan="http://schemas.hp.com/imaging/escl/2011/05/03" xmlns:pwg="http://www.pwg.org/schemas/2010/12/sm">
  <pwg:Version>$version</pwg:Version>
  <scan:Intent>Document</scan:Intent>
  <pwg:ScanRegions>
    <pwg:ScanRegion>
      <pwg:ContentRegionUnits>escl:ThreeHundredthsOfInches</pwg:ContentRegionUnits>
      <pwg:XOffset>0</pwg:XOffset>
      <pwg:YOffset>0</pwg:YOffset>
      <pwg:Width>$w</pwg:Width>
      <pwg:Height>$h</pwg:Height>
    </pwg:ScanRegion>
  </pwg:ScanRegions>
  <pwg:InputSource>$inputSource</pwg:InputSource>
  <scan:ColorMode>$mode</scan:ColorMode>
  <scan:XResolution>$dpi</scan:XResolution>
  <scan:YResolution>$dpi</scan:YResolution>
  <pwg:DocumentFormat>image/jpeg</pwg:DocumentFormat>
  <scan:DocumentFormatExt>image/jpeg</scan:DocumentFormatExt>
  $duplexXml$compression
</scan:ScanSettings>
XML;

        scanmate_log("Scan start on {$cfg['scanner_name']}: $inputSource $mode {$dpi}dpi {$w}x{$h}" . ($duplex ? ' duplex' : ''));
        $job = $this->createJob($xml);
        try {
            $pages = [];
            $deadline = time() + (int)$cfg['scan_timeout'];
            while (true) {
                $r = $this->request('GET', $job . '/NextDocument', null, max(10, $deadline - time()));
                if ($r['status'] === 200) {
                    if (!str_starts_with($r['body'], "\xFF\xD8")) {
                        throw new Problem('The scanner sent the page in a format ScanMate does not handle (expected JPEG).', 'scan');
                    }
                    $pages[] = $r['body'];
                    if (!$feeder) break;          // glass: one page per Go
                    continue;
                }
                if ($r['status'] === 404 || $r['status'] === 410) break;   // no more pages
                if ($r['status'] === 503) {                             // warming up / still scanning
                    if (time() >= $deadline) throw new Problem('The scanner took too long to scan. Check its screen for a message, then try again.', 'scan');
                    usleep(1_000_000);
                    continue;
                }
                if ($r['status'] === 409) {
                    $st = $this->status();
                    throw new Problem(self::adfProblem($st['adf']) ?? 'The scanner could not finish the scan (it reported a conflict). Check its screen, then try again.', 'scan');
                }
                throw new Problem("The scanner reported an error while scanning (HTTP {$r['status']}). Check its screen, then try again.", 'scan');
            }
        } finally {
            try { $this->request('DELETE', $job, null, 5); } catch (Throwable) { /* job may already be gone */ }
        }
        if (!$pages) {
            $st = $this->status();
            throw new Problem(self::adfProblem($st['adf']) ?? ($feeder
                ? 'No pages came through. Load the pages in the document feeder, then try again.'
                : 'The scanner finished without sending a page. Try again.'), 'scan');
        }
        scanmate_log('Scan done: ' . count($pages) . ' page(s)');
        return $pages;
    }

    private function createJob(string $xml): string
    {
        for ($attempt = 0; ; $attempt++) {
            $r = $this->request('POST', $this->base . '/ScanJobs', $xml);
            if ($r['status'] === 201 || $r['status'] === 200) {
                $loc = $r['headers']['location'] ?? '';
                if ($loc === '') throw new Problem('The scanner accepted the scan but did not say where to collect it.', 'scan');
                return rtrim(self::resolve($this->base, $loc), '/');
            }
            if ($r['status'] === 503 && $attempt < 5) { usleep(2_000_000); continue; }
            if ($r['status'] === 503) {
                throw new Problem('The scanner is busy (someone may be copying or scanning on it). Wait for it to finish, then try again.', 'scan');
            }
            if ($r['status'] === 409) {
                $st = $this->status();
                throw new Problem(self::adfProblem($st['adf']) ?? 'The scanner refused to start (it may be busy or showing an error). Check its screen, then try again.', 'scan');
            }
            scanmate_log("ScanJobs refused HTTP {$r['status']}: " . substr($r['body'], 0, 300));
            throw new Problem("The scanner refused the scan settings (HTTP {$r['status']}). See the log for details.", 'scan');
        }
    }

    private static function resolve(string $base, string $loc): string
    {
        if (preg_match('#^https?://#i', $loc)) {
            // Some scanners report their own hostname; keep the host we were configured with.
            $b = parse_url($base);
            $l = parse_url($loc);
            return $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '') . ($l['path'] ?? '');
        }
        $b = parse_url($base);
        $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        if ($loc[0] === '/') return $origin . $loc;
        return $base . '/' . $loc;
    }

    private static function closest(int $want, array $options): int
    {
        usort($options, fn($a, $b) => abs($a - $want) <=> abs($b - $want) ?: $b <=> $a);
        return (int)$options[0];
    }
}
