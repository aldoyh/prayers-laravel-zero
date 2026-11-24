<?php

namespace App\Commands;

use App\Services\PrayerTimesService;
use Illuminate\Console\Command;
use RuntimeException;

class PrayersSyncCommand extends Command
{
    protected $signature = 'prayers:sync
                            {--city=Manama : City name}
                            {--country=Bahrain : Country name or ISO code}
                            {--method=4 : Calculation method ID}
                            {--timezone=Asia/Bahrain : Timezone}
                            {--force : Bypass the local cache and fetch fresh from Aladhan}';

    protected $description = 'Fetch the latest prayer timings from Aladhan and cache them for the Sacred Hours API';

    private PrayerTimesService $prayerTimesService;

    public function __construct(PrayerTimesService $prayerTimesService)
    {
        parent::__construct();

        $this->prayerTimesService = $prayerTimesService;
    }

    public function handle(): int
    {
        $city = $this->option('city');
        $country = $this->option('country');
        $method = $this->option('method');
        $timezone = $this->option('timezone');
        $force = (bool) $this->option('force');

        $this->line('<fg=cyan>Prayers Sync</> — refreshing prayer timings cache.');
        $this->line('<fg=gray>City: </>' . $city);
        $this->line('<fg=gray>Country: </>' . $country);
        $this->line('<fg=gray>Method: </>' . $method);
        $this->line('<fg=gray>Timezone: </>' . $timezone);
        $this->line('');

        try {
            $date = date('d-m-Y');

            // Use the service's fetch layer. With --force it bypasses the 24h
            // Laravel cache and hits Aladhan directly (with a unique cache-bust
            // token) so the latest timings are stored.
            $response = $force
                ? $this->prayerTimesService->fetchFresh(
                    "timingsByCity/$date?city=$city&country=$country&method=$method"
                )
                : $this->prayerTimesService->getTimings($date, $city, $country, $method);

            if (! isset($response['data']['timings'])) {
                throw new RuntimeException('Could not fetch today\'s prayer timings.');
            }

            $timings = $response['data']['timings'];
            $store = $this->storeCache($timings, $city, $country, $method, $timezone, $force);

            $this->line('');
            $this->line('<fg=green>OK</> <fg=gray>— timings cached.</>');
            $this->line('<fg=gray>File: </>' . $store['file']);
            $this->line('<fg=gray>Stored at: </>' . $store['stored_at']);
            $this->line('<fg=gray>From Aladhan (fresh): </>' . ($store['fresh'] ? 'yes' : 'from local cache'));
            $this->line('<fg=gray>Next update in: </>' . $store['ttl_remaining']);
            $this->line('');

            // Print the JSON that the public API will serve.
            $this->displayReadyJson($timings, $timezone, $city, $country, $method);

            return 0;
        } catch (RuntimeException $e) {
            $this->error('Sync failed: ' . $e->getMessage());

            return 1;
        }
    }

    /**
     * @param array $timings
     * @return array{file: string, stored_at: string, fresh: bool, ttl_remaining: string}
     */
    private function storeCache(array $timings, string $city, string $country, int|string $method, string $timezone, bool $fresh): array
    {
        $cacheDir = $this->getCacheDir();
        if (! is_dir($cacheDir)) {
            mkdir($cacheDir, 0755, true);
        }

        $payload = [
            'success' => true,
            'timestamp' => (new \DateTimeImmutable())->format(\DateTimeImmutable::ATOM),
            'timezone' => $timezone,
            'city' => $city,
            'country' => $country,
            'method' => (string) $method,
            'timings' => $timings,
            'refreshed_at' => (new \DateTimeImmutable())->format(\DateTimeImmutable::ATOM),
            'from_cache' => ! $fresh,
        ];

        $fileName = 'latest.json';
        $file = $cacheDir . '/' . $fileName;
        $written = file_put_contents($file, \json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);

        if ($written === false) {
            throw new RuntimeException('Failed to write cache file.');
        }

        // TTL is derived from the configured cache duration.
        $ttl = PrayerTimesService::CACHE_DURATION;
        $expiresAt = \DateTimeImmutable::createFromFormat('U', (string) (\time() + $ttl));
        $ttlRemaining = $expiresAt->diff(new \DateTimeImmutable())->format('%a days %h hrs %i mins');

        return [
            'file' => $file,
            'stored_at' => (new \DateTimeImmutable())->format(\DateTimeImmutable::ATOM),
            'fresh' => $fresh,
            'ttl_remaining' => $ttlRemaining,
        ];
    }

