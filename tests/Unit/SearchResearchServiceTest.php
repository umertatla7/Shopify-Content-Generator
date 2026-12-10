<?php

namespace Tests\Unit;

use App\Services\DataForSeoService;
use App\Services\SearchResearchService;
use ReflectionMethod;
use Tests\TestCase;

class SearchResearchServiceTest extends TestCase
{
    public function test_it_keeps_a_valid_reference_when_server_dns_cannot_fetch_the_page(): void
    {
        $search = $this->mock(DataForSeoService::class);
        $search->shouldReceive('organicResults')->once()->andReturn([[
            'title' => 'A useful buying guide',
            'url' => 'https://reference-site.invalid-domain-example.com/guide',
            'description' => 'Search result summary.',
        ]]);

        $research = (new SearchResearchService($search))->research('buying guide');

        $this->assertSame(1, $research['validated_source_count']);
        $this->assertSame('reference-site.invalid-domain-example.com', $research['sources'][0]['domain']);
        $this->assertSame('Invalid Domain Example', $research['sources'][0]['site_name']);
        $this->assertSame(0, $research['sources'][0]['word_count']);
    }

    public function test_it_accepts_a_valid_public_hostname_for_display_without_requiring_dns_resolution(): void
    {
        $service = new SearchResearchService($this->mock(DataForSeoService::class));
        $safePublicUrl = new ReflectionMethod($service, 'safePublicUrl');

        $this->assertTrue($safePublicUrl->invoke($service, 'https://reference-site.invalid-domain-example.com/guide'));
        $this->assertFalse($safePublicUrl->invoke($service, 'http://localhost/internal'));
        $this->assertFalse($safePublicUrl->invoke($service, 'http://127.0.0.1/internal'));
    }

    public function test_it_unwraps_google_redirects_and_derives_the_real_site_name(): void
    {
        $service = new SearchResearchService($this->mock(DataForSeoService::class));
        $normalize = new ReflectionMethod($service, 'normalizeResult');
        $siteName = new ReflectionMethod($service, 'siteName');

        $result = $normalize->invoke($service, [
            'title' => 'Snowboards',
            'url' => 'https://www.google.com/url?sa=t&url=https%3A%2F%2Fwww.lib-tech.com%2Fsnowboards%2F',
            'domain' => 'google.com',
        ]);

        $this->assertSame('https://www.lib-tech.com/snowboards/', $result['url']);
        $this->assertSame('lib-tech.com', $result['domain']);
        $this->assertSame('Lib Tech', $siteName->invoke($service, $result['domain']));
    }

    public function test_it_normalizes_scheme_less_encoded_and_google_amp_result_urls(): void
    {
        $service = new SearchResearchService($this->mock(DataForSeoService::class));
        $normalize = new ReflectionMethod($service, 'normalizeResult');

        $schemeLess = $normalize->invoke($service, ['url' => '//evo.com/guides/snowboards']);
        $encoded = $normalize->invoke($service, ['url' => 'https%3A%2F%2Frei.com%2Flearn%2Fsnowboards']);
        $amp = $normalize->invoke($service, ['url' => 'https://www.google.com/amp/s/www.burton.com/us/en/content/snowboard-guide']);

        $this->assertSame('https://evo.com/guides/snowboards', $schemeLess['url']);
        $this->assertSame('https://rei.com/learn/snowboards', $encoded['url']);
        $this->assertSame('https://www.burton.com/us/en/content/snowboard-guide', $amp['url']);
    }
}
