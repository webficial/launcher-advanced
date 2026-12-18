<?php
declare(strict_types=1);

use Webficial\LauncherAdvanced\Model\Index\LookupIndex;
use Webficial\LauncherAdvanced\Model\Search\Access;
use Webficial\LauncherAdvanced\Model\Search\IndexedLookup;
use Webficial\LauncherAdvanced\Model\Search\Service;
use Webficial\LauncherAdvanced\Model\Search\TextLookup;
use Webficial\LauncherAdvanced\Test\Fixture\ResourceConnection;
use Webficial\LauncherAdvanced\Test\Fixture\ModuleManager;
use Webficial\LauncherAdvanced\Test\Fixture\EavConfig;
use Webficial\LauncherAdvanced\Test\Fixture\RmaEdit;
use Webficial\LauncherAdvanced\Test\Fixture\CompanyEdit;
use Webficial\LauncherAdvanced\Test\Fixture\RecordingDatabase;
use Webficial\LauncherAdvanced\Test\Fixture\AdminUrl;
use Webficial\LauncherAdvanced\Test\Fixture\Authorization;
use Webficial\LauncherAdvanced\Test\Fixture\ScopeConfig;
use Webficial\LauncherAdvanced\Test\Fixture\Logger;

// Run this harness in a separate PHP process without bootstrapping Magento.
if (PHP_SAPI !== 'cli') {
    return;
}

// Alias the isolated doubles to the dependencies used by the search code.
$fixtures = [
    ResourceConnection::class => \Magento\Framework\App\ResourceConnection::class,
    ModuleManager::class => \Magento\Framework\Module\Manager::class,
    AdminUrl::class => \Magento\Backend\Model\UrlInterface::class,
    Authorization::class => \Magento\Framework\AuthorizationInterface::class,
    ScopeConfig::class => \Magento\Framework\App\Config\ScopeConfigInterface::class,
    EavConfig::class => \Magento\Eav\Model\Config::class,
    RmaEdit::class => \Magento\Rma\Controller\Adminhtml\Rma\Edit::class,
    CompanyEdit::class => \Magento\Company\Controller\Adminhtml\Index\Edit::class,
    Logger::class => \Psr\Log\LoggerInterface::class,
    RecordingDatabase::class => null,
];
foreach ($fixtures as $fixture => $alias) {
    $className = substr($fixture, strrpos($fixture, '\\') + 1);
    require __DIR__ . '/Fixture/' . $className . '.php';
    if ($alias !== null) {
        class_alias($fixture, $alias);
    }
}

function __($message, ...$args)
{
    foreach ($args as $i => $v) {
        $message = str_replace('%' . ($i + 1), (string) $v, $message);
    }
    return $message;
}
function check($ok, $label)
{
    if (!$ok) {
        throw new \RuntimeException('FAIL: ' . $label);
    }
    fwrite(STDOUT, 'PASS: ' . $label . PHP_EOL);
}
require __DIR__ . '/../Model/Index/LookupIndex.php';
foreach (['Definitions', 'IndexedLookup', 'TextLookup', 'Access', 'Service'] as $file) {
    require __DIR__ . '/../Model/Search/' . $file . '.php';
}

