<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\OpenSearch;

class CategoryIndexer extends Indexer
{
    /**
     * Initialize scheduled category updates.
     *
     * @param IndexManager $manager
     */
    public function __construct(IndexManager $manager)
    {
        parent::__construct($manager, 'category-name');
    }
}
