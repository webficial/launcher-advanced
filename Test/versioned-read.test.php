<?php
declare(strict_types=1);

use Webficial\LauncherAdvanced\Model\Search\VersionedRead;
use Webficial\LauncherAdvanced\Plugin\StagingSubscriptions;
use Webficial\LauncherAdvanced\Test\Fixture\AdminUrl;
use Webficial\LauncherAdvanced\Test\Fixture\ModuleManager;
use Webficial\LauncherAdvanced\Test\Fixture\ResourceConnection;
use Webficial\LauncherAdvanced\Test\Fixture\RecordingDatabase;

if (PHP_SAPI !== 'cli') {
    return;
}
require __DIR__ . '/indexed-lookup.test.php';
require __DIR__ . '/../Model/Search/VersionedRead.php';
require __DIR__ . '/../Plugin/StagingSubscriptions.php';

// Test only the arguments passed to the native Magento collections, not internals of Adobe Commerce.
class VersionedItem
{
    public function __construct(private array $data)
    {
    }

    public function getData($key)
    {
        return $this->data[$key] ?? null;
    }
}

class VersionedCollection
{
    public array $where = [];
    public array $attributes = [];
    public array $filters = [];
    public int $pageSize = 0;
    public int $storeId = -1;

    public function __construct(private array $rows)
    {
    }

    public function setStoreId($value)
    {
        $this->storeId = $value;
    }

    public function addAttributeToSelect($name)
    {
        $this->attributes[] = $name;
    }

    public function addAttributeToFilter($field, $value)
    {
        $this->filters[$field] = $value;
    }

    public function getSelect()
    {
        return $this;
    }

    public function where($sql, $bind)
    {
        $this->where[] = [$sql, $bind];
        return $this;
    }

    public function setPageSize($size)
    {
        $this->pageSize = $size;
    }

    public function getItems()
    {
        return array_map(static fn(array $row) => new VersionedItem($row), $this->rows);
    }
}

class VersionedFactory
{
    public VersionedCollection $last;

    public function __construct(public array $rows = [])
    {
    }

    public function create()
    {
        return $this->last = new VersionedCollection($this->rows);
    }
}

class NativeViewConfig
{
    public function __construct(private array $views)
    {
    }

    public function getViews()
    {
        return $this->views;
    }
}

foreach ([
    Magento\Catalog\Model\ResourceModel\Product\CollectionFactory::class,
    Magento\Catalog\Model\ResourceModel\Category\CollectionFactory::class,
    Magento\Cms\Model\ResourceModel\Page\CollectionFactory::class,
    Magento\Cms\Model\ResourceModel\Block\CollectionFactory::class,
] as $factory) {
    class_alias(VersionedFactory::class, $factory);
}
class_alias(NativeViewConfig::class, Magento\Framework\Mview\Config::class);

$db = new RecordingDatabase();
$db->indexes['prefix_catalog_product_entity'] = [
    $idx('PRODUCT_ENTITY_ID', ['entity_id', 'created_in'], 'unique'),
    $idx('PRODUCT_SKU', ['sku']),
];
$db->indexes['prefix_catalog_category_entity'] = [
    $idx('CATEGORY_ENTITY_ID', ['entity_id', 'created_in'], 'unique'),
    $idx('CATEGORY_PATH', ['path']),
];
$db->indexes['prefix_cms_page'] = [
    $idx('PAGE_ID', ['page_id', 'created_in']),
    $idx('PAGE_IDENTIFIER', ['identifier']),
    $idx('CMS_TEXT', ['title', 'identifier', 'content'], 'fulltext', 'FULLTEXT'),
];
$products = new VersionedFactory([
    ['entity_id' => 25, 'row_id' => 101, 'name' => 'Running Short', 'sku' => 'RUN-25', 'type_id' => 'simple'],
]);
$categories = new VersionedFactory([
    ['entity_id' => 32, 'row_id' => 103, 'name' => 'Shoes', 'path' => '1/2/32'],
]);
$pages = new VersionedFactory([
    ['page_id' => 15, 'row_id' => 121, 'title' => 'Shipping Policy', 'identifier' => 'shipping'],
]);
$blocks = new VersionedFactory();
$modules = new ModuleManager(['Magento_Staging']);
$read = new VersionedRead($modules, new ResourceConnection($db), new AdminUrl(), $products, $categories, $pages, $blocks);
check($read->enabled() && $read->supports('sku') && $read->supports('page-title') &&
    !$read->supports('order'), 'only native versioned providers use active catalog/CMS reads');
