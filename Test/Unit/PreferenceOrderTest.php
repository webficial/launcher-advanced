<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Test\Unit;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use Webficial\LauncherAdvanced\Model\Preferences\Destination;
use Webficial\LauncherAdvanced\Model\Preferences\Repository;
use Webficial\LauncherAdvanced\Model\Preferences\Settings;

class PreferenceOrderTest extends TestCase
{
    /**
     * Moving the second favorite up should leave the third untouched.
     */
    public function testReorderWritesOnlyChangedPositions(): void
    {
        $resource = $this->createStub(ResourceConnection::class);
        $db = $this->createMock(AdapterInterface::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'forUpdate', 'order', 'limit'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $db->method('select')->willReturn($select);
        $db->method('fetchOne')->willReturn('9');
        $db->method('fetchRow')->willReturn(['item_id' => '12', 'is_favorite' => '1']);
        $db->method('fetchAll')->willReturn([
            ['item_id' => '11', 'sort_order' => '1'],
            ['item_id' => '12', 'sort_order' => '2'],
            ['item_id' => '13', 'sort_order' => '3'],
        ]);
        $db->method('fetchCol')->willReturn([]);
        $writes = [];
        $db->method('update')->willReturnCallback(static function ($table, $values, $where) use (&$writes) {
            if (isset($values['sort_order'])) {
                $writes[] = [$where['user_id = ?'], $where['item_id = ?'], $values['sort_order']];
            }
            return 1;
        });
        $db->expects(self::once())->method('commit');
        $settings = $this->createStub(Settings::class);
        $settings->method('options')->willReturn(['favorites' => true, 'retention' => 30]);
        $repository = new Repository($resource, $settings, $this->createStub(Destination::class));
        $repository->change(9, 'up', 'orders', '123');
        self::assertSame([[9, 12, 1], [9, 11, 2]], $writes);
    }
}
