<?php

namespace App\Services;

class CrawlerDetector
{
    /**
     * Regex matching major search engine spiders, social preview bots, SEO scrapers, and AI crawlers.
     */
    private const string CRAWLER_PATTERN = '/('
        .'googlebot|google-inspectiontool|googleother|adsbot-google|mediapartners-google|apis-google|storebot-google|'
        .'bingbot|msnbot|adidxbot|bingpreview|'
        .'yandexbot|yandeximages|yandexvideo|yandexmedia|yandexmobilebot|yadirectfetcher|yandex\.com\/bots|'
        .'baiduspider|duckduckbot|slurp|yahoo! slurp|applebot|petalbot|sogou|exabot|seznambot|qwantify|mojeekbot|naver|yeti|daum|'
        .'facebookexternalhit|facebot|twitterbot|linkedinbot|whatsapp|telegrambot|discordbot|slackbot|pinterestbot|redditbot|skypeuripreview|vkshare|viber|line-poker|'
        .'semrushbot|ahrefsbot|mj12bot|dotbot|rogerbot|screaming frog|sitebulb|dataforseobot|barkrowler|blexbot|'
        .'gptbot|oai-searchbot|chatgpt-user|claudebot|anthropic-ai|claude-web|bytespider|ccbot|perplexitybot|youbot|amazonbot|meta-externalagent|diffbot|omgili'
        .')/i';

    public function isSearchEngineOrBot(?string $userAgent): bool
    {
        $ua = trim((string) $userAgent);
        if ($ua === '') {
            return false;
        }

        if (preg_match(self::CRAWLER_PATTERN, $ua) === 1) {
            return true;
        }

        // Catch generic bot/spider/crawler user-agents that are not standard desktop/mobile browsers.
        if (preg_match('/\b(bot|spider|crawler|slurp|archiver|indexer)\b/i', $ua) === 1
            && preg_match('/\b(chrome|firefox|safari|edg|opr)\//i', $ua) !== 1) {
            return true;
        }

        return false;
    }
}
