<?php
namespace Webficial\LauncherAdvanced\Model\Config\Source;

class EntityMode implements \Magento\Framework\Data\OptionSourceInterface
{
    /**
     * @inheritdoc
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'auto', 'label' => __('Automatic')],
            ['value' => 'demand', 'label' => __('On demand')],
            ['value' => 'off', 'label' => __('Disabled')],
        ];
    }
}
