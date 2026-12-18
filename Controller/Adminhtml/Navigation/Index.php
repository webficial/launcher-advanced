<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Controller\Adminhtml\Navigation;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Webficial\LauncherAdvanced\Model\Navigation;
use Webficial\LauncherAdvanced\Model\Settings;
use Psr\Log\LoggerInterface;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Webficial_LauncherAdvanced::use';

    /**
     * Initialize the Admin action.
     *
     * @param Action\Context $context
     * @param JsonFactory $json
     * @param Settings $settings
     * @param Navigation $navigation
     * @param LoggerInterface $logger
     */
    public function __construct(
        Action\Context $context,
        private JsonFactory $json,
        private Settings $settings,
        private Navigation $navigation,
        private LoggerInterface $logger,
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritdoc
     */
    public function execute(): Json
    {
        $result = $this->json->create();
        $result->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        if (!$this->settings->enabled()) {
            return $result->setHttpResponseCode(403)->setData(['items' => []]);
        }
        try {
            return $result->setData(['items' => $this->navigation->getItems()]);
        } catch (\Throwable $e) {
            $this->logger->error('Launcher navigation failed', ['exception_type' => get_class($e)]);
            return $result->setHttpResponseCode(500)->setData(['items' => []]);
        }
    }
}
