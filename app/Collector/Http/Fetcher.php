<?php

namespace App\Collector\Http;

use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Polite HTTP client shared by all sources: one user agent, a pause between
 * requests to the same host, a cookie jar per source, and detection of bot walls.
 */
final class Fetcher
{
    private array $lastRequestAt = [];
    private CookieJar $jar;
    public int $requests = 0;

    public function __construct()
    {
        $this->jar = new CookieJar();
    }

    /** Fresh cookie jar, used when switching to another source. */
    public function resetCookies(): void
    {
        $this->jar = new CookieJar();
    }

    public function jar(): CookieJar
    {
        return $this->jar;
    }

    public function get(string $url, array $query = [], array $headers = []): Response
    {
        return $this->send('get', $url, $query, $headers);
    }

    public function post(string $url, array $form = [], array $headers = []): Response
    {
        return $this->send('post', $url, $form, $headers);
    }

    /** GET and return the body, throwing BlockedException on bot walls or HTTP errors. */
    public function html(string $url, array $query = [], array $headers = []): string
    {
        $res = $this->get($url, $query, $headers);
        $this->assertUsable($res, $url);
        return $res->body();
    }

    public function json(string $url, array $query = [], array $headers = []): array
    {
        $res = $this->get($url, $query, ['Accept' => 'application/json'] + $headers);
        $this->assertUsable($res, $url);
        $data = $res->json();
        if (! is_array($data)) {
            throw new BlockedException("{$url} did not return JSON");
        }
        return $data;
    }

    private function send(string $method, string $url, array $data, array $headers): Response
    {
        $host = parse_url($url, PHP_URL_HOST) ?: $url;
        $delay = (int) (config('collector.http.host_delay_ms')[$host] ?? config('collector.http.delay_ms', 1200));
        if (isset($this->lastRequestAt[$host])) {
            $waitMs = $delay - (int) ((microtime(true) - $this->lastRequestAt[$host]) * 1000);
            if ($waitMs > 0) {
                usleep($waitMs * 1000);
            }
        }
        $this->lastRequestAt[$host] = microtime(true);
        $this->requests++;

        $req = Http::withOptions(['cookies' => $this->jar])
            ->withUserAgent(config('collector.http.user_agent'))
            ->withHeaders($headers + ['Accept-Language' => 'sr,en;q=0.8'])
            ->timeout((int) config('collector.http.timeout', 25))
            ->retry(2, 1500, throw: false);

        if ($method === 'post') {
            return $req->asForm()->post($url, $data);
        }
        // An empty query array would make Guzzle drop the query string already in $url.
        return $data ? $req->get($url, $data) : $req->get($url);
    }

    private function assertUsable(Response $res, string $url): void
    {
        $body = $res->body();
        if (in_array($res->status(), [401, 403, 429], true)
            || preg_match('/_Incapsula_Resource|cf-chl|challenge-platform|Just a moment\.\.\./i', substr($body, 0, 20000)) && strlen($body) < 20000) {
            throw new BlockedException("{$url} blocked automated access (HTTP {$res->status()})");
        }
        if (! $res->successful()) {
            throw new BlockedException("{$url} returned HTTP {$res->status()}");
        }
    }
}
