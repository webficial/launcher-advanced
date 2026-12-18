<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\Search;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\App\Config\ScopeConfigInterface;

/** Enforce installation, role and destination permissions before providers access data. */
class Access
{
    /**
     * Initialize the search authorization policy.
     *
     * @param AuthorizationInterface $auth
     * @param Manager $modules
     * @param ScopeConfigInterface $config
     */
    public function __construct(
        private AuthorizationInterface $auth,
        private Manager $modules,
        private ScopeConfigInterface $config,
    ) {
    }

    /**
     * List entity types available under the current configuration and ACLs.
     */
    public function types(): array
    {
        // Check shared role gates once per enumeration. Never cache grants across users.
        if (!$this->canSearch()) {
            return [];
        }
        $types = [];
        $modes = [];
        foreach (Definitions::MAP as $type => $definition) {
            $group = $this->group($type);
            $modes[$group] ??= $this->mode($group);
            if ($modes[$group] !== 'off' && $this->allowsType($type, $definition['acl'])) {
                $types[$type] = $this->translateType($type);
            }
        }
        return $types;
    }

    /**
     * Resolve how the group participates in entity search.
     *
     * @param string $group
     */
    public function mode(string $group): string
    {
        if (!isset(Definitions::GROUPS[$group])) {
            return 'off';
        }
        $value = $this->config->getValue('js_launcher_advanced/search/' . $group);
        if ($value === null || $value === '') {
            return in_array($group, Definitions::ON_DEMAND, true) ? 'demand' : 'auto';
        }
        return in_array($value, ['auto', 'demand', 'off'], true) ? $value : 'off';
    }

    /**
     * Check whether automatic entity search is enabled.
     */
    public function automatic(): bool
    {
        return (string) ($this->config->getValue('js_launcher_advanced/search/automatic') ?? '1') === '1';
    }

    /**
     * Check whether a child provider may expand an exact order match.
     *
     * @param string $type
     */
    public function related(string $type): bool
    {
        return (string) ($this->config->getValue('js_launcher_advanced/search/related_' . $type) ?? '1') === '1';
    }

    /**
     * Return the search debounce interval in milliseconds.
     */
    public function delay(): int
    {
        return max(200, min(1000, (int) ($this->config->getValue('js_launcher_advanced/search/debounce') ?: 300)));
    }

    /**
     * Return the configured minimum query length.
     */
    public function minimum(): int
    {
        return max(3, min(8, (int) ($this->config->getValue('js_launcher_advanced/search/min_length') ?: 3)));
    }

    /**
     * List groups that have at least one available provider.
     *
     * @param array|null $allowed
     */
    public function groups(?array $allowed = null): array
    {
        $allowed = $allowed ?? $this->types();
        $groups = [];
        foreach (Definitions::GROUPS as $group => $modes) {
            if (array_intersect($modes, array_keys($allowed))) {
                $groups[$group] = $this->translateGroup($group);
            }
        }
        return $groups;
    }

    /**
     * Find the group that owns a search provider.
     *
     * @param string $type
     */
    public function group(string $type): string
    {
        foreach (Definitions::GROUPS as $group => $modes) {
            if (in_array($type, $modes, true)) {
                return $group;
            }
        }
        return '';
    }

    /**
     * Translate the label for an individual search provider.
     *
     * @param string $key
     */
    private function translateType(string $key): string
    {
        return (string) match ($key) {
            'order' => __('Orders'),
            'invoice' => __('Invoices'),
            'shipment' => __('Shipments'),
            'creditmemo' => __('Credit Memos'),
            'sku' => __('SKU'),
            'customer' => __('Customers (email)'),
            'page' => __('CMS Pages'),
            'block' => __('CMS Blocks'),
            'category' => __('Category ID'),
            'track' => __('Tracking'),
            'email' => __('Orders by email'),
            'product-id' => __('Product ID'),
            'customer-id' => __('Customer ID'),
            'page-id' => __('CMS Page ID'),
            'block-id' => __('CMS Block ID'),
            'page-title' => __('Page Title / Text'),
            'block-title' => __('Block Title / Text'),
            'customer-name' => __('Customer Name'),
            'product-name' => __('Product Name'),
            'category-name' => __('Category Name'),
            'external-order' => __('External Order ID'),
            'rma' => __('Returns (RMA)'),
            'rma-id' => __('RMA ID'),
            'company-id' => __('Company ID'),
            'company-name' => __('Company Name'),
            default => '',
        };
    }

    /**
     * Translate the group label used in the search filter.
     *
     * @param string $key
     */
    private function translateGroup(string $key): string
    {
        return (string) match ($key) {
            'orders' => __('Orders'),
            'invoices' => __('Invoices'),
            'shipments' => __('Shipments'),
            'creditmemos' => __('Credit Memos'),
            'products' => __('Products'),
            'customers' => __('Customers'),
            'categories' => __('Categories'),
            'pages' => __('CMS Pages'),
            'blocks' => __('CMS Blocks'),
            'returns' => __('Returns (RMA)'),
            'companies' => __('B2B Companies'),
            default => '',
        };
    }

    /**
     * Resolve optional module permissions before checking access to a provider.
     *
     * @param string $type
     * @param string $acl
     */
    private function allowsType(string $type, string $acl): bool
    {
        if (isset(Definitions::OPTIONAL[$type])) {
            [$module, $controller] = Definitions::OPTIONAL[$type];
            // Native Commerce RMA uses its destination ACL; company lookup remains full-access only.
            if (!$this->modules->isEnabled($module) ||
                ($module === 'Magento_Company' && !$this->auth->isAllowed('Magento_Backend::all'))
            ) {
                return false;
            }
            try {
                if (!class_exists($controller) || !defined($controller . '::ADMIN_RESOURCE')) {
                    return false;
                }
                $acl = constant($controller . '::ADMIN_RESOURCE');
                if (!is_string($acl) || !str_starts_with($acl, $module . '::')) {
                    return false;
                }
            } catch (\Throwable $e) {
                return false;
            }
        }
        return $this->allowsDestination($acl);
    }

    /**
     * Check the launcher, provider, and role permissions for direct entity lookup.
     *
     * @param string $acl
     */
    public function allows(string $acl): bool
    {
        return $this->canSearch() && $this->allowsDestination($acl);
    }

    /**
     * Apply global gates even when callers request one provider directly.
     */
    private function canSearch(): bool
    {
        return $this->config->isSetFlag('js_launcher_advanced/options/enabled') &&
            $this->auth->isAllowed('Webficial_LauncherAdvanced::use') &&
            $this->config->isSetFlag('js_launcher_advanced/options/entity_search_enabled') &&
            ($this->auth->isAllowed('Magento_Backend::all') ||
                $this->config->isSetFlag('js_launcher_advanced/options/allow_restricted_roles')) &&
            $this->auth->isAllowed('Webficial_LauncherAdvanced::entity_search') &&
            (!$this->modules->isEnabled('Magento_AdminGws') || $this->auth->isAllowed('Magento_Backend::all'));
    }

    /**
     * Check the resolved destination ACL; versioned reads use native collections.
     *
     * @param string $acl
     */
    private function allowsDestination(string $acl): bool
    {
        return $this->auth->isAllowed($acl);
    }
}
