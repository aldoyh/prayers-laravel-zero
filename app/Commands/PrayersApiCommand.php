<?php

namespace App\Commands;

use App\Services\PrayerTimesService;
use Illuminate\Console\Command;
use RuntimeException;

class PrayersApiCommand extends Command
{
    protected $signature = 'prayers:api
                            {--city=Manama : City name}
                            {--country=Bahrain : Country name or ISO code}
                            {--method=4 : Calculation method ID}
                            {--timezone=Asia/Bahrain : Timezone}
                            {--refresh : Bypass the local cache and fetch fresh data}';

    protected $description = 'Return the latest prayer timings as JSON — the public real-time API for the Sacred Hours widget';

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
        $refresh = (bool) $this->option('refresh');

        $this->line('<fg=cyan>Returning latest prayer timings (JSON).</>');
        $this->line('<fg=gray>City: </>' . $city);
        $this->line('<fg=gray>Country: </>' . $country);
        $this->line('<fg=gray>Method: </>' . $method);
        $this->line('<fg=gray>Timezone: </>' . $timezone);
        $this->line('');

        try {
            $timings = $refresh
                ? $this->fetchFresh($city, $country, $method)
                : $this->fetchCached($city, $country, $method);

            $payload = $this->buildPayload($timings, $timezone);

            $this->line('<fg=green>OK</> <fg=gray>— JSON returned.</>');
            $this->newLine();

            return $this->outputJson($payload);
        } catch (RuntimeException $e) {
            $this->error('Could not fetch prayer timings: ' . $e->getMessage());

            return 1;
        }
    }

    /** @return array{timings: array, refreshed_at: string, from_cache: bool} */
    private function fetchCached(string $city, string $country, int|string $method): array
    {
        $date = date('d-m-Y');
        $response = $this->prayerTimesService->getTimings($date, $city, $country, $method);

        if (! isset($response['data']['timings'])) {
            throw new RuntimeException('Could not fetch today\'s prayer timings.');
        }

        return [
            'timings' => $response['data']['timings'],
            'refreshed_at' => (new \DateTimeImmutable())->format(\DateTimeImmutable::ATOM),
            'from_cache' => true,
        ];
    }

    /** @return array{timings: array, refreshed_at: string, from_cache: bool} */
    private function fetchFresh(string $city, string $country, int|string $method): array
    {
        // Bypass the 24-hour Aladhan cache by reconstructing the request URL
        // with an explicit cache-busting query parameter.
        $date = date('d-m-Y');
        $raw = $this->prayerTimesService->fetch(
            \Str::replaceFirst(
                'timingsByCity',
                'timingsByCity?cacheBust=' . \uniqid(),
                "timingsByCity/$date?city=$city&country=$country&method=$method"
            )
        );

        if (! isset($raw['data']['timings'])) {
            throw new RuntimeException('Could not fetch today\'s prayer timings.');
        }

        return [
            'timings' => $raw['data']['timings'],
            'refreshed_at' => (new \DateTimeImmutable())->format(\DateTimeImmutable::ATOM),
            'from_cache' => false,
        ];
    }

    private function buildPayload(array $payload, string $timezone): array
    {
        $timings = $payload['timings'];
        $next = $this->nextPrayer($timings, $timezone);

        return [
            'success' => true,
            'timestamp' => (new \DateTimeImmutable())->format(\DateTimeImmutable::ATOM),
            'timezone' => $timezone,
            'refreshed_at' => $payload['refreshed_at'],
            'from_cache' => $payload['from_cache'],
            'cache_ttl_seconds' => PrayerTimesService::CACHE_DURATION,
            'city' => $this->option('city'),
            'country' => $this->option('country'),
            'method' => $this->option('method'),
            'timings' => $timings,
            'next_prayer' => $next['name'],
            'next_prayer_at' => $next['time'],
            'countdown' => $next['countdown'],
        ];
    }

    /**
     * @param array $timings
     * @return array{name: string, time: string, countdown: string}
     */
    private function nextPrayer(array $timings, string $timezone): array
    {
        $now = new \DateTime('now', new \DateTimeZone($timezone));
        $nextName = null;
        $nextTime = null;

        foreach (PrayerTimesService::PRAYER_NAMES as $prayer) {
            if (! isset($timings[$prayer])) {
                continue;
            }

            $parts = explode(' ', $timings[$prayer]);
            $time = $parts[0];
            $candidate = \DateTime::createFromFormat('H:i', $time, new \DateTimeZone($timezone));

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

        if ($nextName === null || $nextTime === null) {
            return ['name' => null, 'time' => null, 'countdown' => null];
        }

        $diff = $now->diff($nextTime);

        return [
            'name' => $nextName,
            'time' => $nextTime->format('H:i'),
            'countdown' => $this->formatCountdown($diff),
        ];
    }

    private function formatCountdown(\DateInterval $interval): string
    {
        $parts = [];

        if ($interval->d > 0) {
            $parts[] = $interval->d . ' day' . ($interval->d !== 1 ? 's' : '');
        }
        if ($interval->h > 0) {
            $parts[] = $interval->h . ' hr' . ($interval->h !== 1 ? 's' : '');
        }
        if ($interval->i > 0) {
            $parts[] = $interval->i . ' min' . ($interval->i !== 1 ? 's' : '');
        }
        if ($interval->s > 0 && $interval->d === 0) {
            $parts[] = $interval->s . ' sec' . ($interval->s !== 1 ? 's' : '');
        }

        return implode(' ', $parts) ?: 'now';
    }

    private function outputJson(array $payload): int
    {
        $this->line(\json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return 0;
    }
}
