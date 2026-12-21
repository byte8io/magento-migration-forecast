<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\MigrationForecast\Test\Unit\Model;

use Byte8\MigrationForecast\Model\Classifier;
use Byte8\MigrationForecast\Model\CostModel;
use Byte8\MigrationForecast\Model\Data\Forecast;
use Byte8\MigrationForecast\Model\Data\SchemaChange;
use PHPUnit\Framework\TestCase;

/**
 * The measured figures come from one host: MariaDB 11.4, a 2,000,000-row
 * table at three row widths, 2026-12-07.
 */
class CostModelTest extends TestCase
{
    private const ROWS = 2000000;
    private const MB = 1048576;

    /** Rows, data MB and the seconds a table copy took. */
    private const MEASURED_COPIES = [
        [1984629, 249, 10.5],
        [2062665, 984, 29.3],
        [1954565, 716, 21.7],
    ];

    private Classifier $classifier;

    private CostModel $costModel;

    protected function setUp(): void
    {
        $this->classifier = new Classifier();
        $this->costModel = new CostModel();
    }

    public function testInstantChangeIsFreeRegardlessOfSize(): void
    {
        $change = $this->cost(SchemaChange::KIND_ADD_COLUMN, [], self::ROWS, 716 * self::MB);

        self::assertLessThan(1.0, $change->estSeconds);
        self::assertSame(self::ROWS, $change->rows);
        self::assertNull($change->dataBytes, 'size is not what it costs by');
    }

    public function testTableCopyIsCostedByRowsAndDataSize(): void
    {
        foreach (self::MEASURED_COPIES as [$rows, $megabytes, $measured]) {
            $copy = $this->cost(SchemaChange::KIND_RECREATE_TABLE, [], $rows, $megabytes * self::MB);

            // The same 2M rows took 10 s or 29 s depending on their width. The
            // default rate stays on the safe side: about twice that host.
            self::assertGreaterThan($measured * 1.8, $copy->estSeconds, $megabytes . ' MB');
            self::assertLessThan($measured * 2.3, $copy->estSeconds, $megabytes . ' MB');
            self::assertSame($megabytes * self::MB, $copy->dataBytes);
        }
    }

    public function testHostRatesBringTheCopyToWhatWasMeasured(): void
    {
        // What those three runs work out at: rows / 440k + data MB / 42.
        $onHost = $this->costModel->withRates(null, 440000.0, 42.0);

        foreach (self::MEASURED_COPIES as [$rows, $megabytes, $measured]) {
            $copy = $onHost->cost($this->classify(SchemaChange::KIND_RECREATE_TABLE), $rows, $megabytes * self::MB);

            self::assertEqualsWithDelta($measured, $copy->estSeconds, 1.5, $megabytes . ' MB');
        }
    }

    public function testInPlaceRebuildIsAShareOfACopy(): void
    {
        $copy = $this->cost(SchemaChange::KIND_RECREATE_TABLE, [], 1954565, 716 * self::MB);
        $rebuild = $this->cost(SchemaChange::KIND_DROP_COLUMN, [], 1954565, 716 * self::MB);

        self::assertSame(SchemaChange::ALGORITHM_INPLACE, $rebuild->algorithm);
        self::assertEqualsWithDelta($copy->estSeconds * 0.4, $rebuild->estSeconds, 0.01);
        // Measured 9.0 s and 8.3 s on that table: on the safe side of both, as for copies.
        self::assertGreaterThan(9.0 * 1.8, $rebuild->estSeconds);
        self::assertLessThan(8.3 * 2.3, $rebuild->estSeconds);
    }

    public function testIndexBuildIsCostedByRowsWhateverTheRowWidth(): void
    {
        // Measured 6.3 s on the 249 MB table and 4.2 s on the 716 MB one.
        foreach ([249, 716] as $megabytes) {
            $index = $this->cost(SchemaChange::KIND_ADD_INDEX, [], self::ROWS, $megabytes * self::MB);

            self::assertEqualsWithDelta(10.0, $index->estSeconds, 0.01);
            self::assertNull($index->dataBytes);
        }
    }

