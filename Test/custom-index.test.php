<?php
declare(strict_types=1);

use Webficial\LauncherAdvanced\Model\Index\LookupIndex;
use Webficial\LauncherAdvanced\Model\Search\IndexedLookup;
use Webficial\LauncherAdvanced\Test\Fixture\RecordingDatabase;
use Webficial\LauncherAdvanced\Test\Fixture\ResourceConnection;
use Webficial\LauncherAdvanced\Test\Fixture\ScopeConfig;
use Webficial\LauncherAdvanced\Test\Fixture\AdminUrl;

// Independent CLI harness: no Magento bootstrap or real database writes.
require __DIR__ . '/indexed-lookup.test.php';

$db = new RecordingDatabase();
$resource = new ResourceConnection($db);
$config = new ScopeConfig();
$url = new AdminUrl();
$index = new LookupIndex($resource, $config);
check($index->enabledTypes() === [], 'all custom indexes disabled by default');
foreach (array_keys(LookupIndex::SOURCES) as $type) {
    check(!$index->ready($type) && $index->batch($type), 'disabled provider skipped: ' . $type);
}
check(!$db->calls && !$db->writes, 'disabled indexers perform no source or state DB operations');
$prefix = 'js_launcher_advanced/custom_index/';
$config->values[$prefix . 'email'] = '1';
check(!$index->enabled('email'), 'individual switch cannot override master off');
$config->values[$prefix . 'enabled'] = '1';
check($index->enabledTypes() === ['email'], 'email-only opt-in does not enable track');
$config->values['js_launcher_advanced/search/orders'] = 'off';
check(!$index->enabled('email'), 'disabled search group prevents indexing');
$config->values['js_launcher_advanced/search/orders'] = 'auto';
$primary = ['KEY_NAME' => 'PRIMARY', 'COLUMNS_LIST' => ['entity_id'], 'INDEX_TYPE' => 'primary'];
$db->indexes['prefix_sales_order'] = ['PRIMARY' => $primary];
$db->queuedRows = [
    [['entity_id'=>2,'customer_email'=>'new@example.com'], ['entity_id'=>3,'customer_email'=>'guest@example.com']],
    [['entity_id'=>2,'customer_email'=>'old@example.com'], ['entity_id'=>4,'customer_email'=>'deleted@example.com']],
];
check($index->batch('email'), 'small initial email pass completes');
check(count($db->writes) === 3 && $db->writes[0][0] === 'delete' &&
    $db->writes[0][2]['entity_id IN (?)'] === [4], 'only stale email ID deleted');
check($db->writes[1][1] === 'prefix_webficial_launcher_order_email' &&
    count($db->writes[1][2]) === 2, 'changed values written to email table only');
check($db->writes[2][2]['ready'] === 1, 'completed pass marks index ready');
$db->state = ['cursor_id'=>0,'ready'=>1];
$before = count($db->calls);
foreach (['product-name','category-name','track'] as $disabled) {
    $config->values[$prefix . str_replace('-', '_', $disabled)] = $disabled === 'track' ? '0' : '1';
    $index->batch($disabled);
}
check(count($db->calls) === $before, 'unsupported catalog switches and disabled track never populate');
$db->candidateIds = [12];
$db->rows = [['entity_id'=>12,'increment_id'=>'000012','store_id'=>1,'status'=>'processing']];
$lookup = new IndexedLookup($resource, $url, $index);
check($lookup->find('email', 'a@example.com', false, 10)[0]['entityId'] === 12, 'email resolves live order');
check(str_contains(end($db->calls)[0], 'FORCE INDEX (`PRIMARY`)') &&
    end($db->calls)[1] === [12,'a@example.com'], 'bound live verification of email and ID');
$config->values[$prefix . 'enabled'] = '0';
$before = count($db->calls);
check(!$index->ready('email') && count($db->calls) === $before, 'master off disables ready indexes without reads');