    private function getCacheDir(): string
    {
        $env = getenv('PRAYERS_CACHE_DIR');

        return $env !== false && $env !== '' ? $env : \dirname(__DIR__) . '/storage/cache';
    }

    private function displayReadyJson(array $timings, string $timezone, string $city, string $country, int|string $method): void
    {
        $payload = [
            'success' => true,
            'timestamp' => (new \DateTimeImmutable())->format(\DateTimeImmutable::ATOM),
            'timezone' => $timezone,
            'city' => $city,
            'country' => $country,
            'method' => (string) $method,
            'timings' => $timings,
            'next_prayer' => $this->nextPrayerName($timings, $timezone),
            'next_prayer_at' => $this->nextPrayerTime($timings, $timezone),
            'countdown' => $this->nextPrayerCountdown($timings, $timezone),
            'refreshed_at' => (new \DateTimeImmutable())->format(\DateTimeImmutable::ATOM),
            'from_cache' => false,
            'cache_ttl_seconds' => PrayerTimesService::CACHE_DURATION,
        ];

        $this->line(\json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function nextPrayerName(array $timings, string $timezone): ?string
    {
        $now = new \DateTime('now', new \DateTimeZone($timezone));
        $name = null;

        foreach (PrayerTimesService::PRAYER_NAMES as $prayer) {
            if (! isset($timings[$prayer])) {
                continue;
            }

            $time = explode(' ', $timings[$prayer])[0];
            $candidate = \DateTime::createFromFormat('H:i', $time, new \DateTimeZone($timezone));

            if ($candidate === false) {
                continue;
            }

            if ($candidate < $now) {
                $candidate->modify('+1 day');
            }

            if ($name === null || $candidate < $this->nextPrayerTime($timings, $timezone, $name)) {
                $name = $prayer;
            }
        }

        return $name;
    }

    private function nextPrayerTime(array $timings, string $timezone, ?string $skip = null): ?string
    {
        $now = new \DateTime('now', new \DateTimeZone($timezone));
        $time = null;

        foreach (PrayerTimesService::PRAYER_NAMES as $prayer) {
            if ($prayer === $skip) {
                continue;
            }

            if (! isset($timings[$prayer])) {
                continue;
            }

            $candidate = \DateTime::createFromFormat('H:i', explode(' ', $timings[$prayer])[0], new \DateTimeZone($timezone));

            if ($candidate === false) {
                continue;
            }

            if ($candidate < $now) {
                $candidate->modify('+1 day');
            }

            if ($time === null || $candidate < $time) {
                $time = $candidate;
            }
        }

        return $time ? $time->format('H:i') : null;
    }

    private function nextPrayerCountdown(array $timings, string $timezone): ?string
    {
        $now = new \DateTime('now', new \DateTimeZone($timezone));
        $name = $this->nextPrayerName($timings, $timezone);
        $nextTime = null;

        if ($name !== null) {
            $nextTime = \DateTime::createFromFormat('H:i', explode(' ', $timings[$name])[0], new \DateTimeZone($timezone));
            if ($nextTime < $now) {
                $nextTime->modify('+1 day');
            }
        }

        if ($nextTime === null) {
            return null;
        }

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

        return implode(' ', $parts) ?: 'now';
    }
}
