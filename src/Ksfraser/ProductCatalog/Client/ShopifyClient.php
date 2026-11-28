<?php
declare(strict_types=1);

namespace Ksfraser\ProductCatalog\Client;

use Ksfraser\ProductCatalog\CatalogFetchResult;
use Ksfraser\ProductCatalog\CatalogProduct;
use Ksfraser\ProductCatalog\CatalogSourceInterface;

/**
 * Shopify Admin API client (REST).
 *
 * Authentication: API key + password (Basic auth) or access token (Bearer).
 *
 * Set KSF_SHOPIFY_STORE, KSF_SHOPIFY_API_KEY, KSF_SHOPIFY_API_PASSWORD
 * (or KSF_SHOPIFY_ACCESS_TOKEN) env vars or pass to constructor.
 *
 * Docs: https://shopify.dev/docs/admin-api/rest/reference/products
 */
class ShopifyClient implements CatalogSourceInterface
{
    /** @var string Store domain (e.g. 'mystore.myshopify.com') */
    private string $storeDomain;
    /** @var string API key */
    private string $apiKey;
    /** @var string API password or access token */
    private string $apiSecret;
    /** @var bool Whether using access token (Bearer) vs API key/password (Basic) */
    private bool $useBearer = false;
    /** @var string API version */
    private string $apiVersion = '2024-01';
    /** @var int Request timeout seconds */
    private int $timeout = 30;
    /** @var bool Whether credentials are configured */
    private bool $authenticated = false;

    public function __construct(
        string $storeDomain,
        ?string $apiKey = null,
        ?string $apiSecret = null,
        bool $useBearer = false
    ) {
        $this->storeDomain = rtrim($storeDomain, '/');
        // Strip https:// if present
        $this->storeDomain = preg_replace('#^https?://#', '', $this->storeDomain);
        $this->apiKey = $apiKey ?? getenv('KSF_SHOPIFY_API_KEY') ?? '';
        $this->apiSecret = $apiSecret ?? getenv('KSF_SHOPIFY_API_PASSWORD') ?? getenv('KSF_SHOPIFY_ACCESS_TOKEN') ?? '';
        $this->useBearer = $useBearer;
        $this->authenticated = $this->apiKey !== '' && $this->apiSecret !== '';
    }

    public function sourceName(): string
    {
        return 'shopify';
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
                'Shopify not authenticated: set KSF_SHOPIFY_API_KEY and KSF_SHOPIFY_API_PASSWORD'
            );
        }

        $params = [
            'limit' => min($per_page, 250),
            'page' => $page,
            'fields' => 'id,title,sku,body_html,price,compare_at_price,currency,product_type,variants,metafields',
        ];
        if ($since !== null) {
            $params['updated_at_min'] = $since;
        }

        $url = 'https://' . $this->storeDomain . '/admin/api/' . $this->apiVersion . '/products.json?' . http_build_query($params);

        $response = $this->get($url);
        if ($response === false) {
            return new CatalogFetchResult(false, [], 'Shopify request failed');
        }

        $httpCode = (int)($response['http_code'] ?? 0);
        $body = $response['body'] ?? '';

        if ($httpCode === 401) {
            return new CatalogFetchResult(false, [], 'Shopify authentication failed (401)');
        }
        if ($httpCode >= 400) {
            return new CatalogFetchResult(false, [], "Shopify API error (HTTP $httpCode): " . mb_substr($body, 0, 200));
        }

        $data = json_decode($body, true);
        if (!is_array($data) || !isset($data['products'])) {
            return new CatalogFetchResult(false, [], 'Shopify returned unexpected response');
        }

        $products = [];
        foreach ($data['products'] as $item) {
            $products[] = $this->normalizeProduct($item);
        }

        return new CatalogFetchResult(true, $products, null, null, $page, count($products));
    }

    public function fetchProduct(string $source_product_id): ?CatalogProduct
    {
        if (!$this->authenticated) {
            return null;
        }

        $url = 'https://' . $this->storeDomain . '/admin/api/' . $this->apiVersion . '/products/' . (int)$source_product_id . '.json';

        $response = $this->get($url);
        if ($response === false || !isset($response['body'])) {
            return null;
        }

        $httpCode = (int)($response['http_code'] ?? 0);
        if ($httpCode >= 400) {
            return null;
        }

        $data = json_decode($response['body'], true);
        if (!is_array($data) || !isset($data['product'])) {
            return null;
        }

        return $this->normalizeProduct($data['product']);
    }

    /**
     * Normalize a Shopify product into a CatalogProduct.
     */
    private function normalizeProduct(array $item): CatalogProduct
    {
        $id = (string)($item['id'] ?? '');
        $name = (string)($item['title'] ?? '');
        $sku = $item['sku'] ?? null;
        $description = $item['body_html'] ?? null;
        $currency = $item['currency'] ?? 'CAD';

        // Shopify: variants hold the actual pricing
        $variants = $item['variants'] ?? [];
        $retail = null;
        $wholesale = null;

        if (!empty($variants)) {
            // Use the first variant's price as the base retail price
            $firstVariant = $variants[0];
            $retail = (float)($firstVariant['price'] ?? 0);
            // Compare-at price is the "retail" reference; price is the selling price
            $compareAt = (float)($firstVariant['compare_at_price'] ?? 0);
            if ($compareAt > 0 && $compareAt > $retail) {
                $retail = $compareAt;
            }

            // Look for wholesale in metafields
            $metafields = $item['metafields'] ?? [];
            foreach ($metafields as $mf) {
                $key = $mf['key'] ?? '';
                if (stripos($key, 'wholesale') !== false) {
                    $wholesale = (float)($mf['value'] ?? 0);
                    break;
                }
            }
        } else {
            $retail = (float)($item['price'] ?? 0);
        }

        // Product type as category
        $category = $item['product_type'] ?? null;

        // Normalize variants
        $variantList = [];
        foreach ($variants as $v) {
            $varSku = $v['sku'] ?? null;
            $varId = (string)($v['id'] ?? '');
            $variantList[$varSku ?? $varId] = [
                'source_variant_id' => $varId,
                'sku' => $varSku,
                'name' => $v['title'] ?? null,
                'retail_price' => (float)($v['price'] ?? 0),
                'wholesale_price' => null,
            ];
        }

        return new CatalogProduct(
            'shopify',
            $id,
            $name,
            $sku,
            $description,
            $retail,
            $wholesale,
            $currency,
            $category,
            $item,
            $variantList
        );
    }

    /**
     * Make a GET request to the Shopify Admin API.
     *
     * @return array|false ['http_code'=>int, 'body'=>string, 'headers'=>array]
     */
    private function get(string $url): array|false
    {
        $ch = curl_init();
        $authString = $this->apiKey . ':' . $this->apiSecret;
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                $this->useBearer
                    ? 'X-Shopify-Access-Token: ' . $this->apiSecret
                    : 'Authorization: Basic ' . base64_encode($authString),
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
}
