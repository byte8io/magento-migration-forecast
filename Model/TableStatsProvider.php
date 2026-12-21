<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\MigrationForecast\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Approximate table sizes from information_schema.
 *
 * Best-effort by design: any failure yields no stats and the cost model falls
 * back to its per-class defaults.
 */
class TableStatsProvider
{
    /**
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param array<string, string[]> $tablesByResource resource name => table names
     * @return array<string, array{rows: int, bytes: int, data_bytes: int|null, collation: string,
     *     row_format: string}> keyed by table name; data_bytes is the rows without secondary indexes
     */
    public function getStats(array $tablesByResource): array
    {
        $stats = [];
        foreach ($tablesByResource as $resource => $tables) {
            if (!$tables) {
                continue;
            }
            try {
                $connection = $this->resourceConnection->getConnection(
                    $resource ?: ResourceConnection::DEFAULT_CONNECTION
                );
                $rows = $connection->fetchAll(
                    'SELECT TABLE_NAME AS name, TABLE_ROWS AS row_count,'
                    . ' DATA_LENGTH + INDEX_LENGTH AS bytes, DATA_LENGTH AS data_bytes,'
                    . ' TABLE_COLLATION AS collation,'
                    . ' ROW_FORMAT AS row_format'
                    . ' FROM information_schema.TABLES'
                    . ' WHERE TABLE_SCHEMA = DATABASE() AND '
                    . $connection->quoteInto('TABLE_NAME IN (?)', array_values(array_unique($tables)))
                );
            } catch (\Throwable $e) {
                continue;
            }
            foreach ($rows as $row) {
                $stats[(string) $row['name']] = [
                    'rows' => (int) $row['row_count'],
                    'bytes' => (int) $row['bytes'],
                    'data_bytes' => $row['data_bytes'] === null ? null : (int) $row['data_bytes'],
                    'collation' => (string) $row['collation'],
                    'row_format' => (string) $row['row_format'],
                ];
            }
        }

        return $stats;
    }

    /**
     * Server version and, on MariaDB, which instant column changes are allowed.
     *
     * @param string $resource
     * @return array{server_version: string, instant_column_allowed: string|null}
     */
    public function getServerInfo(string $resource): array
    {
        $info = ['server_version' => '', 'instant_column_allowed' => null];
        try {
            $connection = $this->resourceConnection->getConnection(
                $resource ?: ResourceConnection::DEFAULT_CONNECTION
            );
            $info['server_version'] = (string) $connection->fetchOne('SELECT VERSION()');
            if (stripos($info['server_version'], 'mariadb') !== false) {
                $info['instant_column_allowed'] = (string) $connection->fetchOne(
                    'SELECT @@GLOBAL.innodb_instant_alter_column_allowed'
                );
            }
        } catch (\Throwable $e) {
            // Unknown server: the classifier falls back to the slower class.
            return $info;
        }

        return $info;
    }
}
