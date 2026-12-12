<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class SearchResearchService
{
    public function __construct(private readonly DataForSeoService $search) {}

    public function configured(): bool
    {
        return $this->search->configured();
    }

    public function keywordDifficulties(array $keywords): array
    {
        return $this->search->keywordDifficulties($keywords);
    }

    public function research(string $query, ?string $ownDomain = null, int $limit = 10, int $locationCode = 2840, string $languageCode = 'en'): array
    {
        $results = collect($this->search->organicResults($query, $limit, $locationCode, $languageCode))
            ->map(fn (array $result): array => $this->normalizeResult($result))
            ->filter(fn (array $result): bool => filled($result['url'] ?? null));
        $publicResults = $results
            ->reject(fn (array $result): bool => $ownDomain && $this->domain($result['url'] ?? '') === $this->domain($ownDomain))
            ->reject(fn (array $result): bool => $this->isSearchEngineDomain($this->domain($result['url'] ?? '')))
            ->filter(fn (array $result): bool => $this->safePublicUrl($result['url'] ?? ''));
        $sources = $publicResults->take($limit)
            ->map(function (array $result): array {
                $page = $this->pageFacts((string) $result['url']);

                return [
                    'title' => $result['title'] ?? $page['title'],
                    'url' => $result['url'],
                    'domain' => $this->domain((string) $result['url']),
                    'site_name' => $this->siteName($this->domain((string) $result['url'])),
                    'word_count' => $page['word_count'],
                    'headings' => $page['headings'],
                    'content_analyzed' => $page['word_count'] > 0 || count($page['headings']) > 0,
                    'search_summary' => Str::limit((string) ($result['description'] ?? ''), 300),
                ];
            })->values();

        $counts = $sources->pluck('word_count')->filter(fn ($count) => $count > 0)->sort()->values();

        return [
            'query' => $query,
            'sources' => $sources->all(),
            'search_result_count' => $results->count(),
            'validated_source_count' => $publicResults->count(),
            'target_word_count' => $counts->isEmpty() ? null : (int) $counts->get((int) floor(($counts->count() - 1) / 2)),
            'rule' => 'Sources are used only for topic coverage, structure, and length benchmarks. Store facts remain the source of truth.',
        ];
    }

    private function normalizeResult(array $result): array
    {
        $url = html_entity_decode(trim((string) ($result['url'] ?? '')));
        $resultDomain = preg_replace('/^www\./', '', strtolower(trim((string) ($result['domain'] ?? ''))));
        if (preg_match('/^https?%3A/i', $url) === 1) {
            $url = urldecode($url);
        }
        if (str_starts_with($url, '//')) {
            $url = 'https:'.$url;
        }
        if ($url !== '' && ! str_contains($url, '://') && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}(?:\/|$)/i', $url) === 1) {
            $url = 'https://'.$url;
        }
        $domain = $this->domain($url);

        if ($this->isSearchEngineDomain($domain)) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $destination = collect(['url', 'q', 'u', 'target'])
                ->map(fn (string $key): string => urldecode(trim((string) ($query[$key] ?? ''))))
                ->first(fn (string $candidate): bool => filter_var($candidate, FILTER_VALIDATE_URL) !== false);

            if ($destination) {
                $url = $destination;
                $domain = $this->domain($url);
            } elseif (preg_match('~/amp/s/([^/]+)(/.*)?$~', (string) parse_url($url, PHP_URL_PATH), $amp) === 1) {
                $url = 'https://'.$amp[1].($amp[2] ?? '');
                $domain = $this->domain($url);
            } elseif (parse_url($url, PHP_URL_PATH) === '/goto') {
                $destination = $this->resolveGoogleRedirect($url);
                if ($destination) {
                    $url = $destination;
                    $domain = $this->domain($url);
                }
            }
        }

        if (($url === '' || $this->isSearchEngineDomain($domain))
            && $resultDomain !== ''
            && ! $this->isSearchEngineDomain($resultDomain)
            && filter_var($resultDomain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false) {
            $url = 'https://'.$resultDomain;
            $domain = $resultDomain;
        }

        return [
            ...$result,
            'url' => $url,
            'domain' => $domain ?: ($result['domain'] ?? null),
        ];
    }

    private function resolveGoogleRedirect(string $url): ?string
    {
        $current = $url;

        try {
            for ($attempt = 0; $attempt < 3; $attempt++) {
                if (! $this->isSearchEngineDomain($this->domain($current))) {
                    return $this->safePublicUrl($current) ? $current : null;
                }

                $response = Http::withHeaders(['User-Agent' => 'GrowShopHighResearch/1.0'])
                    ->withOptions(['allow_redirects' => false])
                    ->connectTimeout(5)
                    ->timeout(10)
                    ->get($current);
                $location = trim((string) $response->header('Location'));

                if ($location === '') {
                    return null;
                }

                $current = $location;
            }
        } catch (\Throwable) {
            return null;
        }

        return ! $this->isSearchEngineDomain($this->domain($current)) && $this->safePublicUrl($current)
            ? $current
            : null;
    }

    private function isSearchEngineDomain(string $domain): bool
    {
        return $domain !== '' && (
            $domain === 'google.com'
            || str_ends_with($domain, '.google.com')
            || preg_match('/^google\.[a-z.]+$/', $domain) === 1
            || in_array($domain, ['bing.com', 'search.yahoo.com'], true)
        );
    }

    private function siteName(string $domain): string
    {
        $parts = array_values(array_filter(explode('.', $domain)));
        $compoundSuffixes = ['co.uk', 'com.au', 'co.nz', 'co.za', 'com.pk'];
        $suffix = implode('.', array_slice($parts, -2));
        $labelIndex = in_array($suffix, $compoundSuffixes, true) ? -3 : -2;
        $label = $parts[count($parts) + $labelIndex] ?? ($parts[0] ?? $domain);

        return Str::of($label)->replace(['-', '_'], ' ')->headline()->toString();
    }

    private function pageFacts(string $url): array
    {
        if (! $this->safeToFetch($url)) {
            return ['title' => null, 'word_count' => 0, 'headings' => []];
        }

        try {
            $response = Http::withHeaders(['User-Agent' => 'GrowShopHighResearch/1.0'])
                ->withOptions(['allow_redirects' => false])->connectTimeout(5)->timeout(10)->get($url);
            if (! $response->successful() || ! str_contains(strtolower((string) $response->header('Content-Type')), 'text/html')) {
                return ['title' => null, 'word_count' => 0, 'headings' => []];
            }
            $html = Str::limit($response->body(), 750000, '');
            preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $title);
            preg_match_all('/<h[1-3][^>]*>(.*?)<\/h[1-3]>/is', $html, $headings);
            $text = preg_replace('/\s+/', ' ', strip_tags(preg_replace('/<(script|style|nav|footer)[^>]*>.*?<\/\1>/is', ' ', $html)));

            return [
                'title' => isset($title[1]) ? html_entity_decode(trim(strip_tags($title[1]))) : null,
                'word_count' => str_word_count((string) $text),
                'headings' => collect($headings[1] ?? [])->map(fn ($value) => Str::limit(trim(strip_tags(html_entity_decode($value))), 120))->filter()->take(8)->values()->all(),
            ];
        } catch (\Throwable) {
            return ['title' => null, 'word_count' => 0, 'headings' => []];
        }
    }

    private function safePublicUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || blank($parts['host'] ?? null)) {
            return false;
        }
        $host = strtolower((string) $parts['host']);
        if ($host === 'localhost' || str_ends_with($host, '.local')) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private function safeToFetch(string $url): bool
    {
        if (! $this->safePublicUrl($url)) {
            return false;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return true;
        }

        $records = function_exists('dns_get_record')
            ? @dns_get_record($host, DNS_A | DNS_AAAA)
            : [];
        $addresses = collect(is_array($records) ? $records : [])
            ->flatMap(fn (array $record): array => array_values(array_filter([
                $record['ip'] ?? null,
                $record['ipv6'] ?? null,
            ])))
            ->all();

        if ($addresses === []) {
            $addresses = gethostbynamel($host) ?: [];
        }
        if ($addresses === []) {
            return false;
        }
        foreach ($addresses as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
    }

    private function domain(string $url): string
    {
        $host = parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST);

        return preg_replace('/^www\./', '', strtolower((string) $host));
    }
}
