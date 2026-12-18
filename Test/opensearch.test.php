<?php
declare(strict_types=1);

use Webficial\LauncherAdvanced\Model\OpenSearch\IndexManager;
use Webficial\LauncherAdvanced\Model\OpenSearch\Mapping;
use Webficial\LauncherAdvanced\Model\OpenSearch\Provider;
use Webficial\LauncherAdvanced\Model\OpenSearch\Settings;
use Webficial\LauncherAdvanced\Model\Search\Access;
use Webficial\LauncherAdvanced\Test\Fixture\AdminUrl;
use Webficial\LauncherAdvanced\Test\Fixture\Authorization;
use Webficial\LauncherAdvanced\Test\Fixture\DevCache;
use Webficial\LauncherAdvanced\Test\Fixture\DevConfig;
use Webficial\LauncherAdvanced\Test\Fixture\DevDatabase;
use Webficial\LauncherAdvanced\Test\Fixture\DevLock;
use Webficial\LauncherAdvanced\Test\Fixture\DevRegistry;
use Webficial\LauncherAdvanced\Test\Fixture\FakeDocuments;
use Webficial\LauncherAdvanced\Test\Fixture\FakeEngine;
use Webficial\LauncherAdvanced\Test\Fixture\FakeRawEngine;
use Webficial\LauncherAdvanced\Test\Fixture\FakeResolver;
use Webficial\LauncherAdvanced\Test\Fixture\Logger;
use Webficial\LauncherAdvanced\Test\Fixture\ModuleManager;
use Webficial\LauncherAdvanced\Test\Fixture\ResourceConnection;

require __DIR__ . '/indexed-lookup.test.php';
require __DIR__ . '/../Api/SearchEngineInterface.php';
foreach (['Settings', 'Documents', 'Mapping', 'IndexManager', 'Provider'] as $class) {
    require __DIR__ . '/../Model/OpenSearch/' . $class . '.php';
}

require __DIR__ . '/Fixture/DevConfig.php';
require __DIR__ . '/Fixture/DevRegistry.php';
require __DIR__ . '/Fixture/DevLock.php';
require __DIR__ . '/Fixture/DevCache.php';
require __DIR__ . '/Fixture/DevDatabase.php';

class_alias(DevRegistry::class, Magento\Framework\Indexer\IndexerRegistry::class);
class_alias(DevLock::class, Magento\Framework\Lock\LockManagerInterface::class);
class_alias(DevCache::class, Magento\Framework\App\CacheInterface::class);

require __DIR__ . '/Fixture/FakeDocuments.php';
require __DIR__ . '/Fixture/FakeEngine.php';