$db = new RecordingDatabase();
$resource = new ResourceConnection($db);
$url = new AdminUrl();
$lookup = new IndexedLookup($resource, $url, new LookupIndex($resource, new ScopeConfig()));
$idx = fn($name, $columns, $type = 'index', $method = 'BTREE') => [
    'KEY_NAME' => $name,
    'COLUMNS_LIST' => $columns,
    'INDEX_TYPE' => $type,
    'INDEX_METHOD' => $method,
];
$db->indexes['prefix_sales_order'] = [$idx('ORDER_NO', ['increment_id', 'store_id'], 'unique')];
$db->rows = [['entity_id' => 12, 'increment_id' => '000012', 'store_id' => 1, 'status' => 'processing']];
$items = $lookup->find('order', '000012', false, 5);
check(
    $items[0]['label'] === '000012' && $items[0]['url'] === 'sales/order/view/order_id=12',
    'exact identifier and correct route',
);
check(
    str_contains($db->calls[0][0], 'FORCE INDEX (`ORDER_NO`)') && $db->calls[0][1] === ['000012'],
    'index guard, bound string and leading zeros',
);
$lookup->find('order', 'A%_!', true, 100);
check(
    $db->calls[1][1] === ['A!%!_!!%'] && str_ends_with($db->calls[1][0], 'LIMIT 20'),
    'literal wildcard escaping and hard result cap',
);
$db->indexes['prefix_sales_shipment_track'] = [$idx('WRONG', ['parent_id', 'track_number'])];
$before = count($db->calls);
check(
    $lookup->find('track', 'ABC123', false, 5) === null && count($db->calls) === $before,
    'unindexed tracking lookup refused without data query',
);
check($lookup->find('product-id', '12 OR 1=1', false, 5) === [], 'invalid numerical ID rejected');
$db->indexes['prefix_sales_invoice'] = [$idx('PARENT', ['order_id'])];
$db->rows = [['entity_id' => 44, 'increment_id' => 'INV44', 'store_id' => 1]];
$related = $lookup->find('invoice', '', false, 3, 12);
check(
    $related[0]['entityId'] === 44 &&
        str_contains(end($db->calls)[0], '`order_id` = ?') &&
        end($db->calls)[1] === ['12'],
    'related invoice lookup by indexed internal order ID',
);
$text = new TextLookup($resource, $url, new EavConfig());
$db->indexes['prefix_cms_page'] = [$idx('FULL', ['title', 'identifier', 'content'], 'fulltext', 'FULLTEXT')];
$db->rows = [['page_id' => 5, 'title' => 'Shipping and Returns']];
$items = $text->find('page-title', 'Shipping -Returns*');
check(
    $items[0]['entityId'] === 5 && end($db->calls)[1] === ['+Shipping* +Returns*'],
    'fulltext terms sanitized and parameterized',
);
check($text->find('category-name', 'Shoes') === null, 'unindexed EAV name search skipped');
$access = new Access(
    new Authorization(['Magento_Backend::all']),
    new ModuleManager(),
    new ScopeConfig(),
);
check(!$access->allows('Magento_Sales::actions_view'), 'restricted roles disabled by default');
$access = new Access(
    new Authorization(['Magento_Backend::all']),
    new ModuleManager(['Magento_AdminGws']),
    new ScopeConfig(true),
);
check(
    !$access->allows('Magento_Sales::actions_view'),
    'GWS restricted role fails closed even when opt-in is enabled',
);
$access = new Access(
    new Authorization(['Magento_Sales::sales_invoice']),
    new ModuleManager(),
    new ScopeConfig(),
);
check(
    $access->allows('Magento_Sales::actions_view') && !$access->allows('Magento_Sales::sales_invoice'),
    'entity-specific ACL checked',
);
$service = new Service($access, $lookup, $text, new Logger());
$pageReader = new Authorization(['Magento_Backend::all', 'Magento_Cms::save']);
$pageAccess = new Access(
    $pageReader,
    new ModuleManager(),
    new ScopeConfig(true),
);
$pageSearch = new Service($pageAccess, $lookup, $text, new Logger());
$callsBeforePageSearch = count($db->calls);
foreach (['page', 'page-id', 'page-title', 'pages'] as $mode) {
    check($pageSearch->search('123', $mode)['items'] === [], 'page edit ACL is required for ' . $mode);
}
check(count($db->calls) === $callsBeforePageSearch, 'page modes denied before querying the database');
$before = count($db->calls);
check(
    $service->search('ABC', 'invoice')['items'] === [] && count($db->calls) === $before,
    'unauthorized explicit provider rejected without query',
);
check($service->search(str_repeat('A', 129), 'all')['items'] === [], 'maximum query length enforced');
// Exercise real service routing and query execution with an explicit allowlist.
$orderOnly = new class extends Authorization {
    public function isAllowed($acl)
    {
        return in_array(
            $acl,
            [
                'Webficial_LauncherAdvanced::use',
                'Webficial_LauncherAdvanced::entity_search',
                'Magento_Sales::actions_view',
            ],
            true,
        );
    }
};
$access = new Access(
    $orderOnly,
    new ModuleManager(['Magento_Rma']),
    new ScopeConfig(true),
);
$service = new Service($access, $lookup, $text, new Logger());
check(
    array_keys($access->types()) === ['order', 'email', 'external-order'],
    'orders-only dropdown exposes only authorized order search modes',
);
$db->rows = [['entity_id' => 12, 'increment_id' => '000012', 'store_id' => 1, 'status' => 'processing']];
foreach (['all', 'order'] as $mode) {
    $before = count($db->calls);
    $result = $service->search('000012', $mode);
    check(
        array_column($result['items'], 'type') === ['order'] &&
            count($db->calls) === $before + 1 &&
            str_contains(end($db->calls)[0], 'prefix_sales_order'),
        'orders-only ' . $mode . ' search never queries related unauthorized entities',
    );
}
$before = count($db->calls);
$restrictedTypes = [
    'invoice',
    'shipment',
    'creditmemo',
    'rma',
    'rma-id',
    'returns',
    'track',
    'customer',
    'customer-id',
    'customer-name',
    'sku',
    'product-name',
];
foreach ($restrictedTypes as $denied) {
    if ($service->search('000012', $denied)['items'] !== []) {
        throw new \RuntimeException('Unauthorized results: ' . $denied);
    }
}
check(count($db->calls) === $before, 'all denied explicit modes rejected before SQL');
$access = new Access(
    new Authorization(['Webficial_LauncherAdvanced::use']),
    new ModuleManager(),
    new ScopeConfig(true),
);
check($access->types() === [], 'launcher use permission required by search service');
$commerce = new ModuleManager([
    'Magento_Rma',
    'Magento_Company',
    'Magento_Staging',
    'Magento_AdminGws',
]);
$access = new Access(new Authorization(), $commerce, new ScopeConfig());
check(
    isset(
        $access->types()['rma'],
        $access->types()['rma-id'],
        $access->types()['company-id'],
        $access->types()['company-name'],
    ),
    'native Magento RMA and optional company enabled for full admin',
);
check(isset($access->types()["sku"], $access->types()["page"]), "Commerce current-version providers enabled");
$access = new Access(
    new Authorization(['Magento_Rma::rma']),
    $commerce,
    new ScopeConfig(),
);
check(!isset($access->types()['rma']) && !isset($access->types()['rma-id']), 'destination RMA ACL denied');
$access = new Access(
    new Authorization(['Magento_Backend::all']),
    $commerce,
    new ScopeConfig(true),
);
check($access->types() === [], 'Commerce GWS restricted administrator blocked');
$access = new Access(
    new Authorization(),
    new ModuleManager(),
    new ScopeConfig(),
);
check(
    !isset($access->types()['rma']) && !isset($access->types()['company-id']),
    'Open Source hides optional modules',
);
$db->indexes['prefix_magento_rma'] = [
    $idx('RMA_NO', ['increment_id'], 'unique'), $idx('RMA_ORDER', ['order_id']),
    $idx('PRIMARY', ['entity_id'], 'primary'),
];
$db->rows = [['entity_id' => 89, 'increment_id' => 'RMA00089', 'order_id' => 12, 'store_id' => 1]];
$result = $lookup->find('rma', 'RMA00089', false, 5);
check(
    $result[0]['url'] === 'adminhtml/rma/edit/id=89' && end($db->calls)[1] === ['RMA00089'],
    'RMA exact lookup and destination contract',
);
$result = $lookup->find('rma', '', false, 3, 12);
check($result[0]['entityId'] === 89 && end($db->calls)[1] === ['12'], 'RMA related order indexed lookup');
$result = $lookup->find('rma-id', '89', false, 5);
check($result[0]['url'] === 'adminhtml/rma/edit/id=89', 'RMA primary ID destination');
check($lookup->find('rma-id', 'RMA00089', false, 5) === [], 'RMA internal ID rejects alphanumeric input');
check(str_contains($result[0]['subtitle'], 'Order entity ID: 12'), 'RMA subtitle includes order entity ID');
$commerceRma = new ModuleManager(['Magento_Rma']);
$access = new Access(
    new Authorization(['Magento_Backend::all']),
    $commerceRma,
    new ScopeConfig(true)
);
check(isset($access->groups()['returns']), 'RMA visible to permitted restricted Magento admins');
check($access->mode('returns') === 'auto', 'RMA defaults to automatic');
$access = new Access(
    new Authorization(['Magento_Backend::all', 'Magento_Rma::rma']),
    $commerceRma,
    new ScopeConfig(true)
);
check(!isset($access->groups()['returns']), 'RMA absent without destination permission');
$access = new Access(new Authorization(), new ModuleManager(["MageOS_RMA"]), new ScopeConfig());
check(!isset($access->types()['rma']), 'Mage-OS-only RMA module is not mistaken for Commerce RMA');
$orderAndRma = new class extends Authorization {
    public function isAllowed($acl)
    {
        return in_array($acl, ['Webficial_LauncherAdvanced::use', 'Webficial_LauncherAdvanced::entity_search',
            'Magento_Sales::actions_view', 'Magento_Rma::rma'], true);
    }
};
$cfg = new ScopeConfig(true);
$service = new Service(new Access($orderAndRma, $commerceRma, $cfg), $lookup, $text, new Logger());
$db->queuedRows = [
    [['entity_id' => 12, 'increment_id' => '000012', 'store_id' => 1, 'status' => 'processing']],
    [['entity_id' => 89, 'increment_id' => 'RMA00089', 'order_id' => 12, 'store_id' => 1]],
];
$result = $service->search('000012', 'order');
check(array_column($result['items'], 'type') === ['order','rma'], 'permitted related RMA returned for exact order');
check(
    str_contains(end($db->calls)[0], 'prefix_magento_rma') && end($db->calls)[1] === ['12'],
    'related RMA uses indexed order entity ID'
);
$rmaOnly = new class extends Authorization {
    public function isAllowed($acl)
    {
        return in_array($acl, ['Webficial_LauncherAdvanced::use',
            'Webficial_LauncherAdvanced::entity_search', 'Magento_Rma::rma'], true);
    }
};
$rmaAccess = new Access($rmaOnly, $commerceRma, $cfg);
check(isset($rmaAccess->groups()['returns']) && !isset($rmaAccess->groups()['orders']),
    'return-only role cannot search orders');
