<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\Preferences;

use Magento\Framework\App\Config\ScopeConfigInterface;

class Settings
{
    public const MAX_FAVORITES = 50;
    public const MAX_RECENT = 20;

    /**
     * Initialize installation-wide settings.
     *
     * @param ScopeConfigInterface $config
     */
    public function __construct(private ScopeConfigInterface $config)
    {
    }

    /**
     * Return bounded, installation-wide preference settings.
     */
    public function options(): array
    {
        $prefix = 'js_launcher_advanced/preferences/';
        return [
            'favorites' => (string) ($this->config->getValue($prefix . 'favorites') ?? '1') === '1',
            'recent' => (string) ($this->config->getValue($prefix . 'recent') ?? '1') === '1',
            'visibleFavorites' => max(1, min(50, (int) ($this->config->getValue($prefix . 'visible_favorites') ?? 5))),
            'visibleRecent' => max(1, min(20, (int) ($this->config->getValue($prefix . 'visible_recent') ?? 5))),
            'retention' => max(1, min(365, (int) ($this->config->getValue($prefix . 'retention') ?? 30))),
            'recentFirst' => (string) $this->config->getValue($prefix . 'recent_first') === '1',
        ];
    }
}