    public function testUnknownDataSizeAssumesARowWidth(): void
    {
        // 2M rows at 400 bytes each: 10 s for the rows plus 38.1 s for 763 MB.
        self::assertEqualsWithDelta(
            48.15,
            $this->cost(SchemaChange::KIND_RECREATE_TABLE, [], self::ROWS, null)->estSeconds,
            0.01
        );
    }

    public function testSmallTablesCostNextToNothing(): void
    {
        self::assertSame(0.2, $this->cost(SchemaChange::KIND_ADD_INDEX, [], 87, 16384)->estSeconds);
        self::assertSame(0.2, $this->cost(SchemaChange::KIND_DROP_COLUMN, [], 87, 16384)->estSeconds);
        self::assertSame(0.2, $this->cost(SchemaChange::KIND_RECREATE_TABLE, [], 87, 16384)->estSeconds);
    }

    public function testUnknownRowsFallBackToClassDefaults(): void
    {
        self::assertSame(5.0, $this->cost(SchemaChange::KIND_ADD_INDEX, [], null)->estSeconds);
        self::assertSame(15.0, $this->cost(SchemaChange::KIND_RECREATE_TABLE, [], null)->estSeconds);
        self::assertSame(6.0, $this->cost(SchemaChange::KIND_DROP_COLUMN, [], null)->estSeconds);
    }

    public function testRatesAreOverridablePerHost(): void
    {
        $fast = $this->costModel->withRates(1000000.0, null);
        $index = $fast->cost($this->classify(SchemaChange::KIND_ADD_INDEX), self::ROWS);

        self::assertEqualsWithDelta(2.0, $index->estSeconds, 0.01);
        // A rate that was not given stays at its default.
        self::assertEqualsWithDelta(
            48.15,
            $fast->cost($this->classify(SchemaChange::KIND_RECREATE_TABLE), self::ROWS)->estSeconds,
            0.01
        );
        // The original instance is untouched.
        self::assertEqualsWithDelta(10.0, $this->cost(SchemaChange::KIND_ADD_INDEX, [], self::ROWS)->estSeconds, 0.01);
    }

    public function testSeveralChangesToOneTableCostOneRewrite(): void
    {
        $bytes = 716 * self::MB;
        $changes = $this->costModel->mergeTable([
            $this->cost(SchemaChange::KIND_ADD_COLUMN, [], self::ROWS, $bytes),      // instant
            $this->cost(SchemaChange::KIND_DROP_COLUMN, [], self::ROWS, $bytes),     // in-place rebuild
            $this->cost(SchemaChange::KIND_RECREATE_TABLE, [], self::ROWS, $bytes),  // copy
            $this->cost(SchemaChange::KIND_ADD_INDEX, [], self::ROWS, $bytes),       // built by the copy
        ]);
        $copySeconds = self::ROWS / 200000 + 716 / 20;

        self::assertSame([false, true, false, true], array_column($this->toArrays($changes), 'merged'));
        self::assertSame(0.0, $changes[1]->estSeconds);
        self::assertSame(0.0, $changes[3]->estSeconds);
        self::assertNull($changes[1]->dataBytes);
        // The heavier rewrite is the statement; the instant change keeps its token cost.
        self::assertEqualsWithDelta($copySeconds, $changes[2]->estSeconds, 0.01);
        self::assertEqualsWithDelta($copySeconds + 0.1, $this->sum($changes), 0.01);
    }

    public function testIndexesOnATableThatIsNotRewrittenAreEachBuilt(): void
    {
        $changes = [
            $this->cost(SchemaChange::KIND_ADD_INDEX, [], self::ROWS),
            $this->cost(SchemaChange::KIND_ADD_INDEX, [], self::ROWS),
        ];

        self::assertSame($changes, $this->costModel->mergeTable($changes));
        self::assertEqualsWithDelta(20.0, $this->costModel->tableSeconds($changes), 0.01);
    }

