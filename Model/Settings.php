<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;

class Settings
{
    /**
     * Initialize the launcher configuration.
     *
     * @param ScopeConfigInterface $config
     * @param AuthorizationInterface $auth
     */
    public function __construct(private ScopeConfigInterface $config, private AuthorizationInterface $auth)
    {
    }

    /**
     * Check the feature flag and the current administrator’s launcher permission.
     */
    public function enabled(): bool
    {
        return $this->config->isSetFlag('js_launcher_advanced/options/enabled') &&
            $this->auth->isAllowed('Webficial_LauncherAdvanced::use');
    }

    /**
     * Resolve the configured placement, with a header fallback for invalid values.
     */
    public function placement(): string
    {
        $value = (string) $this->config->getValue('js_launcher_advanced/options/button_placement');
        return in_array($value, ['header', 'hidden'], true) ? $value : 'header';
    }

    /**
     * Format the configured modifier and key for display.
     */
    public function shortcutLabel(): string
    {
        $shortcut = $this->shortcut();
        return ['ctrlKey' => 'Ctrl', 'altKey' => 'Alt', 'metaKey' => 'Command'][$shortcut['modifier']] .
            '+' .
            strtoupper($shortcut['key']);
    }

    /**
     * Resolve the stored key codes to a supported browser shortcut.
     */
    public function shortcut(): array
    {
        $modifier = (int) $this->config->getValue('js_launcher_advanced/options/shortcut_code_first');
        $key = (int) $this->config->getValue('js_launcher_advanced/options/shortcut_code_second');
        return [
            'modifier' => [17 => 'ctrlKey', 18 => 'altKey', 91 => 'metaKey'][$modifier] ?? 'ctrlKey',
            'key' => $key >= 65 && $key <= 90 ? 'abcdefghijklmnopqrstuvwxyz'[$key - 65] : 'm',
        ];
    }
}