$prefix = 'js_launcher_advanced/';
$config = new DevConfig();
$config->values = [
    $prefix . 'options/enabled' => '1',
    $prefix . 'options/entity_search_enabled' => '1',
    $prefix . 'opensearch/namespace' => 'test-local',
    $prefix . 'opensearch/fallback' => '1',
];
$modules = new ModuleManager();
$settings = new Settings($config, $modules);
$engine = new FakeEngine();
$docs = new FakeDocuments();
$registry = new DevRegistry();
$lock = new DevLock();
$database = new DevDatabase();
$mapping = new Mapping();
$manager = new IndexManager($settings, $docs, $mapping, $engine, new ResourceConnection($database), $registry, $lock);
$manager->full('product-name');
check(!$engine->indexes && $docs->reads === 0, 'disabled index has no data reads or engine writes');
$config->values[$prefix . 'opensearch/enabled'] = '1';
$config->values[$prefix . 'opensearch/product_name'] = '1';
check(
    $settings->enabled('product-name') && !$settings->enabled('category-name'),
    'independent catalog enable switches'
);
$modules->enabled = ['Magento_Staging'];
check($settings->enabled('product-name') && $settings->versioned(), 'Commerce staging uses active-version catalog adapter');
$modules->enabled = [];
$alias = $settings->alias('product-name');
check($alias === 'webficial_launcher_test-local_products', 'namespaced alias');
for ($i = 1; $i <= 1100; $i++) {
    $docs->source[$i] = [
        'entity_id' => $i,
        'name' => 'Running Short ' . $i,
        'sku' => 'SKU-' . $i,
        'type_id' => 'simple',
    ];
}
$manager->full('product-name');
$active = $engine->targets($alias)[0];
check(count($engine->indexes[$active]) === 1100, 'keyset full rebuild publishes complete index');
$manager->partial('product-name', range(1, 1100));
check(count($engine->indexes[$active]) === 1100, 'multi-chunk incremental indexing never deletes another chunk');
unset($docs->source[10]);
$manager->partial('product-name', [10, 11, 12]);
check(
    !isset($engine->indexes[$active][10]) && isset($engine->indexes[$active][11]),
    'only missing source document deleted'
);
$engine->fail = true;
try {
    $manager->full('product-name');
    throw new LogicException('Expected bulk failure');
} catch (RuntimeException $e) {
    check(
        $engine->targets($alias) === [$active] && !$lock->locked,
        'failed full build preserves previous alias and releases lock'
    );
}
$engine->fail = false;
$manager->full('product-name');
check(
    $engine->targets($alias)[0] !== $active && isset($engine->indexes[$active]),
    'successful rebuild switches alias, retains previous generation'
);
$active = $engine->targets($alias)[0];
$cache = new DevCache();
$authorization = new Authorization();
$access = new Access($authorization, $modules, $config);
$provider = new Provider($settings, $engine, $docs, $mapping, $access, new AdminUrl(), $cache, new Logger(), $registry);
$source = $docs->source[11];
$engine->hits = [['_index' => $active, '_id' => '11', '_source' => $source]];
check(count($provider->find('product-name', 'Running')) === 1, 'live verified search hit');
$authorization->denied = ['Magento_Catalog::products'];
$n = count($engine->calls);
check(
    $provider->find('product-name', 'Running') === [] && count($engine->calls) === $n,
    'denied catalog ACL cannot query engine'
);
$authorization->denied = [];
$docs->source[11]['name'] = 'Renamed';
check($provider->find('product-name', 'Running') === [], 'stale name suppressed');
$engine->fail = true;
check(
    $provider->find('product-name', 'Running') === null && $provider->fallback(),
    'engine failure permits configured fallback'
);
$n = count($engine->calls);
check(
    $provider->find('product-name', 'Running') === null && count($engine->calls) === $n,
    'short circuit breaker suppresses repeated failing requests'
);
$engine->fail = false;
$cache->data = [];
$docs->source[11] = $source;
check(count($provider->find('product-name', 'Running')) === 1, 'catalog recovers after cooldown expiry');
unset($engine->aliases[$alias]);
try {
    $manager->partial('product-name', [11]);
    throw new LogicException('Accepted updates without an active generation');
} catch (RuntimeException $e) {
    check(
        !$lock->locked && str_contains($e->getMessage(), 'Build the launcher'),
        'missing alias stops partial updates and releases lock'
    );
}
$engine->aliases[$alias] = [$active];
$clauses = $mapping->query('product-name', 'running short', true)['query']['bool']['should'];
check(
    str_contains(json_encode($clauses), 'fuzziness') && str_contains(json_encode($clauses), 'name.prefix'),
    'prefix and fuzzy query fields'
);
check(
    !str_contains(json_encode($mapping->query('product-name', 'running short', false)), 'fuzziness'),
    'fuzziness can be disabled'
);
check(
    str_contains(json_encode($mapping->query('category-name', 'Men Shoes', true)), 'path_names'),
    'category paths searchable'
);
$config->values[$prefix . 'opensearch/category_name'] = '1';
$categoryAlias = $settings->alias('category-name');
$catIndex = $categoryAlias . '_v20261215010000_aabbccddeeff';
$engine->aliases[$categoryAlias] = [$catIndex];
$docs->source = [
    2 => ['entity_id' => 2, 'name' => 'Menswear', 'path' => '1/2', 'path_names' => 'Menswear'],
    3 => ['entity_id' => 3, 'name' => 'Shoes', 'path' => '1/2/3', 'path_names' => 'Menswear › Shoes'],
];
$docs->children = [2 => [3]];
$manager->partial('category-name', [2]);
check(
    $engine->indexes[$catIndex][3]['path_names'] === 'Menswear › Shoes',
    'parent category update refreshes descendant breadcrumb'
);

