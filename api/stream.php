<?php
// Nonaktifkan batasan waktu eksekusi & output buffering untuk streaming real-time
@ini_set('zlib.output_compression', 0);
@ini_set('implicit_flush', 1);
while (ob_get_level() > 0) {
    ob_end_clean();
}

// Header CORS agar bebas diakses dari WebView maupun browser
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Range, Origin, Referer, User-Agent, Content-Type');
header('Access-Control-Expose-Headers: Content-Length, Content-Range, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$targetUrl = $_GET['url'] ?? '';
if (empty($targetUrl) || !filter_var($targetUrl, FILTER_VALIDATE_URL)) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Invalid stream URL']);
    exit;
}

// Ambil parameter header opsional
$referer   = trim($_GET['referer'] ?? '');
$origin    = trim($_GET['origin'] ?? '');
$userAgent = trim($_GET['ua'] ?? 'Mozilla/5.0 (iPhone; CPU iPhone OS 14_4_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/14.0 Mobile/15E148 Safari/604.1;

// Susun Request Headers
$headers = [
    'Accept: */*',
    'Accept-Language: id-ID,id;q=0.9,en-US;q=0.8,en;q=0.7',
    'Connection: keep-alive',
    'User-Agent: ' . $userAgent
];

if ($referer !== '') {
    $headers[] = 'Referer: ' . $referer;
}
if ($origin !== '') {
    $headers[] = 'Origin: ' . $origin;
}
// Teruskan HTTP Range header jika player meminta potongan byte tertentu (penting untuk MP4/DASH)
if (!empty($_SERVER['HTTP_RANGE'])) {
    $headers[] = 'Range: ' . $_SERVER['HTTP_RANGE'];
}

// Deteksi apakah URL adalah file Manifest (M3U8 atau MPD)
$path = parse_url($targetUrl, PHP_URL_PATH) ?? '';
$ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$isManifest = in_array($ext, ['m3u8', 'm3u', 'mpd']) || stripos($targetUrl, 'manifest') !== false;

// Helper untuk membuat URL absolut dari URL relatif di dalam manifest
function resolveUrl(string $base, string $rel): string {
    if (preg_match('~^https?://~i', $rel)) return $rel;
    $p = parse_url($base);
    $scheme = $p['scheme'] ?? 'https';
    $host   = $p['host'] ?? '';
    $port   = isset($p['port']) ? ':' . $p['port'] : '';
    if (strpos($rel, '//') === 0) return $scheme . ':' . $rel;
    if (strpos($rel, '/') === 0)  return "$scheme://$host$port$rel";
    $dir = preg_replace('~/[^/]*$~', '/', $p['path'] ?? '/');
    return "$scheme://$host$port$dir$rel";
}

// Helper untuk membungkus URL anak kembali ke /api/stream.php
function wrapProxyUrl(string $rawUrl, string $referer, string $origin, string $ua): string {
    $q = ['url' => $rawUrl];
    if ($referer !== '') $q['referer'] = $referer;
    if ($origin !== '')  $q['origin']  = $origin;
    if ($ua !== '')      $q['ua']      = $ua;
    return '/api/stream.php?' . http_build_query($q);
}

$ch = curl_init($targetUrl);
curl_setopt_array($ch, [
    CURLOPT_HTTPHEADER     => $headers,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 5,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_TIMEOUT        => 25,
    CURLOPT_ENCODING       => '', // Otomatis decode gzip/deflate dari server sumber
]);

if ($isManifest) {
    // MODE 1: MANIFEST (Baca teks, rewrite URL segmen, lalu kirim)
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $body        = curl_exec($ch);
    $httpCode    = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $effectiveUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) ?: $targetUrl;
    $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: 'application/vnd.apple.mpegurl';
    curl_close($ch);

    if ($body === false || $httpCode >= 400) {
        http_response_code($httpCode ?: 502);
        exit;
    }

    // Rewrite M3U8 (URL baris biasa maupun atribut URI="..." seperti pada #EXT-X-KEY atau #EXT-X-MEDIA)
    if (stripos($body, '#EXTM3U') !== false) {
        header('Content-Type: application/vnd.apple.mpegurl');
        header('Cache-Control: no-cache, no-store, must-revalidate');

        $lines = preg_split('/\r\n|\r|\n/', $body);
        $rewritten = [];

        foreach ($lines as $line) {
            $trim = trim($line);
            if ($trim === '') {
                $rewritten[] = $line;
                continue;
            }
            if ($trim[0] === '#') {
                // Rewrite URI="..." di dalam tag HLS (misal kunci AES-128 atau audio track terpisah)
                $line = preg_replace_callback('/URI="([^"]+)"/i', function ($m) use ($effectiveUrl, $referer, $origin, $userAgent) {
                    $abs = resolveUrl($effectiveUrl, $m[1]);
                    return 'URI="' . wrapProxyUrl($abs, $referer, $origin, $userAgent) . '"';
                }, $line);
                $rewritten[] = $line;
            } else {
                // Baris URL segmen (.ts / .m4s) atau sub-playlist (.m3u8)
                $abs = resolveUrl($effectiveUrl, $trim);
                $rewritten[] = wrapProxyUrl($abs, $referer, $origin, $userAgent);
            }
        }
        echo implode("\n", $rewritten);
    } else {
        // Jika MPD atau teks lain, kirim apa adanya (atau tambahkan BaseURL jika diperlukan)
        header('Content-Type: ' . $contentType);
        echo $body;
    }
} else {
    // MODE 2: SEGMEN VIDEO (.ts, .m4s, .mp4, key) -> Streaming langsung tanpa buffer RAM
    $headerSent = false;
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use (&$headerSent) {
            $len = strlen($headerLine);
            $parts = explode(':', $headerLine, 2);
            if (count($parts) === 2) {
                $name = strtolower(trim($parts[0]));
                $val  = trim($parts[1]);
                if (in_array($name, ['content-type', 'content-length', 'content-range', 'accept-ranges'])) {
                    header("$name: $val");
                }
            } elseif (stripos($headerLine, 'HTTP/') === 0) {
                if (preg_match('/HTTP\/\S+\s+(\d+)/', $headerLine, $m)) {
                    http_response_code((int)$m[1]);
                }
            }
            return $len;
        },
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) {
            echo $chunk;
            flush();
            return strlen($chunk);
        }
    ]);

    curl_exec($ch);
    curl_close($ch);
}
