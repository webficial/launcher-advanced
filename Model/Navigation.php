<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model;

use Magento\Backend\Model\Menu;
use Magento\Backend\Model\Menu\Config;
use Magento\Backend\Model\Menu\Filter\IteratorFactory;
use Magento\Backend\Model\UrlInterface;
use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\Structure\Element\Field;
use Magento\Config\Model\Config\Structure\Element\Group;
use Magento\Config\Model\Config\Structure\Element\Tab;
use Magento\Config\Model\Config\Structure\Element\Section;

class Navigation
{
    /**
     * Initialize the navigation service.
     *
     * @param Config $menu
     * @param IteratorFactory $iterator
     * @param UrlInterface $url
     * @param Structure $structure
     */
    public function __construct(
        private Config $menu,
        private IteratorFactory $iterator,
        private UrlInterface $url,
        private Structure $structure,
    ) {
    }

    /**
     * Build session-specific navigation results for allowed menu and configuration entries.
     */
    public function getItems(): array
    {
        $items = [];
        $this->walkMenu($this->menu->getMenu(), [], $items);
        foreach ($this->structure->getTabs() as $tab) {
            if (!$tab instanceof Tab) {
                continue;
            }
            $tabLabel = (string) $tab->getLabel();
            foreach ($tab->getChildren() as $section) {
                if (!$section instanceof Section || !$section->isVisible() || !$section->isAllowed()) {
                    continue;
                }
                $sectionId = (string) $section->getId();
                $label = (string) $section->getLabel();
                $url = $this->url->getUrl('adminhtml/system_config/edit', ['section' => $sectionId]);
                $parents = [(string) __('Configuration'), $tabLabel];
                $items[] = $this->item('config:' . $sectionId, 'config', $label, $parents, $url, $sectionId);
                // Magento structure iterators reuse flyweights. Copy scalar data before recursion.
                $this->walkConfig($section->getChildren(), $sectionId, [...$parents, $label], $url, $items);
            }
        }
        return $items;
    }

    /**
     * Collect visible, permitted menu items and their ancestor labels.
     *
     * @param Menu $menu
     * @param array $parents
     * @param array $items
     */
    private function walkMenu(Menu $menu, array $parents, array &$items): void
    {
        foreach ($this->iterator->create(['iterator' => $menu->getIterator()]) as $node) {
            $label = (string) __($node->getTitle());
            $action = (string) $node->getAction();
            if ($action !== '' && $action !== '#') {
                // Native URL builder generates current-session keys; no cached placeholders.
                $items[] = $this->item(
                    'menu:' . $node->getId(),
                    'menu',
                    $label,
                    $parents,
                    $this->url->getUrl($action),
                    (string) $node->getId(),
                );
            }
            if ($node->hasChildren()) {
                $this->walkMenu($node->getChildren(), [...$parents, $label], $items);
            }
        }
    }

    /**
     * Collect visible configuration groups and fields within an allowed section.
     *
     * @param iterable $children
     * @param string $parentPath
     * @param array $parents
     * @param string $url
     * @param array $items
     */
    private function walkConfig(
        iterable $children,
        string $parentPath,
        array $parents,
        string $url,
        array &$items,
    ): void {
        // Snapshot each level: nested groups can share the same Magento iterator/flyweight.
        $nodes = [];
        foreach ($children as $node) {
            if ($node->isVisible()) {
                $nodes[] = [
                    'id' => (string) $node->getId(),
                    'label' => (string) $node->getLabel(),
                    'group' => $node instanceof Group,
                    'config_path' => $node instanceof Field ? (string) $node->getConfigPath() : '',
                ];
            }
        }
        foreach ($nodes as $node) {
            $path = $parentPath . '/' . $node['id'];
            $target = str_replace('/', '_', $path);
            // Section remains the fallback for custom frontend models without standard DOM IDs.
            $item = $this->item(
                'config:' . $path,
                'config',
                $node['label'],
                $parents,
                $url . '#js-launcher-' . rawurlencode($target),
                $path,
            );
            // A field can store its value under a different path from its Admin form location.
            $item['configPath'] = $node['config_path'] !== '' ? $node['config_path'] : $path;
            $item['structurePath'] = $path;
            $items[] = $item;
            if ($node['group']) {
                $group = $this->structure->getElement($path);
                if ($group instanceof Group) {
                    $this->walkConfig($group->getChildren(), $path, [...$parents, $node['label']], $url, $items);
                }
            }
        }
    }

    /**
     * Build a navigation result for the palette.
     *
     * @param string $id
     * @param string $type
     * @param string $label
     * @param array $parents
     * @param string $url
     * @param string $keywords
     */
    private function item(string $id, string $type, string $label, array $parents, string $url, string $keywords): array
    {
        return [
            'id' => $id,
            'type' => $type,
            'label' => $label,
            'subtitle' => implode(' › ', $parents),
            'url' => $url,
            'keywords' => $keywords,
        ];
    }
}
