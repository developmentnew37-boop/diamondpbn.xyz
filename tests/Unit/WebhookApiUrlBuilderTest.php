<?php

namespace Tests\Unit;

use App\Support\WebhookApiUrlBuilder;
use PHPUnit\Framework\TestCase;

class WebhookApiUrlBuilderTest extends TestCase
{
    public function test_builds_batch_and_campaign_api_urls(): void
    {
        $this->assertSame(
            'https://bendcase.com/api',
            WebhookApiUrlBuilder::build('domain', 'bendcase.com')
        );
        $this->assertSame(
            'https://bendcase.com/api',
            WebhookApiUrlBuilder::build('campaign_domain', 'https://www.bendcase.com/')
        );
    }

    public function test_builds_wp_site_api_url(): void
    {
        $this->assertSame(
            'https://bendcase.com/wp-json/pbn-hidden-link-manager/v1',
            WebhookApiUrlBuilder::build('wp_site', 'bendcase.com')
        );
    }
}
