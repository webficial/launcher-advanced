<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\OpenSearch;

use Magento\Framework\Indexer\ActionInterface;
use Magento\Framework\Mview\ActionInterface as MviewActionInterface;

/** Native scheduled indexer; no network calls are added to product save or checkout. */
abstract class Indexer implements ActionInterface, MviewActionInterface
{
    /**
     * Initialize the native indexer adapter.
     *
     * @param IndexManager $manager
     * @param string $type
     */
    public function __construct(private IndexManager $manager, private string $type)
    {
    }

    /**
     * @inheritdoc
     */
    public function executeFull(): void
    {
        $this->manager->full($this->type);
    }

    /**
     * @inheritdoc
     */
    public function executeList(array $ids): void
    {
        $this->manager->partial($this->type, $ids);
    }

    /**
     * @inheritdoc
     */
    public function executeRow($id): void
    {
        $this->manager->partial($this->type, [$id]);
    }

    /**
     * @inheritdoc
     */
    public function execute($ids): void
    {
        $this->manager->partial($this->type, $ids);
    }
}
