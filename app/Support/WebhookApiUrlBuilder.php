<?php

namespace App\Support;

use App\Models\CampaignDomain;
use App\Models\Domain;
use App\Models\WpSite;

class WebhookApiUrlBuilder
{
    public const TYPE_DOMAIN = 'domain';

    public const TYPE_CAMPAIGN_DOMAIN = 'campaign_domain';

    public const TYPE_WP_SITE = 'wp_site';

    /**
     * @return list<string>
     */
    public static function allowedTypes(): array
    {
        return [
            self::TYPE_DOMAIN,
            self::TYPE_CAMPAIGN_DOMAIN,
            self::TYPE_WP_SITE,
        ];
    }

    public static function hostFromDomain(string $domain): string
    {
        return Domain::normalizeDomain($domain);
    }

    public static function build(string $domainType, string $domain): string
    {
        $host = self::hostFromDomain($domain);
        if ($host === '') {
            throw new \InvalidArgumentException('Domain is required.');
        }

        return match ($domainType) {
            self::TYPE_WP_SITE => ApiUrlHelper::restApiBase('https://'.$host.'/wp-json/pbn-hidden-link-manager/v1'),
            self::TYPE_DOMAIN, self::TYPE_CAMPAIGN_DOMAIN => ApiUrlHelper::normalizeForStorage('https://'.$host.'/api'),
            default => throw new \InvalidArgumentException('Unsupported domain_type.'),
        };
    }

    public static function normalizeName(string $domainType, string $domain): string
    {
        return match ($domainType) {
            self::TYPE_WP_SITE => WpSite::normalizeDomain($domain),
            self::TYPE_CAMPAIGN_DOMAIN => CampaignDomain::normalizeDomain($domain),
            default => Domain::normalizeDomain($domain),
        };
    }
}
