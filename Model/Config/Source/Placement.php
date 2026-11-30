<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

class Placement implements OptionSourceInterface
{
    /**
     * @inheritdoc
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'header', 'label' => __('Admin Header')],
            ['value' => 'hidden', 'label' => __('Keyboard Shortcut Only')],
        ];
    }
}
