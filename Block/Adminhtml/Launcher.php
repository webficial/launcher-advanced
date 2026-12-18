<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Webficial\LauncherAdvanced\Model\Settings;
use Webficial\LauncherAdvanced\Model\Search\Access;
use Webficial\LauncherAdvanced\Model\Search\Definitions;
use Magento\Framework\Serialize\Serializer\Json;
use Webficial\LauncherAdvanced\Model\Preferences\Settings as PreferenceSettings;

class Launcher extends Template
{
    /**
     * Initialize the launcher block.
     *
     * @param Context $context
     * @param Settings $settings
     * @param Json $json
     * @param Access $search
     * @param PreferenceSettings $preferences
     * @param array $data
     */
    public function __construct(
        Context $context,
        private Settings $settings,
        private Json $json,
        private Access $search,
        private PreferenceSettings $preferences,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Check whether the launcher can render for the current administrator.
     */
    public function isEnabled(): bool
    {
        return $this->settings->enabled();
    }

    /**
     * Check whether the launcher button belongs in the Admin header.
     */
    public function showTrigger(): bool
    {
        return $this->isEnabled() && $this->settings->placement() === 'header';
    }

    /**
     * Return the keyboard shortcut as a display label.
     */
    public function getShortcutLabel(): string
    {
        return $this->settings->shortcutLabel();
    }

    /**
     * Serialize the initialization options for the Admin launcher.
     */
    public function getInitJson(): string
    {
        $types = $this->search->types();
        return $this->json->serialize([
            'Webficial_LauncherAdvanced/js/launcher' => [
                'preferencesUrl' => $this->getUrl('jslauncheradvanced/preferences/index'),
                'preferences' => $this->preferences->options(),
                'navigationUrl' => $this->getUrl('jslauncheradvanced/navigation/index'),
                'shortcut' => $this->settings->shortcut(),
                'entityUrl' => $types ? $this->getUrl('jslauncheradvanced/search/index') : '',
                'types' => $types,
                'groups' => $this->search->groups($types),
                'groupMap' => Definitions::GROUPS,
                'automatic' => $this->search->automatic(),
                'delay' => $this->search->delay(),
                'minimum' => $this->search->minimum(),
            ],
        ]);
    }
}
