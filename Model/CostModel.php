<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\MigrationForecast\Model;

use Byte8\MigrationForecast\Model\Data\Forecast;
use Byte8\MigrationForecast\Model\Data\SchemaChange;

/**
 * Turns classified changes into seconds.
 *
 * What a change costs depends on what the server has to do:
 *
 * - a table copy grows with the row count and with the data size. Measured on
 *   MariaDB 11.4 with 2,000,000 rows: 10.5 s at 249 MB, 21.7 s at 716 MB and
 *   29.3 s at 984 MB. Rows alone do not predict it;
 * - an in-place rebuild took about 40% of a copy of the same table;
 * - an index build grows with the row count, whatever the row width.
 *
 * The default rates are half the speed of the host those figures come from,
 * so a host nobody has measured is over- rather than under-predicted.
 * Override them per host with --inplace-rate, --copy-rate and --copy-mb-rate.
 */
class CostModel
{
    public const DEFAULT_INDEX_ROWS_PER_SEC = 200000.0;
    public const DEFAULT_COPY_ROWS_PER_SEC = 200000.0;
    public const DEFAULT_COPY_MB_PER_SEC = 20.0;

    /** Fixed overhead of the setup:upgrade bootstrap itself. */
    public const BOOTSTRAP_OVERHEAD_SECS = 3.0;

    /**
     * Row-sized work costed at the default rates, estimated at or above this,
     * is a real part of the figure and keeps its confidence below "high".
     */
    public const UNMEASURED_WORK_SECS = 5.0;

    /** An in-place rebuild as a share of a copy of the same table. */
    private const REBUILD_VS_COPY = 0.4;
    /** Row width assumed for a rewrite when the table's data size is unknown. */
    private const ASSUMED_ROW_BYTES = 400.0;
    private const BYTES_PER_MB = 1048576.0;

    private const CHEAP_SECS = 0.1;
    /** Floor for a row-sized change on a tiny table. */
    private const MIN_ROW_SIZED_SECS = 0.2;
    /** Used when the row count is unknown. */
    private const INDEX_DEFAULT_SECS = 5.0;
    private const COPY_DEFAULT_SECS = 15.0;

    /** @var bool Whether the index rate was given for this host. */
    private bool $indexRateFromHost = false;

    /** @var bool Whether a copy rate was given for this host. */
    private bool $copyRateFromHost = false;

    /**
     * @param float $indexRowsPerSec
     * @param float $copyRowsPerSec
     * @param float $copyMbPerSec
     */
    public function __construct(
        private float $indexRowsPerSec = self::DEFAULT_INDEX_ROWS_PER_SEC,
        private float $copyRowsPerSec = self::DEFAULT_COPY_ROWS_PER_SEC,
        private float $copyMbPerSec = self::DEFAULT_COPY_MB_PER_SEC
    ) {
    }

    /**
     * A copy of this model at the host's own rates. Null keeps the default.
     *
     * @param float|null $indexRowsPerSec Rows per second of an index build.
     * @param float|null $copyRowsPerSec Rows per second of a table copy.
     * @param float|null $copyMbPerSec Megabytes of table data per second of a table copy.
     * @return self
     */
    public function withRates(?float $indexRowsPerSec, ?float $copyRowsPerSec, ?float $copyMbPerSec = null): self
    {
        $clone = clone $this;
        if ($indexRowsPerSec !== null) {
            $clone->indexRowsPerSec = max(1.0, $indexRowsPerSec);
            $clone->indexRateFromHost = true;
        }
        if ($copyRowsPerSec !== null) {
            $clone->copyRowsPerSec = max(1.0, $copyRowsPerSec);
            $clone->copyRateFromHost = true;
        }
        if ($copyMbPerSec !== null) {
            $clone->copyMbPerSec = max(0.001, $copyMbPerSec);
            $clone->copyRateFromHost = true;
        }

        return $clone;
    }

    /**
     * Attach the table's size and a duration to a classified change.
     *
     * @param SchemaChange $change
     * @param int|null $rows
     * @param int|null $dataBytes Size of the rows themselves, without secondary indexes.
     * @return SchemaChange
     */
    public function cost(SchemaChange $change, ?int $rows, ?int $dataBytes = null): SchemaChange
    {
        if (!$change->rowScaled) {
            $seconds = self::CHEAP_SECS;
        } elseif (!$change->rebuildsTable) {
            $seconds = $rows === null
                ? self::INDEX_DEFAULT_SECS
                : max(self::MIN_ROW_SIZED_SECS, $rows / $this->indexRowsPerSec);
        } else {
            $share = $change->algorithm === SchemaChange::ALGORITHM_COPY ? 1.0 : self::REBUILD_VS_COPY;
            $seconds = $rows === null
                ? self::COPY_DEFAULT_SECS * $share
                : max(self::MIN_ROW_SIZED_SECS, $this->copySeconds($rows, $dataBytes) * $share);
        }

        return $this->with(
            $change,
            $rows,
            $seconds,
            $change->rowScaled && $change->rebuildsTable ? $dataBytes : null,
            false
        );
    }

