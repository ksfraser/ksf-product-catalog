<?php
declare(strict_types=1);

namespace Ksfraser\ProductCatalog;

use Ksfraser\ProductCatalog\Client\ShopifyClient;
use Ksfraser\ProductCatalog\Client\WeeblyClient;
use Ksfraser\ProductCatalog\Client\WooCommerceClient;

/**
 * Registry of configured catalog sources.
 *
 * Manages instantiation and lifecycle of source clients so the FA module
 * can iterate over all configured sources (suppliers and competitors).
 */
class SourceRegistry
{
    /** @var CatalogSourceInterface[] */
    private array $sources = [];

    public function __construct(array $configs = [])
    {
        foreach ($configs as $config) {
            $this->add($config);
        }
    }

    /**
     * Add a source configuration.
     *
     * Config array keys:
     *   type: 'shopify'|'woocommerce'|'weebly'
     *   label: human-readable name
     *   role: 'supplier'|'competitor'
     *   plus client-specific params (store_url, api_key, etc.)
     */
    public function add(array $config): void
    {
        $type = $config['type'] ?? '';
        $client = null;

        switch ($type) {
            case 'woocommerce':
                $client = new WooCommerceClient(
                    $config['store_url'] ?? '',
                    $config['consumer_key'] ?? null,
                    $config['consumer_secret'] ?? null
                );
                break;
            case 'shopify':
                $client = new ShopifyClient(
                    $config['store_url'] ?? '',
                    $config['api_key'] ?? null,
                    $config['api_secret'] ?? null,
                    $config['use_bearer'] ?? false
                );
                break;
            case 'weebly':
                $client = new WeeblyClient($config['store_url'] ?? '');
                break;
        }

        if ($client !== null) {
            $this->sources[] = (object)array_merge($config, ['client' => $client]);
        }
    }

    /** @return array<int, object{type:string, label:string, role:string, client:CatalogSourceInterface, ...}> */
    public function all(): array
    {
        return $this->sources;
    }

    /** @return array<int, object{...}> Sources with role === 'supplier' */
    public function suppliers(): array
    {
        return array_filter($this->sources, fn($s) => ($s->role ?? '') === 'supplier');
    }

    /** @return array<int, object{...}> Sources with role === 'competitor' */
    public function competitors(): array
    {
        return array_filter($this->sources, fn($s) => ($s->role ?? '') === 'competitor');
    }

    public function count(): int
    {
        return count($this->sources);
    }

    public function authenticatedCount(): int
    {
        $n = 0;
        foreach ($this->sources as $s) {
            if ($s->client->isAuthenticated()) {
                $n++;
            }
        }
        return $n;
    }
}
