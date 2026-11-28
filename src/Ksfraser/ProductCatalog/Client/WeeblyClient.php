<?php
declare(strict_types=1);

namespace Ksfraser\ProductCatalog\Client;

use Ksfraser\ProductCatalog\CatalogFetchResult;
use Ksfraser\ProductCatalog\CatalogProduct;
use Ksfraser\ProductCatalog\CatalogSourceInterface;

/**
 * Weebly client.
 *
 * Weebly does not publish a open product catalog API for third parties.
 * This client supports two modes:
 *   1) Sitemap scraping - fetch the sitemap.xml, find product pages, scrape structured data (JSON-LD)
 *   2) Placeholder for future Weebly API access
 *
 * Set KSF_WEEBLY_SITE_URL env var or pass to constructor.
 */
class WeeblyClient implements CatalogSourceInterface
{
    /** @var string Site URL (e.g. https://example.weebly.com) */
    private string $siteUrl;
    /** @var int Request timeout seconds */
    private int $timeout = 30;
    /** @var bool Whether we have a usable site URL */
    private bool $authenticated = false;

    public function __construct(?string $siteUrl = null)
    {
        $this->siteUrl = rtrim($siteUrl ?? getenv('KSF_WEEBLY_SITE_URL') ?? '', '/');
        $this->authenticated = $this->siteUrl !== '';
    }

    public function sourceName(): string
    {
        return 'weebly';
    }

    public function isAuthenticated(): bool
    {
        return $this->authenticated;
    }

    public function fetchProducts(int $page = 1, int $per_page = 50, ?string $since = null): CatalogFetchResult
    {
        if (!$this->authenticated) {
            return new CatalogFetchResult(
                false,
                [],
                'Weebly not configured: set KSF_WEEBLY_SITE_URL'
            );
        }

        // Fetch sitemap to discover product URLs
        $sitemapUrl = $this->siteUrl . '/sitemap.xml';
        $sitemap = $this->get($sitemapUrl);
        if ($sitemap === false) {
            return new CatalogFetchResult(false, [], 'Could not fetch Weebly sitemap');
        }

        $urls = $this->parseSitemap($sitemap['body'] ?? '');
        // Filter to likely product pages
        $productUrls = array_values(array_filter($urls, fn(string $u) => $this->isProductUrl($u)));

        // Paginate
        $offset = ($page - 1) * $per_page;
        $pageUrls = array_slice($productUrls, $offset, $per_page);

        $products = [];
        foreach ($pageUrls as $url) {
            $product = $this->scrapeProductPage($url);
            if ($product !== null) {
                $products[] = $product;
            }
        }

        return new CatalogFetchResult(true, $products, null, count($productUrls), $page, count($products));
    }

    public function fetchProduct(string $source_product_id): ?CatalogProduct
    {
        // source_product_id is treated as a URL for Weebly
        if (!$this->authenticated) {
            return null;
        }
        return $this->scrapeProductPage($source_product_id);
    }

    /**
     * Scrape a single Weebly product page for JSON-LD structured data.
     */
    private function scrapeProductPage(string $url): ?CatalogProduct
    {
        $response = $this->get($url);
        if ($response === false || !isset($response['body'])) {
            return null;
        }

        $httpCode = (int)($response['http_code'] ?? 0);
        if ($httpCode >= 400) {
            return null;
        }

        $html = $response['body'];

        // Extract JSON-LD Product structured data
        $jsonLd = $this->extractJsonLd($html);
        if ($jsonLd === null) {
            return null;
        }

        // Determine if it's a Product type
        $type = $jsonLd['@type'] ?? '';
        if (is_array($type)) {
            if (!in_array('Product', $type, true)) {
                return null;
            }
        } elseif ($type !== 'Product') {
            return null;
        }

        $name = $jsonLd['name'] ?? basename($url);
        $sku = $jsonLd['sku'] ?? null;
        $description = $jsonLd['description'] ?? null;
        $offers = $jsonLd['offers'] ?? [];
        $retail = null;
        $currency = 'CAD';
        if (is_array($offers)) {
            $retail = (float)($offers['price'] ?? 0);
            $currency = $offers['priceCurrency'] ?? 'CAD';
        } elseif (is_object($offers)) {
            $retail = (float)($offers->price ?? 0);
            $currency = $offers->priceCurrency ?? 'CAD';
        }

        // Source product ID = URL for Weebly
        $sourceId = $url;

        return new CatalogProduct(
            'weebly',
            $sourceId,
            (string)$name,
            $sku,
            (string)$description,
            $retail,
            null, // Weebly scraping doesn't expose wholesale
            $currency,
            null,
            ['url' => $url, 'html_length' => strlen($html)],
            []
        );
    }

    /**
     * Fetch a URL and return response.
     */
    private function get(string $url): array|false
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER => [
                'Accept: text/html,application/json',
                'User-Agent: ksf_product_catalog/1.0',
            ],
            CURLOPT_HEADER => true,
        ]);

        $raw = curl_exec($ch);
        if ($raw === false) {
            curl_close($ch);
            return false;
        }

        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $headerRaw = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);

        $headers = [];
        foreach (explode("\r\n", $headerRaw) as $line) {
            $headers[] = $line;
        }

        curl_close($ch);

        return [
            'http_code' => $httpCode,
            'body' => $body,
            'headers' => $headers,
        ];
    }

    /**
     * Parse sitemap XML and extract URLs.
     */
    private function parseSitemap(string $xml): array
    {
        $urls = [];
        // Simple regex extraction of <loc> tags
        if (preg_match_all('#<loc[^>]*>(.*?)</loc>#is', $xml, $matches)) {
            foreach ($matches[1] as $url) {
                $urls[] = trim((string)$url);
            }
        }
        return $urls;
    }

    /**
     * Heuristic: is this URL likely a product page?
     */
    private function isProductUrl(string $url): bool
    {
        $lower = strtolower($url);
        $productKeywords = ['product', 'shop', 'item', 'buy', 'store', 'catalog', 'p', '/p/'];
        foreach ($productKeywords as $kw) {
            if (strpos($lower, $kw) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Extract JSON-LD from HTML.
     */
    private function extractJsonLd(string $html): ?array
    {
        if (preg_match_all('#<script[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $matches)) {
            foreach ($matches[1] as $json) {
                $data = json_decode(trim($json), true);
                if (is_array($data) && isset($data['@type'])) {
                    return $data;
                }
                // Some pages wrap in an array
                if (is_array($data) && !empty($data) && is_array($data[0]) && isset($data[0]['@type'])) {
                    return $data[0];
                }
            }
        }
        return null;
    }
}
