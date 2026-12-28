<?php

namespace Tests\Unit;

use App\Support\WebhookApiUrlBuilder;
use PHPUnit\Framework\TestCase;

class WebhookApiUrlBuilderTest extends TestCase
{
    public function test_builds_type_1_and_2_api_urls(): void
    {
        $this->assertSame(
            'https://bendcase.com/api',
            WebhookApiUrlBuilder::build('1', 'bendcase.com')
        );
        $this->assertSame(
            'https://bendcase.com/api',
            WebhookApiUrlBuilder::build(2, 'https://www.bendcase.com/')
        );
    }

    public function test_builds_type_3_wp_site_api_url(): void
    {
        $this->assertSame(
            'https://bendcase.com/wp-json/pbn-hidden-link-manager/v1',
            WebhookApiUrlBuilder::build('3', 'bendcase.com')
        );
    }

    public function test_allowed_types_are_1_2_3(): void
    {
        $this->assertSame(
            ['1', '2', '3'],
            WebhookApiUrlBuilder::allowedTypes()
        );
    }

    public function test_normalize_type_accepts_int_and_string(): void
    {
        $this->assertSame('1', WebhookApiUrlBuilder::normalizeType(1));
        $this->assertSame('2', WebhookApiUrlBuilder::normalizeType('2'));
        $this->assertSame('3', WebhookApiUrlBuilder::normalizeType(3));
    }

    public function test_normalize_type_maps_wp_site_alias_case_insensitive(): void
    {
        $this->assertSame('3', WebhookApiUrlBuilder::normalizeType('wp_site'));
        $this->assertSame('3', WebhookApiUrlBuilder::normalizeType('WP_SITE'));
        $this->assertSame('3', WebhookApiUrlBuilder::normalizeType('Wp_Site'));
    }

    public function test_build_wp_site_alias_matches_type_3_url(): void
    {
        $expected = 'https://bendcase.com/wp-json/pbn-hidden-link-manager/v1';
        $this->assertSame($expected, WebhookApiUrlBuilder::build('3', 'bendcase.com'));
        $this->assertSame($expected, WebhookApiUrlBuilder::build('wp_site', 'bendcase.com'));
        $this->assertSame($expected, WebhookApiUrlBuilder::build('WP_SITE', 'bendcase.com'));
    }
}
