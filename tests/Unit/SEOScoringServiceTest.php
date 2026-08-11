<?php

namespace Tests\Unit;

use App\Services\SEOScoringService;
use PHPUnit\Framework\TestCase;

class SEOScoringServiceTest extends TestCase
{
    public function test_score_exposes_deterministic_measurements_and_limitations(): void
    {
        $body = '<h2>How to choose a linen shirt</h2><p>'.str_repeat('A linen shirt is light and comfortable for warm days. ', 55).'</p>';

        $result = (new SEOScoringService)->analyze([
            'body' => $body,
            'primary_keyword' => 'linen shirt',
            'meta_title' => 'How to Choose a Linen Shirt for Warm Weather',
            'meta_description' => str_repeat('Helpful linen shirt buying advice. ', 4),
            'slug' => 'choose-a-linen-shirt',
            'faq' => [['question' => 'How should it fit?', 'answer' => 'Comfortably.']],
        ]);

        $this->assertSame('content-quality-v2', $result['score_details']['methodology_version']);
        $this->assertSame('deterministic_on_page_checks', $result['score_details']['measurement_type']);
        $this->assertGreaterThan(0, $result['score_details']['word_count']);
        $this->assertTrue($result['score_details']['has_subheadings']);
        $this->assertStringContainsString('does not predict rankings', $result['score_details']['limitations']);
        $this->assertGreaterThanOrEqual(0, $result['seo_score']);
        $this->assertLessThanOrEqual(100, $result['seo_score']);
        $this->assertGreaterThanOrEqual(0, $result['readability_score']);
        $this->assertLessThanOrEqual(100, $result['readability_score']);
    }

    public function test_excessive_keyword_density_is_penalized(): void
    {
        $service = new SEOScoringService;
        $base = [
            'meta_title' => 'A Helpful and Complete Linen Shirt Buying Guide',
            'meta_description' => str_repeat('Practical guidance for choosing clothing. ', 4),
            'slug' => 'linen-shirt-guide',
            'primary_keyword' => 'linen shirt',
        ];

        $natural = $service->analyze([...$base, 'body' => '<h2>Guide</h2><p>'.str_repeat('This breathable fabric works well in warm weather and feels comfortable. ', 40).'A linen shirt can be a useful option.</p>']);
        $stuffed = $service->analyze([...$base, 'body' => '<h2>Guide</h2><p>'.str_repeat('linen shirt ', 250).'</p>']);

        $this->assertGreaterThan($stuffed['seo_score'], $natural['seo_score']);
        $this->assertGreaterThan(3.5, $stuffed['score_details']['keyword_density_percent']);
    }
}