$db->queuedRows = [[['entity_id' => 89, 'increment_id' => 'RMA00089',
    'order_id' => 12, 'store_id' => 1, 'status' => 'authorized']]];
$onlyRma = new Service($rmaAccess, $lookup, $text, new Logger());
$before = count($db->calls);
$result = $onlyRma->search('RMA00089', 'all');
check(count($result['items']) === 1 && $result['items'][0]['type'] === 'rma' &&
    count($db->calls) === $before + 1 && str_contains($result['items'][0]['subtitle'], 'authorized'),
    'All entities searches native RMA automatically and no denied provider');
$orderOnlyService = new Service(new Access($orderOnly, $commerceRma, $cfg), $lookup, $text, new Logger());
$db->queuedRows = [[['entity_id' => 12, 'increment_id' => '000012', 'store_id' => 1, 'status' => 'processing']]];
$before = count($db->calls);
$result = $orderOnlyService->search('000012', 'order');
check(array_column($result['items'], 'type') === ['order'] && count($db->calls) === $before + 1,
    'order-only role never queries RMA related records');
$cfg->values['js_launcher_advanced/search/returns'] = 'off';
$before = count($db->calls);
check(
    $service->search('RMA00089', 'rma')['items'] === [] && count($db->calls) === $before,
    'disabled RMA group rejects explicit mode before SQL'
);
$db->queuedRows = [[['entity_id'=>12, 'increment_id'=>'000012', 'store_id'=>1, 'status'=>'processing']]];
check(array_column($service->search('000012', 'order')['items'], 'type') === ['order'] &&
    count($db->calls) === $before + 1, 'disabled RMA group prevents related SQL');