$cache->data = [];
$engine->hits = [];
$before = count($engine->calls);
$provider->findMany(['product-name', 'category-name'], 'Shoes');
check(
    count($engine->calls) === $before + 1 && count(end($engine->calls)[1]) === 2,
    'both allowed catalog types share one multi-search request'
);
$authorization->denied = ['Magento_Catalog::categories'];
$provider->findMany(['product-name', 'category-name'], 'Shoes');
check(end($engine->calls)[1] === [$alias], 'multi-search excludes denied category index');

// Exercise the real client wrapper without opening any network connection.
require __DIR__ . '/../Model/OpenSearch/Client.php';
require __DIR__ . '/Fixture/FakeRawEngine.php';
require __DIR__ . '/Fixture/FakeResolver.php';
class_alias(FakeResolver::class, Magento\AdvancedSearch\Model\Client\ClientResolver::class);
$raw = new FakeRawEngine();
$native = new \Webficial\LauncherAdvanced\Model\OpenSearch\Client(new FakeResolver($raw));
$receipt = ['_index' => $active, '_id' => '12'];
$raw->bulkResponse = ['items' => [
    ['index' => $receipt + ['status' => 201]],
    ['delete' => ['_index' => $active, '_id' => '10', 'status' => 404]],
]];
$native->bulk($active, [12 => ['entity_id' => 12]], [10]);
check(count($raw->lastRequest['body']) === 3, 'bulk creates one pair for upsert, one line for delete');
$raw->bulkResponse = ['items' => [['index' => $receipt + ['status' => 429, 'error' => ['type' => 'rejected']]]]];
try {
    $native->bulk($active, [12 => ['entity_id' => 12]], []);
    throw new LogicException('Expected rejection');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), '429'), 'individual bulk rejection surfaces for retry');
}
$raw->multiResponse = ['responses' => [
    ['hits' => ['hits' => [['_id' => '11']]]],
    ['error' => ['type' => 'index_not_found_exception']],
]];
$results = $native->searchMany([$alias => ['size' => 20], $categoryAlias => ['size' => 20]]);
check(
    $results[$alias][0]['_id'] === '11' && $results[$categoryAlias] === null,
    'multi-search preserves successful provider when another index fails'
);
check($raw->lastRequest['body'][0] === ['index' => $alias] &&
    $raw->lastRequest['body'][2] === ['index' => $categoryAlias], 'multi-search scope is explicit per alias');

$defaultConfig = file_get_contents(__DIR__ . '/../etc/config.xml');
check(preg_match(
    '~<opensearch>\s*<enabled>1</enabled>\s*<product_name>1</product_name>\s*<category_name>1</category_name>~',
    $defaultConfig
) === 1, 'fresh-install OpenSearch flags default on');
$schema = file_get_contents(__DIR__ . '/../etc/db_schema.xml');
check(!str_contains($schema, 'webficial_launcher_product_name') &&
    !str_contains($schema, 'webficial_launcher_category_name'), 'obsolete catalog lookup tables no longer declared');
check(
    str_contains($schema, 'webficial_launcher_order_email') && str_contains($schema, 'webficial_launcher_track'),
    'optional large-sales lookup tables preserved'
);

