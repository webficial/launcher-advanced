<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Plugin;

use Magento\Framework\Module\Manager;
use Magento\Framework\Mview\Config;

/**
 * Commerce EAV tables use row_id. Reuse native staging subscriptions if the
 * installed edition defines them; never attach an invalid entity_id trigger.
 */
class StagingSubscriptions
{
    private const VIEWS = [
        'webficial_launcher_products' => 'catalog_product_entity_varchar',
        'webficial_launcher_categories' => 'catalog_category_entity_varchar',
    ];

    public function __construct(private Manager $modules)
    {
    }

    public function afterGetViews(Config $subject, array $views): array
    {
        if (!$this->modules->isEnabled('Magento_Staging')) {
            return $views;
        }
        foreach (self::VIEWS as $id => $table) {
            if (!isset($views[$id]['subscriptions'][$table])) {
                continue;
            }
            // Read the installed native configuration, not a hard-coded Commerce implementation.
            $native = null;
            foreach ($views as $nativeId => $view) {
                if (!str_starts_with($nativeId, 'catalog')) {
                    continue;
                }
                $subscription = $view['subscriptions'][$table] ?? [];
                if (($subscription['column'] ?? '') === 'entity_id' &&
                    str_starts_with((string) ($subscription['subscription_model'] ?? ''), 'Magento\\CatalogStaging\\')
                ) {
                    $native = $subscription;
                    break;
                }
            }
            if ($native) {
                $views[$id]['subscriptions'][$table] = $native;
            } else {
                // Base entity changes are still tracked. The bounded Commerce reconciliation
                // job covers attribute changes and campaign activation without this subscription.
                unset($views[$id]['subscriptions'][$table]);
            }
        }
        return $views;
    }

    /** Both subscription creation and linked-view trigger rebuilding use this configuration. */
    public function afterGetView(Config $subject, $view, string $viewId)
    {
        if (!$this->modules->isEnabled('Magento_Staging') || !isset(self::VIEWS[$viewId])) {
            return $view;
        }
        return $subject->getViews()[$viewId] ?? $view;
    }
}
