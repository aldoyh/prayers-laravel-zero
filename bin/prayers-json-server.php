<?php

/**
 * Prayers JSON Server
 *
 * A zero-dependency HTTP endpoint that serves the latest prayer timings as JSON,
 * so the Sacred Hours widget in loving_father can display them in real time.
 *
 *   php bin/prayers-json-server.php
 *   # then open http://localhost:8080/api/times
 *
 * Usage:
 *   php bin/prayers-json-server.php [--port=8080] [--host=127.0.0.1] [--ttl=60]
 *
 * Run it as a background service (launchd / systemd) to keep it alive
 * alongside loving_father's data updates.
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Bootstrap (Laravel Zero conventions)
// ---------------------------------------------------------------------------

define('LARAVEL_START', microtime(true));

$appPath = realpath(__DIR__ . '/../bootstrap/app.php');
if (! $appPath || ! file_exists($appPath)) {
    fwrite(STDERR, "Could not locate bootstrap/app.php. Run this from the project root.\n");
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';

$app = require_once $appPath;

// Bind the app root path (Laravel Zero reads it from config/app.php).
$app->bind('path', fn () => __DIR__ . '/..');

// Register providers the way Artisan does (via bootstrap/providers.php).
$providers = require_once __DIR__ . '/../bootstrap/providers.php';
if (is_array($providers)) {
    foreach ($providers as $provider) {
        if ($provider instanceof \Closure) {
            $provider($app);
        } else {
            $app->register($provider);
        }
    }
}

// ---------------------------------------------------------------------------
// Options
// ---------------------------------------------------------------------------

$defaults = ['host' => '127.0.0.1', 'port' => 8080, 'ttl' => 60];
$options = getopt('', ['host:', 'port:', 'ttl:'], $opt);

$host = $options['host'] ?? $defaults['host'];
$port = (int) ($options['port'] ?? $defaults['port']);
$ttl = (int) ($options['ttl'] ?? $defaults['ttl']);

if ($port < 1 || $port > 65535) {
    fwrite(STDERR, "Invalid port: $port\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// Configuration (mirrors the CLI defaults)
// ---------------------------------------------------------------------------

$city        = getenv('PRAYERS_JSON_CITY') ?: 'Manama';
$country     = getenv('PRAYERS_JSON_COUNTRY') ?: 'Bahrain';
$method      = getenv('PRAYERS_JSON_METHOD') ?: 10;
$timezone    = getenv('PRAYERS_JSON_TIMEZONE') ?: 'Asia/Bahrain';
$ttl         = (int) (getenv('PRAYERS_JSON_TTL') ?: 86400);

// ---------------------------------------------------------------------------
// Cache (file-based, TTL aware)
// ---------------------------------------------------------------------------

$cacheDir = __DIR__ . '/../storage/cache';
if (! is_dir($cacheDir)) {
    mkdir($cacheDir, 0755, true);
}

$cacheFile = $cacheDir . '/prayers.json';

/** @param array $data */
$writeCache = static function (array $data): void {
    file_put_contents($cacheFile, \json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
};

$readCache = static function (): ?array {
    if (! file_exists($cacheFile)) {
        return null;
    }

    $now = time();
    if (filesize($cacheFile) === 0 || ($now - filemtime($cacheFile)) > $ttl) {
        // Stale or expired; return null to force a refresh.
        return null;
    }

    $raw = file_get_contents($cacheFile);
    $data = \json_decode($raw, true);

    return $data === null ? null : $data;
};

// ---------------------------------------------------------------------------
// HTTP handlers
// ---------------------------------------------------------------------------

/** @param array $payload */
$handle = static function (array $payload): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Cache-Control: no-store, max-age=0');
    header('X-Prayers-Next: ' . ($payload['next_prayer'] ?? 'unknown'));
    header('X-Prayers-Timestamp: ' . ($payload['timestamp'] ?? ''));

    echo \json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
};

$optionsHandler = static function (): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Cache-Control: no-store');

    echo \json_encode([
        'name' => 'Prayers JSON Server',
        'version' => $app['config']->get('app.version', '1.0.0'),
        'description' => 'Real-time Islamic prayer timings for the Sacred Hours widget.',
        'endpoints' => [
            '/api/times' => 'Latest prayer timings (JSON)',
            '/api/health' => 'Health check (JSON)',
        ],
        'defaults' => [
            'city' => $city,
            'country' => $country,
            'method' => (string) $method,
            'timezone' => $timezone,
        ],
    ]);
};

// ---------------------------------------------------------------------------
// Router
// ---------------------------------------------------------------------------

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';

