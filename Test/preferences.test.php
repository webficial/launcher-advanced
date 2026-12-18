<?php
declare(strict_types=1);

use Webficial\LauncherAdvanced\Test\Fixture\NavigationDouble;
use Webficial\LauncherAdvanced\Model\Preferences\Destination;
use Webficial\LauncherAdvanced\Model\Preferences\Settings;
use Webficial\LauncherAdvanced\Model\Search\Access;
use Webficial\LauncherAdvanced\Model\Search\TextLookup;
use Webficial\LauncherAdvanced\Test\Fixture\AdminUrl;
use Webficial\LauncherAdvanced\Test\Fixture\Authorization;
use Webficial\LauncherAdvanced\Test\Fixture\EavConfig;
use Webficial\LauncherAdvanced\Test\Fixture\ModuleManager;
use Webficial\LauncherAdvanced\Test\Fixture\RecordingDatabase;
use Webficial\LauncherAdvanced\Test\Fixture\ResourceConnection;
use Webficial\LauncherAdvanced\Test\Fixture\ScopeConfig;

if (PHP_SAPI !== 'cli') {
    return;
}
$fixtures = [
    ResourceConnection::class => Magento\Framework\App\ResourceConnection::class,
    ModuleManager::class => Magento\Framework\Module\Manager::class,
    AdminUrl::class => Magento\Backend\Model\UrlInterface::class,
    Authorization::class => Magento\Framework\AuthorizationInterface::class,
    ScopeConfig::class => Magento\Framework\App\Config\ScopeConfigInterface::class,
    EavConfig::class => Magento\Eav\Model\Config::class,
    RecordingDatabase::class => null,
];
foreach ($fixtures as $fixture => $alias) {
    require __DIR__ . '/Fixture/' . substr($fixture, strrpos($fixture, '\\') + 1) . '.php';
    if ($alias !== null) {
        class_alias($fixture, $alias);
    }
}
function __($message, ...$args)
{
    return $message;
}
function verify(bool $condition, string $name): void
{
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $name);
    }
    fwrite(STDOUT, 'PASS: ' . $name . PHP_EOL);
}
require __DIR__ . '/Fixture/NavigationDouble.php';
class_alias(NavigationDouble::class, Webficial\LauncherAdvanced\Model\Navigation::class);
foreach (['Definitions', 'Access', 'TextLookup'] as $name) {
    require __DIR__ . '/../Model/Search/' . $name . '.php';
}
require __DIR__ . '/../Model/Index/LookupIndex.php';
require __DIR__ . '/../Model/Preferences/Settings.php';
require __DIR__ . '/../Model/Preferences/Destination.php';

$config = new ScopeConfig();
$options = (new Settings($config))->options();
verify($options['visibleFavorites'] === 5 && $options['visibleRecent'] === 5, 'default visible counts');
verify($options['retention'] === 30 && !$options['recentFirst'], 'default retention and order');
$config->values = ['js_launcher_advanced/preferences/visible_favorites' => 999,
    'js_launcher_advanced/preferences/visible_recent' => -1,
    'js_launcher_advanced/preferences/retention' => 999,
    'js_launcher_advanced/preferences/favorites' => '0'];
$options = (new Settings($config))->options();
verify($options['visibleFavorites'] === 50 && $options['visibleRecent'] === 1, 'bound visible counts');
verify($options['retention'] === 365 && !$options['favorites'], 'bound retention and disable feature');
$db = new RecordingDatabase();
$resource = new ResourceConnection($db);
$url = new AdminUrl();
$eav = new EavConfig();
$auth = new Authorization(['Magento_Sales::actions_view']);
$access = new Access($auth, new ModuleManager(), $config);
$destination = new Destination(
    new NavigationDouble(),
    $access,
    $resource,
    $url,
    new TextLookup($resource, $url, $eav),
    $eav
);
verify($destination->valid('orders', '123'), 'valid order reference');
verify(!$destination->valid('orders', '1 OR 1=1'), 'reject unsafe identifier');
verify(!$destination->valid('orders', '4294967296'), 'reject overflowing identifier');
verify(!$destination->valid('unknown', '123'), 'reject unknown provider');
verify(!$destination->valid('config', 'https://example.com/?secret=1'), 'reject arbitrary URL');
$resolved = $destination->resolve([
    ['item_type' => 'menu', 'reference_key' => 'Magento_Sales::sales_order'],
    ['item_type' => 'menu', 'reference_key' => 'Magento_Customer::denied'],
    ['item_type' => 'orders', 'reference_key' => '123'],
]);
verify(
    count($resolved) === 1 && $resolved['menu:Magento_Sales::sales_order']['url'] === 'fresh',
    'resolve only currently visible navigation and allowed entity providers'
);
verify(!$db->calls, 'denied entity is not queried');
