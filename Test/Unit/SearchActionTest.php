<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Unit;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Module\Manager;
use Magento\Framework\Controller\Result\JsonFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Webficial\LauncherAdvanced\Controller\Adminhtml\Search\Index;
use Webficial\LauncherAdvanced\Model\Search\Access;
use Webficial\LauncherAdvanced\Model\Search\IndexedLookup;
use Webficial\LauncherAdvanced\Model\Search\Service;
use Webficial\LauncherAdvanced\Model\Search\TextLookup;
use Webficial\LauncherAdvanced\Model\Settings;

/** Exercise the JSON action directly, independently of the browser filter. */
class SearchActionTest extends TestCase
{
    /**
     * Supply malformed or unauthorized POST combinations.
     */
    public static function rejectedRequests(): array
    {
        return [
            'null byte' => ["123\0", 'order', true, 400],
            'array query' => [[], 'sku', true, 400],
            'malformed UTF-8' => ["\xff", 'sku', true, 400],
            'oversized query' => [str_repeat('a', 129), 'sku', true, 400],
            'oversized provider' => ['abc', str_repeat('a', 65), true, 400],
            'array provider' => ['abc', [], true, 400],
            'catalog only' => ['123', 'order', true, 403],
            'disabled' => ['123', 'sku', false, 403],
        ];
    }

    /**
     * Denials must happen before the search service dispatches any provider.
     *
     * @param string|array $query
     * @param string|array $type
     * @param bool $enabled
     * @param int $status
     */
    #[DataProvider('rejectedRequests')]
    public function testRejectsRequest(string|array $query, string|array $type, bool $enabled, int $status): void
    {
        $context = $this->createStub(Context::class);
        $request = $this->createStub(Http::class);
        $request->method('getPostValue')->willReturnMap([['query', null, $query], ['type', 'all', $type]]);
        $context->method('getRequest')->willReturn($request);
        $result = $this->createMock(Json::class);
        $result->expects(self::once())->method('setHttpResponseCode')->with($status)->willReturnSelf();
        $result->expects(self::once())->method('setData')->with(['items' => []])->willReturnSelf();
        $factory = $this->createStub(JsonFactory::class);
        $factory->method('create')->willReturn($result);
        $settings = $this->createStub(Settings::class);
        $settings->method('enabled')->willReturn($enabled);
        $service = $this->getMockBuilder(Service::class)->disableOriginalConstructor()
            ->onlyMethods(['types', 'groups', 'search'])->getMock();
        $service->method('types')->willReturn(['sku' => 'SKU']);
        $service->method('groups')->willReturn(['products' => 'Products']);
        $service->expects(self::never())->method('search');
        $action = new Index($context, $factory, $settings, $service, new NullLogger());
        self::assertSame($result, $action->execute());
    }

    /**
     * Each case targets one provider directly without using the browser filter.
     */
    public static function roleRequests(): array
    {
        $launcher = ['Webficial_LauncherAdvanced::use', 'Webficial_LauncherAdvanced::entity_search'];
        return [
            'full access' => [['*'], 'order', true],
            'launcher alone' => [$launcher, 'order', false],
            'orders' => [[...$launcher, 'Magento_Sales::actions_view'], 'sku', false],
            'catalog' => [[...$launcher, 'Magento_Catalog::products'], 'customer-id', false],
            'customers' => [[...$launcher, 'Magento_Customer::manage'], 'order', false],
            'no launcher' => [['Magento_Sales::actions_view'], 'order', false],
        ];
    }

    /**
     * Exercise the real policy and service with a recording identifier provider.
     *
     * @param string[] $grants
     * @param string $type
     * @param bool $allowed
     */
    #[DataProvider('roleRequests')]
    public function testRoleBoundary(array $grants, string $type, bool $allowed): void
    {
        $auth = $this->createStub(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturnCallback(
            static fn($acl) => $grants === ['*'] || in_array($acl, $grants, true)
        );
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn(true);
        $access = new Access($auth, $this->createStub(Manager::class), $config);
        $lookup = $this->createMock(IndexedLookup::class);
        $lookup->expects($allowed ? self::once() : self::never())->method('find')
            ->with($type, '123', false, 5)->willReturn([['type' => $type, 'entityId' => 1]]);
        $config->method('getValue')->willReturnCallback(
            static fn($path) => str_contains($path, 'related_') ? '0' : null
        );
        $logger = new NullLogger();
        $service = new Service($access, $lookup, $this->createStub(TextLookup::class), $logger);
        $context = $this->createStub(Context::class);
        $request = $this->createStub(Http::class);
        $request->method('getPostValue')->willReturnMap([['query', null, '123'], ['type', 'all', $type]]);
        $context->method('getRequest')->willReturn($request);
        $result = $this->createMock(Json::class);
        $result->expects($allowed ? self::never() : self::once())->method('setHttpResponseCode')
            ->with(403)->willReturnSelf();
        $result->expects(self::once())->method('setData')->with(self::callback(
            static fn(array $data) => count($data['items']) === (int) $allowed
        ))->willReturnSelf();
        $factory = $this->createStub(JsonFactory::class);
        $factory->method('create')->willReturn($result);
        $action = new Index($context, $factory, new Settings($config, $auth), $service, $logger);
        self::assertSame($result, $action->execute());
    }
}