    public function testConstraintsStayCostedBesideARewrite(): void
    {
        $changes = $this->costModel->mergeTable([
            $this->cost(SchemaChange::KIND_RECREATE_TABLE, [], self::ROWS, 716 * self::MB),
            $this->cost(SchemaChange::KIND_ADD_CONSTRAINT, ['element_type' => 'foreign'], self::ROWS),
        ]);

        self::assertFalse($changes[1]->merged);
        self::assertEqualsWithDelta(10.0, $changes[1]->estSeconds, 0.01);
    }

    public function testTableSecondsCountsTheRewriteOnce(): void
    {
        $bytes = 716 * self::MB;
        $changes = [
            $this->cost(SchemaChange::KIND_RECREATE_TABLE, [], self::ROWS, $bytes),
            $this->cost(SchemaChange::KIND_DROP_COLUMN, [], self::ROWS, $bytes),
        ];

        self::assertEqualsWithDelta(self::ROWS / 200000 + 716 / 20, $this->costModel->tableSeconds($changes), 0.01);
    }

    public function testWorkAtDefaultRatesCountsAsUnmeasured(): void
    {
        $changes = fn (CostModel $model): array => $model->mergeTable([
            $model->cost($this->classify(SchemaChange::KIND_RECREATE_TABLE), self::ROWS, 249 * self::MB),
            $model->cost($this->classify(SchemaChange::KIND_ADD_COLUMN), self::ROWS, 249 * self::MB),
            $model->cost($this->classify(SchemaChange::KIND_ADD_INDEX), self::ROWS, 249 * self::MB),
        ]);

        // The copy only: the index is merged into it and the new column is not row-sized.
        self::assertEqualsWithDelta(22.45, $this->costModel->unmeasuredSeconds($changes($this->costModel)), 0.01);

        $copyMeasured = $this->costModel->withRates(null, 440000.0, 42.0);
        self::assertSame(0.0, $copyMeasured->unmeasuredSeconds($changes($copyMeasured)));

        // An index rate says nothing about how fast this host copies a table.
        $indexMeasured = $this->costModel->withRates(400000.0, null);
        self::assertEqualsWithDelta(22.45, $indexMeasured->unmeasuredSeconds($changes($indexMeasured)), 0.01);
    }

    public function testConfidenceFollowsWhatIsKnownAboutTheHost(): void
    {
        self::assertSame(Forecast::CONFIDENCE_HIGH, $this->costModel->confidence(false, false, 0.0));
        self::assertSame(Forecast::CONFIDENCE_HIGH, $this->costModel->confidence(false, false, 4.9));
        // A 39.7 s copy estimate labelled "high" took about 10.5 s.
        self::assertSame(Forecast::CONFIDENCE_MEDIUM, $this->costModel->confidence(false, false, 39.7));
        self::assertSame(Forecast::CONFIDENCE_MEDIUM, $this->costModel->confidence(false, true, 0.0));
        self::assertSame(Forecast::CONFIDENCE_LOW, $this->costModel->confidence(true, false, 0.0));
    }

    public function testTheChangeRecordCarriesDataSizeAndTheMergedMarker(): void
    {
        $record = $this->cost(SchemaChange::KIND_RECREATE_TABLE, [], self::ROWS, 716 * self::MB)->toArray();

        self::assertSame(716 * self::MB, $record['data_bytes']);
        self::assertFalse($record['merged']);
        self::assertSame(45.8, $record['est_secs']);
    }

    private function classify(string $kind, array $context = []): SchemaChange
    {
        return $this->classifier->classify('acme_widget', $kind, 'thing', $context);
    }

    private function cost(string $kind, array $context, ?int $rows, ?int $dataBytes = null): SchemaChange
    {
        return $this->costModel->cost($this->classify($kind, $context), $rows, $dataBytes);
    }

    /**
     * @param SchemaChange[] $changes
     * @return array<int, array<string, mixed>>
     */
    private function toArrays(array $changes): array
    {
        return array_map(static fn (SchemaChange $change): array => $change->toArray(), $changes);
    }

    /**
     * @param SchemaChange[] $changes
     */
    private function sum(array $changes): float
    {
        return array_sum(array_map(static fn (SchemaChange $change): float => $change->estSeconds, $changes));
    }
}