$db->candidateIds = ['25', '32'];
check($read->catalogIds('product-name', 12, 1000) === [25, 32] &&
    str_contains(end($db->calls)[0], 'SELECT DISTINCT entity_id') &&
    str_ends_with(end($db->calls)[0], 'LIMIT 501'), 'logical ID keyset bounded even with multiple version rows');
$result = $read->catalogRows('product-name', ['25']);
check($result[0]['entity_id'] === 25 && !isset($result[0]['row_id']) &&
    $products->last->filters === ['entity_id' => ['in' => [25]]] &&
    $products->last->pageSize === 1 && $products->last->storeId === 0,
    'catalog documents use native default-scope collection and stable entity ID');
check($products->last->where[0][0] === 'e.created_in <= ?' &&
    $products->last->where[1][0] === 'e.updated_in > ?' &&
    abs($products->last->where[0][1] - time()) < 10,
    'live interval explicitly requested in native product collection');
$result = $read->find('sku', 'RUN%_', true, 5);
check($result[0]['url'] === 'catalog/product/edit/id=25' &&
    end($products->last->where) === ["e.sku LIKE ? ESCAPE '!'", 'RUN!%!_%'],
    'versioned SKU lookup escapes prefix and navigates to business ID');
unset($db->indexes['prefix_catalog_product_entity'][1]);
check($read->find('sku', 'RUN', true, 5) === null, 'missing leading SKU index refuses lookup');
$result = $read->find('page-title', 'Shipping Policy', true, 10);
check($result[0]['entityId'] === 15 && $pages->last->where[0][0] === 'main_table.created_in <= ?' &&
    end($pages->last->where)[1] === '+Shipping* +Policy*', 'CMS uses live interval and bounded native fulltext terms');
$result = $read->saved('category', ['32']);
check($result[0]['entityId'] === 32 && $result[0]['label'] === 'Shoes' &&
    $result[0]['url'] === 'catalog/category/edit/id=32', 'saved category resolves stable active destination');
$modules->enabled = [];
check(!$read->enabled() && !$read->supports('sku'), 'Open Source keeps original non-versioned reads');

$base = ['name' => 'catalog_product_entity', 'column' => 'entity_id'];
$varchar = ['name' => 'catalog_product_entity_varchar', 'column' => 'entity_id'];
$subscriptions = [
    'webficial_launcher_products' => ['subscriptions' => [
        $base['name'] => $base, $varchar['name'] => $varchar,
    ]],
    'catalog_product_price' => ['subscriptions' => [
        $varchar['name'] => $varchar + ['subscription_model' => 'Magento\\CatalogStaging\\Model\\Mview\\Subscription'],
    ]],
];
$config = new NativeViewConfig($subscriptions);
$plugin = new StagingSubscriptions($modules);
check($plugin->afterGetViews($config, $subscriptions) === $subscriptions, 'Open Source subscription configuration unchanged');
$modules->enabled = ['Magento_Staging'];
$views = $plugin->afterGetViews($config, $subscriptions);
check($views['webficial_launcher_products']['subscriptions'][$varchar['name']] ===
    $subscriptions['catalog_product_price']['subscriptions'][$varchar['name']] &&
    $views['catalog_product_price'] === $subscriptions['catalog_product_price'],
    'compatible native staging subscription reused without modifying core view');
unset($subscriptions['catalog_product_price']);
$config = new NativeViewConfig($subscriptions);
$views = $plugin->afterGetViews($config, $subscriptions);
check($views['webficial_launcher_products']['subscriptions'] === [$base['name'] => $base],
    'safe fallback omits incompatible attribute subscription and keeps base table');
