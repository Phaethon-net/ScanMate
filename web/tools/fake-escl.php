<?php
// A pretend eSCL scanner for testing ScanMate Web without hardware.
//   php -d extension=gd -S 127.0.0.1:8090 tools/fake-escl.php   (needs GD for the page images)
// Then set scanner_url to http://127.0.0.1:8090/eSCL.
// Simulate faults by writing a word to <temp>/fake-escl/mode: busy | down | jam | loaded | empty | timeout | normal
declare(strict_types=1);
$dir = sys_get_temp_dir() . '/fake-escl';
@mkdir($dir);
$mode = trim((string)@file_get_contents("$dir/mode")) ?: 'normal';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$m = $_SERVER['REQUEST_METHOD'];
@file_put_contents("$dir/requests.log", "$m $path\n", FILE_APPEND);

function xml(string $s): void { header('Content-Type: text/xml'); echo $s; exit; }

if ($path === '/eSCL/ScannerCapabilities') {
    $src = fn($el) => "<scan:$el><scan:SettingProfiles><scan:SettingProfile><scan:ColorModes><scan:ColorMode>RGB24</scan:ColorMode><scan:ColorMode>Grayscale8</scan:ColorMode></scan:ColorModes>
      <scan:DocumentFormats><pwg:DocumentFormat>image/jpeg</pwg:DocumentFormat><pwg:DocumentFormat>application/pdf</pwg:DocumentFormat></scan:DocumentFormats>
      <scan:SupportedResolutions><scan:DiscreteResolutions>
      <scan:DiscreteResolution><scan:XResolution>100</scan:XResolution><scan:YResolution>100</scan:YResolution></scan:DiscreteResolution>
      <scan:DiscreteResolution><scan:XResolution>200</scan:XResolution><scan:YResolution>200</scan:YResolution></scan:DiscreteResolution>
      <scan:DiscreteResolution><scan:XResolution>300</scan:XResolution><scan:YResolution>300</scan:YResolution></scan:DiscreteResolution>
      </scan:DiscreteResolutions></scan:SupportedResolutions></scan:SettingProfile></scan:SettingProfiles>
      <scan:MaxWidth>3507</scan:MaxWidth><scan:MaxHeight>4960</scan:MaxHeight></scan:$el>";
    xml('<?xml version="1.0" encoding="UTF-8"?><scan:ScannerCapabilities xmlns:scan="http://schemas.hp.com/imaging/escl/2011/05/03" xmlns:pwg="http://www.pwg.org/schemas/2010/12/sm">'
        . '<pwg:Version>2.63</pwg:Version><pwg:MakeAndModel>Fake MFC-J6540DWE</pwg:MakeAndModel>'
        . '<scan:Platen>' . $src('PlatenInputCaps') . '</scan:Platen>'
        . '<scan:Adf>' . $src('AdfSimplexInputCaps') . $src('AdfDuplexInputCaps') . '</scan:Adf></scan:ScannerCapabilities>');
}
if ($path === '/eSCL/ScannerStatus') {
    $state = $mode === 'down' ? 'Down' : 'Idle';
    $adf = ['jam' => 'ScannerAdfJam', 'loaded' => 'ScannerAdfLoaded', 'empty' => 'ScannerAdfEmpty'][$mode] ?? 'ScannerAdfEmpty';
    xml("<?xml version=\"1.0\"?><scan:ScannerStatus xmlns:scan=\"http://schemas.hp.com/imaging/escl/2011/05/03\" xmlns:pwg=\"http://www.pwg.org/schemas/2010/12/sm\"><pwg:Version>2.63</pwg:Version><pwg:State>$state</pwg:State><scan:AdfState>$adf</scan:AdfState></scan:ScannerStatus>");
}
if ($path === '/eSCL/ScanJobs' && $m === 'POST') {
    if ($mode === 'busy') { http_response_code(503); exit; }
    $body = file_get_contents('php://input');
    $id = bin2hex(random_bytes(6));
    file_put_contents("$dir/job-$id.xml", $body);
    file_put_contents("$dir/job-$id.state", '0');
    http_response_code(201);
    header("Location: http://fake-scanner.local:80/eSCL/ScanJobs/$id");   // deliberately a different host
    exit;
}
if (preg_match('#^/eSCL/ScanJobs/(\w+)(/NextDocument)?$#', $path, $mm)) {
    $id = $mm[1];
    if ($m === 'DELETE') { @unlink("$dir/job-$id.state"); exit; }
    if (!is_file("$dir/job-$id.state")) { http_response_code(404); exit; }
    $n = (int)file_get_contents("$dir/job-$id.state");
    $settings = file_get_contents("$dir/job-$id.xml");
    $feeder = str_contains($settings, '<pwg:InputSource>Feeder');
    if ($mode === 'timeout') { sleep(30); }
    if ($n === 0) { file_put_contents("$dir/job-$id.state", '1'); http_response_code(503); exit; }  // warming up
    $pageNo = $n;
    if ($pageNo > ($feeder ? 3 : 1)) { http_response_code(404); exit; }
    file_put_contents("$dir/job-$id.state", (string)($n + 1));
    preg_match('#<scan:XResolution>(\d+)#', $settings, $r);
    $dpi = (int)($r[1] ?? 300);
    preg_match('#<pwg:Width>(\d+)#', $settings, $w); preg_match('#<pwg:Height>(\d+)#', $settings, $h);
    $pw = (int)round($w[1] * $dpi / 300); $ph = (int)round($h[1] * $dpi / 300);
    $im = imagecreatetruecolor($pw, $ph);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 250));
    $ink = imagecolorallocate($im, 20, 40, 120);
    for ($y = 60; $y < $ph - 40; $y += 18) imageline($im, 40, $y, $pw - 40 - ($y * 7 % 90), $y, imagecolorallocate($im, 160, 160, 160));
    imagestring($im, 5, 40, 20, "Fake scan page $pageNo  ($dpi dpi)", $ink);
    if (str_contains($settings, 'Grayscale8')) imagefilter($im, IMG_FILTER_GRAYSCALE);
    header('Content-Type: image/jpeg');
    imagejpeg($im, null, 80);
    exit;
}
http_response_code(404);
