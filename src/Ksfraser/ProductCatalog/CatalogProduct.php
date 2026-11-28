<?php
declare(strict_types=1);

namespace Ksfraser\ProductCatalog;

/**
 * Base exception for product catalog import errors.
 */
class CatalogImportException extends \Exception
{
}

/**
 * Thrown when authentication with a source fails.
 */
class CatalogAuthException extends CatalogImportException
{
}

/**
 * Thrown when a source is unreachable or returns an error.
 */
class CatalogSourceException extends CatalogImportException
{
}

/**
 * Represents a product sourced from an external catalog (Shopify, WooCommerce, Weebly).
 */
class CatalogProduct
{
    /** @var string Source system identifier (e.g. 'shopify', 'woocommerce', 'weebly') */
    public string $source;
    /** @var string External product ID in the source system */
    public string $source_product_id;
    /** @var string Product title/name */
    public string $name;
    /** @var string|null Product SKU */
    public ?string $sku;
    /** @var string|null Product description */
    public ?string $description;
    /** @var float|null Retail price (what end consumers pay) */
    public ?float $retail_price;
    /** @var float|null Wholesale price (requires login, what resellers pay) */
    public ?float $wholesale_price;
    /** @var string|null Currency code */
    public ?string $currency;
    /** @var string|null Category in source system */
    public ?string $category;
    /** @var array<string, mixed> Raw source data (JSON-decoded) */
    public array $raw = [];
    /** @var array<string, array> Variants: key = variant SKU, value = [name, retail, wholesale, ...] */
    public array $variants = [];

    public function __construct(
        string $source,
        string $source_product_id,
        string $name,
        ?string $sku = null,
        ?string $description = null,
        ?float $retail_price = null,
        ?float $wholesale_price = null,
        ?string $currency = null,
        ?string $category = null,
        array $raw = [],
        array $variants = []
    ) {
        $this->source = $source;
        $this->source_product_id = $source_product_id;
        $this->name = $name;
        $this->sku = $sku;
        $this->description = $description;
        $this->retail_price = $retail_price;
        $this->wholesale_price = $wholesale_price;
        $this->currency = $currency;
        $this->category = $category;
        $this->raw = $raw;
        $this->variants = $variants;
    }
}

/**
 * Result of fetching products from a source.
 */
class CatalogFetchResult
{
    /** @var bool Whether the fetch succeeded */
    public bool $success = false;
    /** @var CatalogProduct[] Products fetched */
    public array $products = [];
    /** @var string|null Error message if failed */
    public ?string $error = null;
    /** @var int|null Total products available at source (for pagination) */
    public ?int $total_available;
    /** @var int|null Page fetched */
    public ?int $page;
    /** @var int|null Products per page */
    public ?int $per_page;

    public function __construct(
        bool $success = false,
        array $products = [],
        ?string $error = null,
        ?int $total_available = null,
        ?int $page = null,
        ?int $per_page = null
    ) {
        $this->success = $success;
        $this->products = $products;
        $this->error = $error;
        $this->total_available = $total_available;
        $this->page = $page;
        $this->per_page = $per_page;
    }
}

/**
 * Interface for product catalog source clients.
 *
 * Implementations handle authentication, pagination, and normalization
 * for a specific e-commerce platform (Shopify, WooCommerce, Weebly).
 */
interface CatalogSourceInterface
{
    /**
     * Return a human-readable source name.
     *
     * @return string
     */
    public function sourceName(): string;

    /**
     * Check whether the client is authenticated and can make requests.
     *
     * @return bool
     */
    public function isAuthenticated(): bool;

    /**
     * Fetch products from the source.
     *
     * @param int $page Page number (1-based)
     * @param int $per_page Items per page
     * @param string|null $since Only products updated after this ISO-8601 timestamp
     * @return CatalogFetchResult
     */
    public function fetchProducts(int $page = 1, int $per_page = 50, ?string $since = null): CatalogFetchResult;

    /**
     * Fetch a single product by its external ID.
     *
     * @param string $source_product_id
     * @return CatalogProduct|null
     */
    public function fetchProduct(string $source_product_id): ?CatalogProduct;
}
