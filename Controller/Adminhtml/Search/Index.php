<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Controller\Adminhtml\Search;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Webficial\LauncherAdvanced\Model\Settings;
use Webficial\LauncherAdvanced\Model\Search\Service;
use Psr\Log\LoggerInterface;

class Index extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Webficial_LauncherAdvanced::entity_search';
    /**
     * Initialize the Admin action.
     *
     * @param Action\Context $context
     * @param JsonFactory $json
     * @param Settings $settings
     * @param Service $search
     * @param LoggerInterface $logger
     */
    public function __construct(
        Action\Context $context,
        private JsonFactory $json,
        private Settings $settings,
        private Service $search,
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
        $query = $this->getRequest()->getPostValue('query');
        $type = $this->getRequest()->getPostValue('type', 'all');
        if (!is_string($query) ||
            !is_string($type) ||
            strlen($query) > Service::MAX_QUERY_BYTES ||
            preg_match('//u', $query) !== 1
        ) {
            return $result->setHttpResponseCode(400)->setData(['items' => []]);
        }
        try {
            $allowed = $this->search->types();
            if (!$allowed ||
                ($type !== 'all' && !isset($allowed[$type]) && !isset($this->search->groups($allowed)[$type]))
            ) {
                return $result->setHttpResponseCode(403)->setData(['items' => []]);
            }
            return $result->setData($this->search->search($query, $type));
        } catch (\Throwable $e) {
            // Avoid recording query values or SQL containing customer information.
            $this->logger->warning('Advanced Launcher search failed: ' . get_class($e));
            return $result->setHttpResponseCode(503)->setData(['items' => []]);
        }
    }
}