$db->indexes['prefix_company'] = [$idx('PRIMARY', ['entity_id'], 'primary')];
$db->rows = [['entity_id' => 77, 'company_name' => 'Example Ltd']];
$result = $lookup->find('company-id', '77', false, 5);
check($result[0]['url'] === 'company/index/edit/id=77', 'company ID destination contract');
check($lookup->find('company-name', 'Example', true, 5) === null, 'unindexed company name search blocked');
// Email lookup accepts guest orders without any customer entity or customer permission.
$db->indexes['prefix_sales_order'] = [
    $idx('ORDER_NO', ['increment_id', 'store_id'], 'unique'),
    $idx('EMAIL', ['customer_email']),
    $idx('EMAIL_ENTITY', ['customer_email', 'entity_id']),
];
$db->rows = [
    [
        'entity_id' => 105,
        'increment_id' => '000105',
        'store_id' => 1,
        'status' => 'processing',
        'created_at' => '2026-11-26 12:00:00',
        'customer_is_guest' => 1,
    ],
    [
        'entity_id' => 102,
        'increment_id' => '000102',
        'store_id' => 1,
        'status' => 'complete',
        'created_at' => '2026-11-20 12:00:00',
        'customer_is_guest' => 0,
    ],
];
$lookup = new IndexedLookup($resource, $url, new LookupIndex($resource, new ScopeConfig()));
$access = new Access(
    $orderOnly,
    new ModuleManager(['Magento_Rma']),
    new ScopeConfig(true),
);
$service = new Service($access, $lookup, $text, new Logger());
$before = count($db->calls);
$result = $service->search('guest@example.com', 'email');
$sql = end($db->calls)[0];
check(
    count($result['items']) === 2 &&
        $result['items'][0]['entityId'] === 105 &&
        str_contains($result['items'][0]['subtitle'], 'Guest') &&
        str_contains($result['items'][1]['subtitle'], 'Registered'),
    'email results show guest and registered context',
);
check(
    str_contains($sql, 'FORCE INDEX (`EMAIL_ENTITY`)') &&
        str_contains($sql, '`customer_email` = ? ORDER BY `entity_id` DESC LIMIT 10') &&
        end($db->calls)[1] === ['guest@example.com'],
    'email composite preferred, exact bound search, ordered and capped',
);
check(
    str_contains($sql, '`created_at`') &&
        str_contains($result['items'][0]['subtitle'], '2026-11-26 12:00:00 UTC') &&
        count($db->calls) === $before + 1 &&
        !str_contains($sql, 'JOIN'),
    'explicit email mode queries only sales_order and includes order date',
);
$before = count($db->calls);
$result = $service->search('guest@example.com', 'all');
check(
    count($result['items']) === 2 && count($db->calls) === $before + 1 && $result['notice'] === '',
    'orders-only all-mode email works without customer ACL',
);
$lookup->find('email', 'guest@example.com', true, 100);
check(
    !str_contains(end($db->calls)[0], ' LIKE ') && str_ends_with(end($db->calls)[0], 'LIMIT 10'),
    'email cannot use prefix or exceed ten rows',
);
$db->indexes['prefix_sales_order'] = [$idx('EMAIL', ['customer_email'])];
$lookup = new IndexedLookup($resource, $url, new LookupIndex($resource, new ScopeConfig()));
$lookup->find('email', 'guest@example.com', false, 10);
check(str_contains(end($db->calls)[0], 'FORCE INDEX (`EMAIL`)'), 'existing email-only index reused');
$db->indexes['prefix_sales_order'] = [$idx('WRONG', ['customer_email', 'store_id'])];
$lookup = new IndexedLookup($resource, $url, new LookupIndex($resource, new ScopeConfig()));
$service = new Service($access, $lookup, $text, new Logger());
$before = count($db->calls);
$result = $service->search('guest@example.com', 'email');
check(
    !$result['items'] &&
        str_contains($result['notice'], 'needs a ready custom index or a suitable native index') &&
        count($db->calls) === $before,
    'unsuitable email index refused with clear notice',
);
$access = new Access(
    new Authorization(['Magento_Sales::actions_view']),
    new ModuleManager(),
    new ScopeConfig(),
);
$service = new Service($access, $lookup, $text, new Logger());
check(
    $service->search('guest@example.com', 'email')['items'] === [] && count($db->calls) === $before,
    'email order ACL denial prevents SQL',
);
$db->indexes['prefix_sales_order'] = [$idx('EMAIL_ENTITY', ['customer_email', 'entity_id'])];
$db->rows = [];
$lookup = new IndexedLookup($resource, $url, new LookupIndex($resource, new ScopeConfig()));
$access = new Access(
    $orderOnly,
    new ModuleManager(['Magento_Rma']),
    new ScopeConfig(true),
);
$service = new Service($access, $lookup, $text, new Logger());
$result = $service->search('missing@example.com', 'email');
check(!$result['items'] && $result['notice'] === '', 'indexed missing email returns no matches without fallback');
// v2.1: automatic names and merchant controls, using the real service and simulated DB.
$prefix = 'js_launcher_advanced/search/';
$db->indexes['prefix_customer_grid_flat'] = [$idx('NAME', ['name'])];
$db->indexes['prefix_catalog_category_entity_varchar'] = [$idx('CAT_NAME', ['attribute_id', 'store_id', 'value'])];
$db->indexes['prefix_catalog_category_entity'] = ['PRIMARY' => $idx('PRIMARY', ['entity_id'], 'primary')];
$cfg = new ScopeConfig(
    false,
    array_fill_keys(
        array_map(fn($k) => $prefix . $k, array_keys(\Webficial\LauncherAdvanced\Model\Search\Definitions::GROUPS)),
        'off',
    ),
);
$cfg->values[$prefix . 'customers'] = 'auto';
$cfg->values[$prefix . 'categories'] = 'auto';
$access = new Access(
    new Authorization(),
    new ModuleManager(),
    $cfg,
);
$service = new Service($access, $lookup, $text, new Logger());
$db->queuedRows = [[['entity_id' => 42, 'name' => 'John Smith']], [['entity_id' => 19, 'value' => 'John Shoes']]];
$before = count($db->calls);
$result = $service->search('John', 'all');
check(
    array_column($result['items'], 'type') === ['customer-name', 'category-name'] &&
        count($db->calls) === $before + 2,
    'all automatically searches customer and category names, disabled groups never execute',
);
$cfg->values[$prefix . 'customers'] = 'demand';
$db->queuedRows = [[['entity_id' => 19, 'value' => 'John Shoes']]];
$before = count($db->calls);
$result = $service->search('John', 'all');
check(
    array_column($result['items'], 'type') === ['category-name'] && count($db->calls) === $before + 1,
    'on-demand customers excluded from automatic search',
);
$db->queuedRows = [[['entity_id' => 42, 'name' => 'John Smith']]];
$result = $service->search('John', 'customers');
check(
    array_column($result['items'], 'type') === ['customer-name'],
    'explicit group searches on-demand name provider',
);
$cfg->values[$prefix . 'customers'] = 'off';
$before = count($db->calls);
check(
    !isset($access->groups()['customers']) &&
        $service->search('John', 'customer-name')['items'] === [] &&
        $service->search('John', 'customers')['items'] === [] &&
        count($db->calls) === $before,
    'disabled group absent and direct mode/group denied before SQL',
);
$cfg->values[$prefix . 'automatic'] = '0';
$before = count($db->calls);
check(
    $service->search('John', 'all')['items'] === [] && count($db->calls) === $before,
    'automatic toggle prevents all-mode queries',
);
$db->queuedRows = [[['entity_id' => 19, 'value' => 'John Shoes']]];
check(
    count($service->search('John', 'categories')['items']) === 1,
    'explicit filters still work with automatic disabled',
);
$cfg->values[$prefix . 'automatic'] = '1';
$cfg->values[$prefix . 'customers'] = 'auto';
$restrictedAccess = new Access(
    $orderOnly,
    new ModuleManager(['Magento_Rma']),
    new ScopeConfig(true, [$prefix . 'orders' => 'auto', $prefix . 'customers' => 'auto']),
);
check(
    array_keys($restrictedAccess->groups()) === ['orders'],
    'group dropdown honors ACL even when merchant enables customers',
);
$db->indexes['prefix_catalog_category_entity_varchar'] = [
    $idx('NATIVE', ['entity_id', 'attribute_id', 'store_id'], 'unique'),
];
$db->queuedRows = [
    [['entity_id' => 12], ['entity_id' => 13]],
    [['entity_id' => 12, 'value' => "Men's Shoes"], ['entity_id' => 13, 'value' => 'Accessories']],
];
$before = count($db->calls);
$rows = $text->find('category-name', 'Shoes');
check(
    count($rows) === 1 &&
        $rows[0]['entityId'] === 12 &&
        count($db->calls) === $before + 2 &&
        str_contains(end($db->calls)[0], 'FORCE INDEX (`NATIVE`)'),
    'small categories use bounded IDs and indexed EAV lookup, including middle words',
);
$db->queuedRows = [array_map(fn($i) => ['entity_id' => $i], range(1, 1001))];
$before = count($db->calls);
check(
    $text->find('category-name', 'Shoes') === null && count($db->calls) === $before + 1,
    'large category tree refuses bounded fallback',
);
$cfg->values[$prefix . 'orders'] = 'auto';
$cfg->values[$prefix . 'invoices'] = 'demand';
$cfg->values[$prefix . 'related_invoice'] = '0';
$db->indexes['prefix_sales_order'] = [$idx('ORDER_NO', ['increment_id', 'store_id'], 'unique')];
$db->rows = [['entity_id' => 12, 'increment_id' => '000012', 'status' => 'processing', 'store_id' => 1]];
$lookup = new IndexedLookup($resource, $url, new LookupIndex($resource, new ScopeConfig()));
$service = new Service($access, $lookup, $text, new Logger());
$before = count($db->calls);
$result = $service->search('000012', 'order');
check(
    array_column($result['items'], 'type') === ['order'] && count($db->calls) === $before + 1,
    'related toggle prevents invoice lookup even when invoice is available on demand',
);
$cfg->values[$prefix . 'related_invoice'] = '1';
$cfg->values[$prefix . 'invoices'] = 'off';
$before = count($db->calls);
$result = $service->search('000012', 'order');
check(
    array_column($result['items'], 'type') === ['order'] && count($db->calls) === $before + 1,
    'disabled entity cannot be retrieved as related record',
);
// v2.1.1: middle words with or without a prefix index, bounded catalog size.
foreach (['product', 'category'] as $entity) {
    $table = 'prefix_catalog_' . $entity . '_entity';
    $db->indexes[$table] = ['PRIMARY' => $idx('PRIMARY', ['entity_id'], 'primary')];
    $db->indexes[$table . '_varchar'] = [
        $idx('NAME', ['attribute_id', 'store_id', 'value']),
        $idx('NATIVE', ['entity_id', 'attribute_id', 'store_id'], 'unique'),
    ];
    $db->queuedRows = [
        [['entity_id' => 1], ['entity_id' => 2], ['entity_id' => 3]],
        [
            ['entity_id' => 1, 'value' => 'Erika Running Short'],
            ['entity_id' => 2, 'value' => 'Running Shorts'],
            ['entity_id' => 3, 'value' => 'Running Shoes'],
        ],
    ];
    $rows = $text->find($entity . '-name', 'Running short');
    check(
        array_column($rows, 'entityId') === [2, 1] && !$text->isPrefixOnly(),
        $entity . ' matches middle words even with existing prefix index',
    );
    $db->queuedRows = [[['entity_id' => 1]], [['entity_id' => 1, 'value' => 'Erika Running Short']]];
    check(
        count($text->find($entity . '-name', 'short run')) === 1,
        $entity . ' matches reversed and partial words',
    );
    $db->indexes[$table . '_varchar'] = [$idx('FT', ['value'], 'fulltext', 'FULLTEXT')];
    $db->queuedRows = [[['entity_id' => 1, 'value' => 'Erika Running Short']]];
    $rows = $text->find($entity . '-name', 'Running short');
    check(
        count($rows) === 1 &&
            end($db->calls)[1] === ['+Running* +short*', 41] &&
            str_contains(end($db->calls)[0], 'AND attribute_id = ? AND store_id = 0'),
        $entity . ' fulltext uses bound words and name/store constraints',
    );
}
$db->indexes['prefix_catalog_product_entity_varchar'] = [
    $idx('NATIVE', ['entity_id', 'attribute_id', 'store_id'], 'unique'),
];
$db->queuedRows = [array_map(fn($i) => ['entity_id' => $i], range(1, 5001))];
$before = count($db->calls);
check(
    $text->find('product-name', 'Running short') === null && count($db->calls) === $before + 1,
    'oversized product catalog refuses unindexed fallback',
);
$db->indexes['prefix_catalog_product_entity_varchar'][] = $idx('NAME', ['attribute_id', 'store_id', 'value']);
$db->queuedRows = [array_map(fn($i) => ['entity_id' => $i], range(1, 5001)), []];
check(
    $text->find('product-name', 'Running short') === [] &&
        $text->isPrefixOnly() &&
        end($db->calls)[1] === [41, 'Running short%'],
    'large catalog preserves indexed prefix and flags reduced coverage',
);
// v2.1.3: category paths are enriched only for returned, authorized records.
$db->indexes['prefix_catalog_category_entity_varchar'] = [
    $idx('NATIVE', ['entity_id', 'attribute_id', 'store_id'], 'unique'),
    $idx('FT', ['value'], 'fulltext', 'FULLTEXT'),
];
$db->queuedRows = [
    [['entity_id' => 42, 'value' => 'Shoes'], ['entity_id' => 43, 'value' => 'Shoes']],
    [['entity_id' => 42, 'path' => '1/2/10/42'], ['entity_id' => 43, 'path' => '1/2/11/43']],
    [
        ['entity_id' => 2, 'value' => 'Default Category'], ['entity_id' => 10, 'value' => 'Men'],
        ['entity_id' => 11, 'value' => 'Women'], ['entity_id' => 42, 'value' => 'Shoes'],
        ['entity_id' => 43, 'value' => 'Shoes'],
    ],
];
$before = count($db->calls);
$result = $service->search('Shoes', 'category-name')['items'];
check(
    array_column($result, 'subtitle') === [
        'Default Category › Men › Shoes · ID: 42', 'Default Category › Women › Shoes · ID: 43',
    ],
    'duplicate category names display distinct full breadcrumbs',
);
check(
    count($db->calls) === $before + 3 && $db->calls[$before + 1][1] === [42, 43] &&
        $db->calls[$before + 2][1] === [2, 10, 42, 11, 43, 41] &&
        str_contains($db->calls[$before + 2][0], 'FORCE INDEX (`NATIVE`)'),
    'two indexed enrichment queries with shared ancestors deduplicated',
);
$db->queuedRows = [
    [['entity_id' => 42]],
    [['entity_id' => 42, 'path' => '1/2/10/42']],
    [['entity_id' => 2, 'value' => 'Default Category'], ['entity_id' => 42, 'value' => 'Shoes']],
];
$result = $service->search('42', 'category')['items'];
check(
    $result[0]['label'] === 'Shoes' &&
        $result[0]['subtitle'] === 'Default Category › Category #10 › Shoes · ID: 42' &&
        $result[0]['url'] === 'catalog/category/edit/id=42',
    'category ID lookup resolves name and handles missing ancestor safely',
);
$before = count($db->calls);
$restrictedService = new Service($restrictedAccess, $lookup, $text, new Logger());
check(
    $restrictedService->search('Shoes', 'category-name')['items'] === [] && count($db->calls) === $before,
    'no category breadcrumb queries without category ACL',
);
$plain = [['type' => 'order', 'entityId' => 42, 'label' => '42', 'subtitle' => 'ID: 42']];
check(
    $text->withCategoryPaths($plain) === $plain && count($db->calls) === $before,
    'no extra queries for non-category results',
);
$db->indexes['prefix_catalog_category_entity_varchar'] = [];
$plain = [['type' => 'category-name', 'entityId' => 42, 'label' => 'Shoes', 'subtitle' => 'ID: 42']];
check(
    $text->withCategoryPaths($plain) === $plain && count($db->calls) === $before,
    'missing native name index preserves original result without scans',
);
$launcher = ['Webficial_LauncherAdvanced::use', 'Webficial_LauncherAdvanced::entity_search'];
$roles = [
    'launcher' => [$launcher, []],
    'orders' => [[...$launcher, 'Magento_Sales::actions_view'], ['orders']],
    'catalog' => [
        [...$launcher, 'Magento_Catalog::products', 'Magento_Catalog::categories'],
        ['products', 'categories'],
    ],
    'customers' => [[...$launcher, 'Magento_Customer::manage'], ['customers']],
    'no launcher' => [['Magento_Customer::manage'], []],
];
foreach ($roles as $role => [$grants, $expected]) {
    $auth = new class ($grants) extends Authorization {
        public function __construct(private array $grants)
        {
        }

        public function isAllowed($acl): bool
        {
            return in_array($acl, $this->grants, true);
        }
    };
    $policy = new Access($auth, new ModuleManager(), new ScopeConfig(true));
    $restricted = new Service($policy, $lookup, $text, new Logger());
    check(array_keys($restricted->groups()) === $expected, $role . ' role group boundary');
    $before = count($db->calls);
    foreach (array_diff(['customers', 'orders', 'categories', 'products'], $expected) as $group) {
        check(!$restricted->search('123', $group)['items'], $role . ' cannot search ' . $group);
    }
    check(count($db->calls) === $before, $role . ' denied groups execute no SQL');
}
$before = count($db->calls);
check(
    !$service->search('猫', 'sku')['items'] && count($db->calls) === $before,
    'minimum length counts Unicode characters'
);

$db->rows = [['entity_id' => 31, 'increment_id' => 'WEB-0021', 'store_id' => 2]];
$matches = $lookup->find('order', 'WEB-0021', false, 5);
check(
    $matches[0]['label'] === 'WEB-0021' && end($db->calls)[1] === ['WEB-0021'],
    'alphanumeric increment ID preserves its prefix and leading zeros'
);
$before = count($db->calls);
foreach (["123\0", str_repeat(' ', 128) . '123'] as $invalidQuery) {
    check(
        !$service->search($invalidQuery, 'order')['items'] && count($db->calls) === $before,
        'invalid raw identifier cannot become valid after trimming'
    );
}

fwrite(STDOUT, "All checks passed. No database or Magento runtime was used.\n");