    /**
     * All changes to ONE table, as the single ALTER TABLE Magento sends.
     *
     * A table that is copied or rebuilt is rewritten once, however many of its
     * columns change, and that rewrite builds the new indexes too: the
     * heaviest rewrite is costed and the rest are marked merged. Constraints
     * stay costed on their own; foreign keys travel in a separate statement.
     *
     * @param SchemaChange[] $changes Costed changes to one table.
     * @return SchemaChange[] The same changes, in the same order.
     */
    public function mergeTable(array $changes): array
    {
        $rewrite = null;
        foreach ($changes as $index => $change) {
            if ($change->rebuildsTable
                && ($rewrite === null || $change->estSeconds > $changes[$rewrite]->estSeconds)
            ) {
                $rewrite = $index;
            }
        }
        if ($rewrite === null) {
            return $changes;
        }

        foreach ($changes as $index => $change) {
            if ($index !== $rewrite
                && ($change->rebuildsTable || $change->kind === SchemaChange::KIND_ADD_INDEX)
            ) {
                $changes[$index] = $this->with($change, $change->rows, 0.0, null, true);
            }
        }

        return $changes;
    }

    /**
     * Duration of all changes to ONE table.
     *
     * @param SchemaChange[] $changes
     * @return float
     */
    public function tableSeconds(array $changes): float
    {
        $seconds = 0.0;
        foreach ($this->mergeTable($changes) as $change) {
            $seconds += $change->estSeconds;
        }

        return $seconds;
    }

    /**
     * Seconds of row-sized work costed at a default rate, not at one given for this host.
     *
     * @param SchemaChange[] $changes Costed and merged changes.
     * @return float
     */
    public function unmeasuredSeconds(array $changes): float
    {
        $seconds = 0.0;
        foreach ($changes as $change) {
            if (!$change->rowScaled || $change->merged) {
                continue;
            }
            $fromHost = $change->rebuildsTable ? $this->copyRateFromHost : $this->indexRateFromHost;
            $seconds += $fromHost ? 0.0 : $change->estSeconds;
        }

        return $seconds;
    }

    /**
     * How far the DDL figure can be trusted.
     *
     * A 40 s copy estimate at the default rate took about 10 s on the host it
     * was measured on, so a figure that leans on rates nobody measured here
     * stops at "medium".
     *
     * @param bool $schemaUnseen DDL exists that the diff could not see.
     * @param bool $sizeUnknown A row-sized change was costed without the table's size.
     * @param float $unmeasuredSeconds See unmeasuredSeconds().
     * @return string One of Forecast::CONFIDENCE_*.
     */
    public function confidence(bool $schemaUnseen, bool $sizeUnknown, float $unmeasuredSeconds): string
    {
        if ($schemaUnseen) {
            return Forecast::CONFIDENCE_LOW;
        }
        if ($sizeUnknown || $unmeasuredSeconds >= self::UNMEASURED_WORK_SECS) {
            return Forecast::CONFIDENCE_MEDIUM;
        }

        return Forecast::CONFIDENCE_HIGH;
    }

    /**
     * @param int $rows
     * @param int|null $dataBytes
     * @return float
     */
    private function copySeconds(int $rows, ?int $dataBytes): float
    {
        $megabytes = ($dataBytes ?? $rows * self::ASSUMED_ROW_BYTES) / self::BYTES_PER_MB;

        return $rows / $this->copyRowsPerSec + $megabytes / $this->copyMbPerSec;
    }

    /**
     * @param SchemaChange $change
     * @param int|null $rows
     * @param float $seconds
     * @param int|null $dataBytes
     * @param bool $merged
     * @return SchemaChange
     */
    private function with(
        SchemaChange $change,
        ?int $rows,
        float $seconds,
        ?int $dataBytes,
        bool $merged
    ): SchemaChange {
        return new SchemaChange(
            $change->table,
            $change->kind,
            $change->name,
            $change->algorithm,
            $change->rowScaled,
            $change->rebuildsTable,
            $change->blocksWrites,
            $change->note,
            $rows,
            $seconds,
            $dataBytes,
            $merged
        );
    }
}