if ($method === 'OPTIONS') {
    http_response_code(204);
    $handle($optionsHandler());
    exit(0);
}

$uriPath = parse_url($uri, PHP_URL_PATH) ?? '/';

if ($uriPath === '/' || $uriPath === '/index.html') {
    http_response_code(200);
    $index = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Prayers JSON Server</title>
  <style>
    body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f6f5f2; color: #2c3e50; margin: 2rem; }
    code { background: #eef1f4; padding: 0.15rem 0.4rem; border-radius: 4px; }
    a { color: #8b6f47; }
  </style>
</head>
<body>
  <h1>Prayers JSON Server</h1>
  <p>Zero-dependency real-time prayer timings feed.</p>
  <ul>
    <li><a href="/api/times">GET /api/times</a> — current prayer timings (JSON)</li>
    <li><a href="/api/health">GET /api/health</a> — health check (JSON)</li>
  </ul>
  <hr />
  <p><small>Powered by <code>prayers-0</code>. This server uses a short-lived local cache (TTL ~{$configuredTtl}s).</small></p>
</body>
</html>
HTML;
    echo $index;

    // Do not exit here — keep the accept loop alive.
}

if ($uriPath === '/api/times') {
    $cached = $readCache();

    if ($cached !== null && ($cached['timestamp'] ?? '') !== '') {
        $handle($cached);
        exit(0);
    }

    try {
        $timings = $app['App\Services\PrayerTimesService']->getTodayTimings($city, $country, $method);

        $now = new DateTime('now', new DateTimeZone($timezone));
        $nextName = null;
        $nextTime = null;

        foreach (App\Services\PrayerTimesService::PRAYER_NAMES as $prayer) {
            if (! isset($timings[$prayer])) {
                continue;
            }

            $time = explode(' ', $timings[$prayer])[0];
            $candidate = DateTime::createFromFormat('H:i', $time, new DateTimeZone($timezone));

            if ($candidate === false) {
                continue;
            }

            if ($candidate < $now) {
                $candidate->modify('+1 day');
            }

            if ($nextTime === null || $candidate < $nextTime) {
                $nextName = $prayer;
                $nextTime = $candidate;
            }
        }

        $countdown = null;
        if ($nextName !== null && $nextTime !== null) {
            $diff = $now->diff($nextTime);
            $parts = [];
            if ($diff->d > 0) {
                $parts[] = $diff->d . ' day' . ($diff->d !== 1 ? 's' : '');
            }
            if ($diff->h > 0) {
                $parts[] = $diff->h . ' hr' . ($diff->h !== 1 ? 's' : '');
            }
            if ($diff->i > 0) {
                $parts[] = $diff->i . ' min' . ($diff->i !== 1 ? 's' : '');
            }
            if ($diff->s > 0 && $diff->d === 0) {
                $parts[] = $diff->s . ' sec' . ($diff->s !== 1 ? 's' : '');
            }
            $countdown = implode(' ', $parts) ?: 'now';
        }

        $payload = [
            'success' => true,
            'timestamp' => (new DateTimeImmutable())->format(DateTimeImmutable::ATOM),
            'timezone' => $timezone,
            'city' => $city,
            'country' => $country,
            'method' => (string) $method,
            'timings' => $timings,
            'next_prayer' => $nextName,
            'next_prayer_at' => $nextTime ? $nextTime->format('H:i') : null,
            'countdown' => $countdown,
            'refreshed_at' => (new DateTimeImmutable())->format(DateTimeImmutable::ATOM),
            'from_cache' => false,
            'cache_ttl_seconds' => $ttl,
        ];

        $writeCache($payload);
        $handle($payload);
        exit(0);
    } catch (Throwable $e) {
        $payload = [
            'success' => false,
            'error' => $e->getMessage(),
            'timestamp' => (new DateTimeImmutable())->format(DateTimeImmutable::ATOM),
        ];

        $handle($payload);
        http_response_code(502);
        exit(0);
    }
}

if ($uriPath === '/api/health') {
    $payload = [
        'success' => true,
        'status' => 'ok',
        'timestamp' => (new DateTimeImmutable())->format(DateTimeImmutable::ATOM),
        'uptime_seconds' => (int) (microtime(true) - LARAVEL_START),
    ];

    $handle($payload);
    exit(0);
}

http_response_code(404);
$handle([
    'success' => false,
    'error' => 'Not found',
    'path' => $uri,
]);
exit(0);

// ---------------------------------------------------------------------------
// Start
// ---------------------------------------------------------------------------

$address = "tcp://{$host}:{$port}";

$portCheck = @fsockopen($host, $port, $errno, $errstr, 1);
if ($portCheck !== false) {
    fclose($portCheck);
    fwrite(STDERR, "Port {$port} is already in use. Stop the existing server or pick another port.\n");
    exit(1);
}

$server = stream_socket_server($address, $errno, $errstr);
if (! $server) {
    fwrite(STDERR, "Failed to create server on {$address}: {$errstr}\n");
    exit(1);
}

// Pre-warm (silently) so the first /api/times request is served from disk.
$readCache();
$writeCache(['success' => true, 'status' => 'ready', 'message' => 'Cache pre-warmed.']);

echo "\n  <fg=green>Prayers JSON Server</> is listening on http://{$host}:{$port}\n";
echo "  Open:  http://{$host}:{$port}/api/times\n\n";

while (true) {
    $client = @stream_socket_accept($server, 0.1);
    if ($client === false) {
        continue;
    }

    $request = '';
    while (! feof($client)) {
        $chunk = fread($client, 65536);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $request .= $chunk;
        if (strpos($request, "\r\n\r\n") !== false) {
            break;
        }
    }

    $parts = preg_split('/\r\n/', $request, 2);
    $lines = $parts[0] ?? '';
    $headers = [];
    if ($lines !== '') {
        $headerLines = preg_split('/\r\n/', $lines);
        $first = array_shift($headerLines);
        if (preg_match('#^([A-Z]+)\s+(.+)$#', $first, $m)) {
            $method = $m[1];
            $uri = $m[2];
        }
        $headers = array_map(
            static function ($line) {
                if (strpos($line, ':') !== false) {
                    [$k, $v] = explode(':', $line, 2);
                    return [trim($k), trim($v)];
                }
                return null;
            },
            $headerLines
        );
        $headers = array_filter($headers, 'is_array');
    }

    $uriPath = parse_url($uri, PHP_URL_PATH) ?? '/';

    // Only allow GET /api/*. All other methods return 405.
    if ($method !== 'GET' || strpos($uriPath, '/api/') !== 0) {
        http_response_code(405);
        $handle(['success' => false, 'error' => 'Method not allowed']);
        fclose($client);
        continue;
    }

    try {
        $timings = $app['App\Services\PrayerTimesService']->getTodayTimings($city, $country, $method);

        $now = new DateTime('now', new DateTimeZone($timezone));
        $nextName = null;
        $nextTime = null;

        foreach (App\Services\PrayerTimesService::PRAYER_NAMES as $prayer) {
            if (! isset($timings[$prayer])) {
                continue;
            }

            $time = explode(' ', $timings[$prayer])[0];
            $candidate = DateTime::createFromFormat('H:i', $time, new DateTimeZone($timezone));

            if ($candidate === false) {
                continue;
            }

            if ($candidate < $now) {
                $candidate->modify('+1 day');
            }

            if ($nextTime === null || $candidate < $nextTime) {
                $nextName = $prayer;
                $nextTime = $candidate;
            }
        }

        $countdown = null;
        if ($nextName !== null && $nextTime !== null) {
            $diff = $now->diff($nextTime);
            $parts = [];
            if ($diff->d > 0) {
                $parts[] = $diff->d . ' day' . ($diff->d !== 1 ? 's' : '');
            }
            if ($diff->h > 0) {
                $parts[] = $diff->h . ' hr' . ($diff->h !== 1 ? 's' : '');
            }
            if ($diff->i > 0) {
                $parts[] = $diff->i . ' min' . ($diff->i !== 1 ? 's' : '');
            }
            if ($diff->s > 0 && $diff->d === 0) {
                $parts[] = $diff->s . ' sec' . ($diff->s !== 1 ? 's' : '');
            }
            $countdown = implode(' ', $parts) ?: 'now';
        }

        $payload = [
            'success' => true,
            'timestamp' => (new DateTimeImmutable())->format(DateTimeImmutable::ATOM),
            'timezone' => $timezone,
            'city' => $city,
            'country' => $country,
            'method' => (string) $method,
            'timings' => $timings,
            'next_prayer' => $nextName,
            'next_prayer_at' => $nextTime ? $nextTime->format('H:i') : null,
            'countdown' => $countdown,
            'refreshed_at' => (new DateTimeImmutable())->format(DateTimeImmutable::ATOM),
            'from_cache' => false,
            'cache_ttl_seconds' => $ttl,
        ];

        $writeCache($payload);
        $handle($payload);
    } catch (Throwable $e) {
        $payload = [
            'success' => false,
            'error' => $e->getMessage(),
            'timestamp' => (new DateTimeImmutable())->format(DateTimeImmutable::ATOM),
        ];

        $handle($payload);
        http_response_code(502);
    }

    fclose($client);
}

exit(0);