$raw->bulkResponse = ['items' => [['delete' => ['status' => 404]]]];
try {
    $native->bulk($active, [12 => ['entity_id' => 12]], []);
    throw new LogicException('Accepted a deletion in place of an upsert');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'Unexpected'), 'bulk operation mismatch refused');
}
$lock->locked = true;
try {
    $manager->partial('product-name', [11]);
    throw new LogicException('Concurrent writer was allowed');
} catch (RuntimeException $e) {
    check($lock->locked && str_contains($e->getMessage(), 'running'), 'contender cannot release owner lock');
}
$lock->locked = false;
$database->watermarks = [1, 3];
try {
    $manager->full('product-name');
    throw new LogicException('Published after losing changelog');
} catch (RuntimeException $e) {
    check(
        !$lock->locked && $engine->targets($alias) === [$active] && str_contains($e->getMessage(), 'Changelog'),
        'lost replay rows prevent publication and release the lock'
    );
}
$config->values[$prefix . 'opensearch/namespace'] = 'bad*';
try {
    $settings->alias('product-name');
    throw new LogicException('Accepted wildcard namespace');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'namespace'), 'wildcard namespace refused');
}

foreach ([['status' => 201], $receipt + ['status' => '201invalid']] as $invalid) {
    $raw->bulkResponse = ['items' => [['index' => $invalid]]];
    try {
        $native->bulk($active, [12 => ['entity_id' => 12]], []);
        throw new LogicException('Accepted a malformed receipt');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'Unexpected'), 'invalid bulk receipt rejected');
    }
}
$raw->multiResponse['responses'][1] = 'invalid';
$results = $native->searchMany([$alias => [], $categoryAlias => []]);
check(
    $results[$alias][0]['_id'] === '11' && $results[$categoryAlias] === null,
    'malformed sibling does not invalidate successful search'
);

// Verify the Commerce-only campaign reconciliation gate and cursor publication.
$config->values[$prefix . 'opensearch/namespace'] = 'test-local';
$docs->source = [];
for ($i = 1; $i <= 1100; $i++) {
    $docs->source[$i] = ['entity_id' => $i, 'name' => 'Product ' . $i, 'sku' => 'SKU-' . $i];
}
$database->state = ['cursor_id' => 0, 'ready' => 0];
$database->writes = [];
$modules->enabled = [];
$before = $docs->reads;
$manager->reconcileVersioned('product-name');
check($docs->reads === $before && !$database->writes, 'Open Source never runs Commerce reconciliation');
$modules->enabled = ['Magento_Staging'];
$manager->reconcileVersioned('product-name');
check($docs->reads === $before + 1 && end($database->writes)[2]['cursor_id'] === 500 &&
    end($database->writes)[2]['type'] === 'stage-products', 'Commerce reconciles bounded batch and commits cursor');
$database->state = end($database->writes)[2];
$engine->fail = true;
$before = count($database->writes);
try {
    $manager->reconcileVersioned('product-name');
    throw new LogicException('Expected reconciliation failure');
} catch (RuntimeException $e) {
    check(count($database->writes) === $before && !$lock->locked, 'failed reconciliation never commits a cursor');
}
$engine->fail = false;
$manager->reconcileVersioned('product-name');
$database->state = end($database->writes)[2];
$manager->reconcileVersioned('product-name');
check(end($database->writes)[2]['cursor_id'] === 0 &&
    end($database->writes)[2]['ready'] === 1, 'completed reconciliation wraps cursor for future campaign changes');
$config->values[$prefix . 'opensearch/product_name'] = '0';
$before = $docs->reads;
$manager->reconcileVersioned('product-name');
check($docs->reads === $before, 'disabled Commerce provider causes no data reads');
$config->values[$prefix . 'opensearch/product_name'] = '1';
$config->values[$prefix . 'opensearch/namespace'] = '';
$manager->full('product-name');
$manager->reconcileVersioned('product-name');
check($docs->reads === $before, 'unconfigured indexer can safely be invoked by Magento without reading data');
