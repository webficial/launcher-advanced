<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Controller\Adminhtml\Preferences;

use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Webficial\LauncherAdvanced\Model\Preferences\PreferenceException;
use Psr\Log\LoggerInterface;
use Webficial\LauncherAdvanced\Model\Settings;
use Webficial\LauncherAdvanced\Model\Preferences\Destination;
use Webficial\LauncherAdvanced\Model\Preferences\Repository;

class Index extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Webficial_LauncherAdvanced::use';

    /**
     * Initialize the preferences action.
     *
     * @param Action\Context $context
     * @param JsonFactory $json
     * @param Settings $settings
     * @param Session $session
     * @param Validator $formKey
     * @param Destination $destination
     * @param Repository $repository
     * @param LoggerInterface $logger
     */
    public function __construct(
        Action\Context $context,
        private JsonFactory $json,
        private Settings $settings,
        private Session $session,
        private Validator $formKey,
        private Destination $destination,
        private Repository $repository,
        private LoggerInterface $logger,
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritdoc
     */
    public function execute(): Json
    {
        $request = $this->getRequest();
        $result = $this->json->create();
        $result->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        $userId = (int) $this->session->getUser()?->getId();
        if (!$request instanceof Http || !$userId || !$this->settings->enabled() ||
            !$this->formKey->validate($request)
        ) {
            return $result->setHttpResponseCode(403)->setData(['error' => true]);
        }
        $action = $request->getPostValue('operation', 'list');
        $type = $request->getPostValue('item_type', '');
        $key = $request->getPostValue('reference_key', '');
        if (!is_string($action) || !is_string($type) || !is_string($key) ||
            !in_array($action, ['list', 'open', 'pin', 'unpin', 'remove', 'clear', 'up', 'down'], true) ||
            (!in_array($action, ['list', 'clear'], true) && !$this->destination->valid($type, $key))
        ) {
            return $result->setHttpResponseCode(400)->setData(['error' => true]);
        }
        try {
            $data = $action === 'list' ? $this->repository->listing($userId)
                : $this->repository->change($userId, $action, $type, $key);
            if (!in_array($action, ['list', 'open'], true)) {
                $data = $this->repository->listing($userId);
            }
            return $result->setData($data);
        } catch (PreferenceException $e) {
            return $result->setHttpResponseCode(400)->setData(['message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->logger->warning('Launcher preferences failed: ' . get_class($e));
            return $result->setHttpResponseCode(503)->setData(['error' => true]);
        }
    }
}
