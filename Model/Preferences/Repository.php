<?php
declare(strict_types=1);

namespace Webficial\LauncherAdvanced\Model\Preferences;

use Magento\Framework\App\ResourceConnection;

/** Store stable references and resolve current labels and permissions on every read. */
class Repository
{
    private const TABLE = 'webficial_launcher_user_item';

    /**
     * Initialize per-user preference storage.
     *
     * @param ResourceConnection $resource
     * @param Settings $settings
     * @param Destination $destination
     */
    public function __construct(
        private ResourceConnection $resource,
        private Settings $settings,
        private Destination $destination,
    ) {
    }

    /**
     * Return the current user's saved destinations, using fresh ACL-filtered resolution.
     *
     * @param int $userId
     */
    public function listing(int $userId): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $options = $this->settings->options();
        $favorites = $options['favorites'] ? $db->fetchAll(
            $db->select()->from($table)->where('user_id = ?', $userId)
                ->where('is_favorite = ?', 1)->order(['sort_order ASC', 'item_id ASC'])
                ->limit(Settings::MAX_FAVORITES)
        ) : [];
        $recent = $options['recent'] ? $db->fetchAll(
            $db->select()->from($table)->where('user_id = ?', $userId)
                ->where('last_accessed_at >= ?', $this->cutoff($options))
                ->order(['last_accessed_at DESC', 'item_id DESC'])->limit(Settings::MAX_RECENT)
        ) : [];
        $resolved = $this->destination->resolve(array_merge($favorites, $recent));
        $result = ['favorites' => [], 'recent' => []];
        $pinned = [];
        foreach (['favorites' => $favorites, 'recent' => $recent] as $section => $rows) {
            foreach ($rows as $row) {
                $key = $row['item_type'] . ':' . $row['reference_key'];
                if (!isset($resolved[$key]) || ($section === 'recent' && isset($pinned[$key]))) {
                    continue;
                }
                $result[$section][] = $resolved[$key];
                if ($section === 'favorites') {
                    $pinned[$key] = true;
                }
            }
        }
        return $result;
    }

    /**
     * Mutate one user's preferences. Serialize concurrent writes with the existing admin row lock.
     *
     * @param int $userId
     * @param string $action
     * @param string $type
     * @param string $reference
     */
    public function change(int $userId, string $action, string $type, string $reference): array
    {
        $options = $this->settings->options();
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $key = ['user_id = ?' => $userId, 'item_type = ?' => $type, 'reference_key = ?' => $reference,
            'context_key = ?' => '',
        ];
        $result = [];
        if ($action === 'pin' && !$options['favorites']) {
            throw new PreferenceException(__('Favorites are disabled.'));
        }
        if (in_array($action, ['open', 'pin'], true)) {
            $resolved = $this->destination->resolve([['item_type' => $type, 'reference_key' => $reference]]);
            $item = $resolved[$type . ':' . $reference] ?? null;
            if (!$item) {
                throw new PreferenceException(__('This destination is no longer available.'));
            }
            if ($action === 'open') {
                $result['url'] = $item['url'];
                if (!$options['recent']) {
                    return $result;
                }
            }
        }
        $db->beginTransaction();
        try {
            $admin = $this->resource->getTableName('admin_user');
            $locked = $db->fetchOne($db->select()->from($admin, ['user_id'])
                ->where('user_id = ?', $userId)->forUpdate(true));
            if (!$locked) {
                throw new PreferenceException(__('Administrator is unavailable.'));
            }
            $db->update($table, ['last_accessed_at' => null], [
                'user_id = ?' => $userId, 'last_accessed_at < ?' => $this->cutoff($options),
            ]);
            $row = null;
            if (in_array($action, ['pin', 'up', 'down'], true)) {
                $row = $db->fetchRow($db->select()->from($table, ['item_id', 'is_favorite'])
                    ->where('user_id = ?', $userId)->where('item_type = ?', $type)
                    ->where('reference_key = ?', $reference)->where('context_key = ?', ''));
            }
            $base = ['user_id' => $userId, 'item_type' => $type, 'reference_key' => $reference, 'context_key' => ''];
            if ($action === 'open' && $options['recent']) {
                $db->insertOnDuplicate(
                    $table,
                    $base + ['last_accessed_at' => gmdate('Y-m-d H:i:s')],
                    ['last_accessed_at']
                );
            } elseif ($action === 'pin' && $options['favorites']) {
                $pins = $this->pins($userId);
                if (empty($row['is_favorite'])) {
                    if (count($pins) >= Settings::MAX_FAVORITES) {
                        throw new PreferenceException(__('You have reached the favorite limit of 50.'));
                    }
                    $position = $pins ? (int) $pins[count($pins) - 1]['sort_order'] + 1 : 1;
                    $db->insertOnDuplicate(
                        $table,
                        $base + ['is_favorite' => 1, 'sort_order' => $position],
                        ['is_favorite', 'sort_order']
                    );
                }
            } elseif ($action === 'unpin') {
                $db->update($table, ['is_favorite' => 0, 'sort_order' => 0], $key);
            } elseif ($action === 'remove') {
                $db->update($table, ['last_accessed_at' => null], $key);
            } elseif ($action === 'clear') {
                $db->update($table, ['last_accessed_at' => null], ['user_id = ?' => $userId]);
            } elseif (in_array($action, ['up', 'down'], true) && $options['favorites']) {
                if ($row && $row['is_favorite']) {
                    $this->movePin($userId, (int) $row['item_id'], $action);
                }
            }
            $recent = $db->fetchCol($db->select()->from($table, ['item_id'])->where('user_id = ?', $userId)
                ->where('last_accessed_at IS NOT NULL')->order(['last_accessed_at DESC', 'item_id DESC'])
                ->limit(Settings::MAX_RECENT));
            $where = ['user_id = ?' => $userId, 'last_accessed_at IS NOT NULL'];
            if ($recent) {
                $where['item_id NOT IN (?)'] = $recent;
            }
            $db->update($table, ['last_accessed_at' => null], $where);
            $db->delete($table, ['user_id = ?' => $userId, 'is_favorite = ?' => 0, 'last_accessed_at IS NULL']);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $result;
    }

    /**
     * Reorder within the locked user's list. Skip unchanged positions to bound writes.
     *
     * @param int $userId
     * @param int $itemId
     * @param string $direction
     */
    private function movePin(int $userId, int $itemId, string $direction): void
    {
        $pins = $this->pins($userId);
        $positions = array_column($pins, 'sort_order', 'item_id');
        $ids = array_keys($positions);
        $index = array_search($itemId, $ids, true);
        if ($index === false) {
            return;
        }
        $other = $index + ($direction === 'up' ? -1 : 1);
        if (!isset($ids[$other])) {
            return;
        }
        [$ids[$index], $ids[$other]] = [$ids[$other], $ids[$index]];
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        foreach ($ids as $position => $id) {
            if ((int) $positions[$id] !== $position + 1) {
                $db->update($table, ['sort_order' => $position + 1], [
                    'user_id = ?' => $userId,
                    'item_id = ?' => $id,
                ]);
            }
        }
    }

    /**
     * Calculate the UTC boundary for visible history.
     *
     * @param array $options
     */
    private function cutoff(array $options): string
    {
        return gmdate('Y-m-d H:i:s', time() - $options['retention'] * 86400);
    }

    /**
     * Load the bounded favorite list in display order.
     *
     * @param int $userId
     */
    private function pins(int $userId): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchAll($db->select()->from($this->resource->getTableName(self::TABLE))
            ->where('user_id = ?', $userId)->where('is_favorite = ?', 1)
            ->order(['sort_order ASC', 'item_id ASC'])->limit(Settings::MAX_FAVORITES));
    }
}
