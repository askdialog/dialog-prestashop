<?php
/**
 * 2026 Dialog
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade PrestaShop to newer
 * versions in the future. If you wish to customize PrestaShop for your
 * needs please refer to http://www.prestashop.com for more information.
 *
 * @author    Axel Paillaud <contact@axelweb.fr>
 * @copyright 2026 Dialog
 * @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */

namespace Dialog\AskDialog\Repository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The product bulk operations of each shop: what Dialog asked for, and how far the export went
 *
 * Several requests write here while one exports, so every change of an operation is a single
 * statement that only applies while the operation is in progress: a call that was replaced in the
 * meantime can neither revive its operation nor call it a success.
 */
class ProductBulkRepository extends AbstractRepository
{
    public const TABLE = 'askdialog_product_bulk';

    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED = 'failed';

    /** Dialog gives a run one hour; the rest is for whoever looks into a past export */
    private const DAYS_KEPT = 30;

    public static function createTableSql(): string
    {
        return 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::TABLE . '` (
            `operation_id` char(32) CHARACTER SET ascii NOT NULL,
            `id_shop` int(10) unsigned NOT NULL,
            `run_id` char(36) CHARACTER SET ascii NOT NULL,
            `attempt_id` char(36) CHARACTER SET ascii NOT NULL,
            `pricing_contexts` text NOT NULL,
            `status` enum(\'in_progress\',\'success\',\'failed\') NOT NULL DEFAULT \'in_progress\',
            `total_products` int(10) unsigned NOT NULL,
            `products` int(10) unsigned NOT NULL DEFAULT 0,
            `last_id` int(10) unsigned NOT NULL DEFAULT 0,
            `bytes` bigint(20) unsigned NOT NULL DEFAULT 0,
            `is_written` tinyint(1) unsigned NOT NULL DEFAULT 0,
            `failures` tinyint(3) unsigned NOT NULL DEFAULT 0,
            `message` text DEFAULT NULL,
            `date_add` datetime NOT NULL,
            `date_upd` datetime NOT NULL,
            PRIMARY KEY (`operation_id`),
            KEY `idx_shop_status` (`id_shop`, `status`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4;';
    }

    /**
     * An upgrade that could not create the table does not run again: the first bulk repairs it. The
     * table is looked for first, since a host may have taken the right to create one away.
     */
    public function createMissingTable(): void
    {
        $exists = $this->getDb()->getValue('SELECT 1 FROM information_schema.tables'
            . ' WHERE table_schema = DATABASE() AND table_name = \'' . pSQL($this->getPrefix() . self::TABLE) . '\'', false);
        if (!$exists) {
            $this->write(self::createTableSql());
        }
    }

    /**
     * @return array<string, mixed>|null null when the shop has no such operation
     */
    public function find(int $idShop, string $operationId): ?array
    {
        // Never PrestaShop's query cache: another request may have just moved the operation
        $rows = $this->getDb()->executeS(
            'SELECT * FROM `' . $this->getPrefix() . self::TABLE . '`'
            . ' WHERE `operation_id` = \'' . pSQL($operationId) . '\' AND `id_shop` = ' . $idShop,
            true,
            false
        );
        if (!is_array($rows)) {
            throw new \RuntimeException('Query failed: ' . $this->getDb()->getMsgError());
        }
        if (empty($rows)) {
            return null;
        }

        $operation = $rows[0];
        foreach (['id_shop', 'total_products', 'products', 'last_id', 'bytes', 'is_written', 'failures'] as $column) {
            $operation[$column] = (int) $operation[$column];
        }
        $operation['pricing_contexts'] = json_decode($operation['pricing_contexts'], true);

        return $operation;
    }

    /**
     * Records an operation, unless a concurrent request just did
     *
     * @param array<int, array{shopId: int, country: string}> $pricingContexts
     */
    public function create(int $idShop, string $operationId, string $runId, string $attemptId, array $pricingContexts, int $totalProducts): void
    {
        $now = date('Y-m-d H:i:s');
        $this->write('DELETE FROM `' . $this->getPrefix() . self::TABLE . '`'
            . ' WHERE `date_upd` < \'' . date('Y-m-d H:i:s', time() - self::DAYS_KEPT * 86400) . '\'');
        $this->write('INSERT IGNORE INTO `' . $this->getPrefix() . self::TABLE . '`'
            . ' (`operation_id`, `id_shop`, `run_id`, `attempt_id`, `pricing_contexts`, `total_products`, `date_add`, `date_upd`)'
            . ' VALUES (\'' . pSQL($operationId) . '\', ' . $idShop . ', \'' . pSQL($runId) . '\', \'' . pSQL($attemptId) . '\','
            . ' \'' . pSQL(json_encode($pricingContexts)) . '\', ' . $totalProducts . ', \'' . $now . '\', \'' . $now . '\')');
    }

    /**
     * Ends the other operations of the shop. One that is being worked on stops at its next batch.
     */
    public function replaceOthers(int $idShop, string $operationId): void
    {
        $this->write('UPDATE `' . $this->getPrefix() . self::TABLE . '`'
            . ' SET `status` = \'' . self::STATUS_FAILED . '\', `message` = \'Replaced by another attempt\', `date_upd` = \'' . date('Y-m-d H:i:s') . '\''
            . ' WHERE `id_shop` = ' . $idShop . ' AND `status` = \'' . self::STATUS_IN_PROGRESS . '\''
            . ' AND `operation_id` != \'' . pSQL($operationId) . '\'');
    }

    /**
     * Changes an operation in progress; does nothing to one that ended
     *
     * @param array<string, int|string|null> $fields column => value
     *
     * @return bool whether the operation is still in progress
     */
    public function save(string $operationId, array $fields): bool
    {
        $assignments = ['`date_upd` = \'' . date('Y-m-d H:i:s') . '\''];
        foreach ($fields as $column => $value) {
            $assignments[] = '`' . $column . '` = ' . ($value === null ? 'NULL' : (is_int($value) ? $value : '\'' . pSQL($value, true) . '\''));
        }
        $inProgress = ' WHERE `operation_id` = \'' . pSQL($operationId) . '\' AND `status` = \'' . self::STATUS_IN_PROGRESS . '\'';

        $this->write('UPDATE `' . $this->getPrefix() . self::TABLE . '` SET ' . implode(', ', $assignments) . $inProgress);

        // The number of changed rows would be 0 for an update that writes the same values
        return (bool) $this->getDb()->getValue('SELECT 1 FROM `' . $this->getPrefix() . self::TABLE . '`' . $inProgress, false);
    }

    /**
     * Opens the connection again: many hosts close it when it stays idle for a minute, which reading
     * the file back, waiting for the form or an upload can take
     */
    public function reconnect(): void
    {
        $this->getDb()->disconnect();
        $this->getDb()->connect();
    }

    /** A failed statement throws on PrestaShop 8 and only answers false on 1.7 */
    private function write(string $sql): void
    {
        if (!$this->getDb()->execute($sql)) {
            throw new \RuntimeException('Query failed: ' . $this->getDb()->getMsgError());
        }
    }
}
