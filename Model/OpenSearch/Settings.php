<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\OpenSearch;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager;

class Settings
{
    public const TYPES = ['product-name' => 'products', 'category-name' => 'categories'];
    private const PATH = 'js_launcher_advanced/';

    /**
     * Initialize installation-wide settings.
     *
     * @param ScopeConfigInterface $config
     * @param Manager $modules
     */
    public function __construct(
        private ScopeConfigInterface $config,
        private Manager $modules,
    ) {
    }

    /**
     * Check provider configuration and platform compatibility.
     *
     * @param string $type
     */
    public function enabled(string $type): bool
    {
        $engine = (string) $this->config->getValue('catalog/search/engine');
        return isset(self::TYPES[$type]) &&
            ($engine === '' || $engine === 'opensearch') &&
            $this->config->isSetFlag(self::PATH . 'options/enabled') &&
            $this->config->isSetFlag(self::PATH . 'options/entity_search_enabled') &&
            $this->config->isSetFlag(self::PATH . 'opensearch/enabled') &&
            $this->config->isSetFlag(self::PATH . 'opensearch/' . str_replace('-', '_', $type)) &&
            in_array(
                (string) $this->config->getValue(self::PATH . 'search/' . self::TYPES[$type]),
                ['', 'auto', 'demand'],
                true
            );
    }

    /** The namespace is deliberately required before any index writes. */
    public function configured(): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_-]{2,39}$/D',
            (string) $this->config->getValue(self::PATH . 'opensearch/namespace')) === 1;
    }

    /** Whether native Adobe Commerce content versioning is installed. */
    public function versioned(): bool
    {
        return $this->modules->isEnabled('Magento_Staging');
    }

    /**
     * Allow guarded SQL reads when the catalog engine is unavailable.
     */
    public function fallback(): bool
    {
        return $this->config->isSetFlag(self::PATH . 'opensearch/fallback');
    }

    /**
     * Allow bounded typo matching below literal matches.
     */
    public function fuzzy(): bool
    {
        return $this->config->isSetFlag(self::PATH . 'opensearch/fuzzy');
    }

    /**
     * Isolate the catalog by installation and entity group.
     *
     * @param string $type
     */
    public function alias(string $type): string
    {
        $namespace = (string) $this->config->getValue(self::PATH . 'opensearch/namespace');
        if (!isset(self::TYPES[$type]) || !preg_match('/^[a-z0-9][a-z0-9_-]{2,39}$/D', $namespace)) {
            throw new \RuntimeException('Set a unique Launcher namespace (3-40 lowercase characters).');
        }
        return 'webficial_launcher_' . $namespace . '_' . self::TYPES[$type];
    }

    /**
     * Resolve the native scheduled indexer identifier.
     *
     * @param string $type
     */
    public function indexerId(string $type): string
    {
        if (!isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException('Unknown catalog index.');
        }
        return 'webficial_launcher_' . self::TYPES[$type];
    }
}
