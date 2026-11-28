<?php
declare(strict_types=1);

namespace Ksfraser\ProductCatalog\Client;

use Ksfraser\ProductCatalog\CatalogAuthException;
use Ksfraser\ProductCatalog\CatalogFetchResult;
use Ksfraser\ProductCatalog\CatalogProduct;
use Ksfraser\ProductCatalog\CatalogSourceException;
use Ksfraser\ProductCatalog\CatalogSourceInterface;

/**
 * WooCommerce REST API v3 client.
 *
 * Authentication: Basic auth with consumer_key/consumer_secret.
 *
 * Set KSF_WC_CONSUMER_KEY / KSF_WC_CONSUMER_SECRET env vars or pass them
 * to the constructor.
 *
 * Docs: https://woocommerce.github.io/woocommerce-rest-api-docs/
 */
class WooCommerceClient implements CatalogSourceInterface
{
    /** @var string Store URL (e.g. https://example.com) */
    private string $storeUrl;
    /** @var string Consumer key */
    private string $consumerKey;
    /** @var string Consumer secret */
    private string $consumerSecret;
    /** @var string API version */
    private string $apiVersion = 'wc/v3';
    /** @var int Request timeout seconds */
    private int $timeout = 30;
    /** @var bool Whether credentials are configured */
    private bool $authenticated = false;

    public function __construct(
        string $storeUrl,
        ?string $consumerKey = null,
        ?string $consumerSecret = null
    ) {
        $this->storeUrl = rtrim($storeUrl, '/');
        $this->consumerKey = $consumerKey ?? getenv('KSF_WC_CONSUMER_KEY') ?? '';
        $this->consumerSecret = $consumerSecret ?? getenv('KSF_WC_CONSUMER_SECRET') ?? '';
        $this->authenticated = $this->consumerKey !== '' && $this->consumerSecret !== '';
    }

    public function sourceName(): string
    {
        return 'woocommerce';
    }

    public function isAuthenticated(): bool
    {
        return $this->authenticated;
    }

    /**
     * @inheritDoc
     */
    public function fetchProducts(int $page = 1, int $per_page = 50, ?string $since = null): CatalogFetchResult
    {
        if (!$this->authenticated) {
            return new CatalogFetchResult(
                false,
                [],
                'WooCommerce not authenticated: set KSF_WC_CONSUMER_KEY and KSF_WC_CONSUMER_SECRET'
            );
        }

        $params = [
            'page' => $page,
            'per_page' => min($per_page, 100),
            '_fields' => 'id,sku,name,description,regular_price,sale_price,price,currency,categories,variations,meta_data',
        ];
        if ($since !== null) {
            $params['after'] = $since;
        }

        $url = $this->storeUrl . '/wp-json/' . $this->apiVersion . '/products?' . http_build_query($params);

        $response = $this->get($url);
        if ($response === false) {
            return new CatalogFetchResult(false, [], 'WooCommerce request failed');
        }

        $httpCode = (int)($response['http_code'] ?? 0);
        $body = $response['body'] ?? '';

        if ($httpCode === 401) {
            return new CatalogFetchResult(false, [], 'WooCommerce authentication failed (401)');
        }
        if ($httpCode >= 400) {
            return new CatalogFetchResult(false, [], "WooCommerce API error (HTTP $httpCode): " . mb_substr($body, 0, 200));
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            return new CatalogFetchResult(false, [], 'WooCommerce returned non-JSON response');
        }

        $products = [];
        foreach ($data as $item) {
            $products[] = $this->normalizeProduct($item);
        }

        // Total count from X-WP-Total header
        $total = null;
        $headers = $response['headers'] ?? [];
        foreach ($headers as $h) {
            if (stripos($h, 'X-WP-Total:') === 0) {
                $total = (int)trim(substr($h, 11));
                break;
            }
        }

        return new CatalogFetchResult(true, $products, null, $total, $page, count($products));
    }

    public function fetchProduct(string $source_product_id): ?CatalogProduct
    {
        if (!$this->authenticated) {
            return null;
        }

        $url = $this->storeUrl . '/wp-json/' . $this->apiVersion . '/products/' . (int)$source_product_id
            . '?_fields=id,sku,name,description,regular_price,sale_price,price,currency,categories,variations,meta_data';

        $response = $this->get($url);
        if ($response === false || !isset($response['body'])) {
            return null;
        }

        $httpCode = (int)($response['http_code'] ?? 0);
        if ($httpCode >= 400) {
            return null;
        }

        $item = json_decode($response['body'], true);
        if (!is_array($item)) {
            return null;
        }

        return $this->normalizeProduct($item);
    }

    /**
     * Normalize a WooCommerce product into a CatalogProduct.
     */
    private function normalizeProduct(array $item): CatalogProduct
    {
        $id = (string)($item['id'] ?? '');
        $name = (string)($item['name'] ?? '');
        $sku = $item['sku'] ?? null;
        $description = $item['description'] ?? null;
        $currency = $item['currency'] ?? 'CAD';

        // WooCommerce: regular_price is the base, sale_price when on sale
        $retail = null;
        if (isset($item['sale_price']) && $item['sale_price'] !== '' && $item['sale_price'] !== null) {
            $retail = (float)$item['sale_price'];
        } elseif (isset($item['regular_price']) && $item['regular_price'] !== '') {
            $retail = (float)$item['regular_price'];
        } elseif (isset($item['price']) && $item['price'] !== '') {
            $retail = (float)$item['price'];
        }

        // Wholesale price: look in meta_data for a wholesale key
        $wholesale = null;
        $meta = $item['meta_data'] ?? [];
        foreach ($meta as $m) {
            $key = $m['key'] ?? '';
            if (stripos($key, 'wholesale') !== false || stripos($key, '_wholesale_price') !== false) {
                $wholesale = (float)($m['value'] ?? 0);
                break;
            }
        }

        // Categories
        $category = null;
        $cats = $item['categories'] ?? [];
        if (!empty($cats)) {
            $category = $cats[0]['name'] ?? null;
        }

        // Variants
        $variants = [];
        $varList = $item['variations'] ?? [];
        foreach ($varList as $v) {
            $varId = (string)($v['id'] ?? '');
            $varSku = $v['sku'] ?? null;
            $varName = $v['name'] ?? null;
            $varPrice = null;
            if (isset($v['sale_price']) && $v['sale_price'] !== '') {
                $varPrice = (float)$v['sale_price'];
            } elseif (isset($v['regular_price']) && $v['regular_price'] !== '') {
                $varPrice = (float)$v['regular_price'];
            }
            $variants[$varSku ?? $varId] = [
                'source_variant_id' => $varId,
                'sku' => $varSku,
                'name' => $varName,
                'retail_price' => $varPrice,
                'wholesale_price' => null,
            ];
        }

        return new CatalogProduct(
            'woocommerce',
            $id,
            $name,
            $sku,
            $description,
            $retail,
            $wholesale,
            $currency,
            $category,
            $item,
            $variants
        );
    }

    /**
     * Make a GET request to the WooCommerce API with Basic Auth.
     *
     * @return array|false ['http_code'=>int, 'body'=>string, 'headers'=>array]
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
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Authorization: Basic ' . base64_encode($this->consumerKey . ':' . $this->consumerSecret),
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
