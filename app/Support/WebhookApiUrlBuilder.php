<?php

namespace App\Support;

use App\Models\CampaignDomain;
use App\Models\Domain;
use App\Models\WpSite;

class WebhookApiUrlBuilder
{
    /** PBN Domains list — `{site}/api` */
    public const TYPE_DOMAINS = '1';

    /** Target Domains (campaign_domains) — `{site}/api` */
    public const TYPE_TARGET_DOMAINS = '2';

    /** WP Sites — WP JSON plugin path */
    public const TYPE_WP_SITE = '3';

    /**
     * @return list<string>
     */
    public static function allowedTypes(): array
    {
        return [
            self::TYPE_DOMAINS,
            self::TYPE_TARGET_DOMAINS,
            self::TYPE_WP_SITE,
        ];
    }

    /**
     * Normalize JSON int/string domain_type to canonical '1'|'2'|'3'.
     * Alias: wp_site (any case) → 3 (WP Sites).
     */
    public static function normalizeType(mixed $value): string
    {
        $type = strtolower(trim((string) $value));

        if ($type === 'wp_site') {
            return self::TYPE_WP_SITE;
        }

        if (! in_array($type, self::allowedTypes(), true)) {
            throw new \InvalidArgumentException('Unsupported domain_type.');
        }

        return $type;
    }

    public static function hostFromDomain(string $domain): string
    {
        return Domain::normalizeDomain($domain);
    }

    public static function build(string $domainType, string $domain): string
    {
        $type = self::normalizeType($domainType);
        $host = self::hostFromDomain($domain);
        if ($host === '') {
            throw new \InvalidArgumentException('Domain is required.');
        }

        return match ($type) {
            self::TYPE_WP_SITE => ApiUrlHelper::restApiBase('https://'.$host.'/wp-json/pbn-hidden-link-manager/v1'),
            self::TYPE_DOMAINS, self::TYPE_TARGET_DOMAINS => ApiUrlHelper::normalizeForStorage('https://'.$host.'/api'),
            default => throw new \InvalidArgumentException('Unsupported domain_type.'),
        };
    }

    public static function normalizeName(string $domainType, string $domain): string
    {
        $type = self::normalizeType($domainType);

        return match ($type) {
            self::TYPE_WP_SITE => WpSite::normalizeDomain($domain),
            self::TYPE_TARGET_DOMAINS => CampaignDomain::normalizeDomain($domain),
            default => Domain::normalizeDomain($domain),
        };
    }
}
