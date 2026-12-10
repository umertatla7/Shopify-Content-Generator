<?php

namespace Tests\Unit;

use App\Services\DataForSeoService;
use App\Services\SearchResearchService;
use ReflectionMethod;
use Tests\TestCase;

class SearchResearchServiceTest extends TestCase
{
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
}
