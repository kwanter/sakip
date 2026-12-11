<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Event\Telemetry\HRTime;
use PHPUnit\Framework\TestCase;
use Tests\Support\FeatureSuiteSetupTimingExtension;

final class FeatureSuiteSetupTimingExtensionTest extends TestCase
{
    public function test_records_preparation_full_lifecycle_and_class_suite_startup_durations(): void
    {
        $extension = new FeatureSuiteSetupTimingExtension;
        $className = 'Tests\\Feature\\SampleFeatureTest';
        $testId = $className.'::test_example';

        $extension->recordTestSuiteStarted($className, $this->timeAt(10_000_000_000));
        $extension->recordPreparationStarted(
            $testId,
            $className,
            'Tests\\TestCase',
            $this->timeAt(10_000_000_100),
        );
        $extension->recordPrepared($testId, $this->timeAt(10_000_000_400));
        $extension->recordFinished($testId, $this->timeAt(10_000_000_900));

        $rows = $extension->records();
        $classRow = $this->rowFor($rows, 'class_suite_startup', $className);
        $testRow = $this->rowFor($rows, 'test', $testId);

        $this->assertSame('complete', $classRow['status']);
        $this->assertSame(100, $classRow['duration_nanoseconds']);
        $this->assertSame('complete', $testRow['status']);
        $this->assertSame('Tests\\TestCase', $testRow['harness_base_class']);
        $this->assertSame(300, $testRow['preparation_duration_nanoseconds']);
        $this->assertSame(800, $testRow['full_lifecycle_duration_nanoseconds']);
        $this->assertSame(500, $testRow['post_preparation_duration_nanoseconds']);
    }

    public function test_marks_missing_and_out_of_order_event_pairs_as_incomplete(): void
    {
        $extension = new FeatureSuiteSetupTimingExtension;
        $missingStartId = 'Tests\\Feature\\MissingStartTest::test_example';

        $extension->recordPrepared($missingStartId, $this->timeAt(5_000_000_000));

        $outOfOrderClass = 'Tests\\Feature\\OutOfOrderTest';
        $outOfOrderId = $outOfOrderClass.'::test_example';
        $extension->recordTestSuiteStarted($outOfOrderClass, $this->timeAt(10_000_000_000));
        $extension->recordPreparationStarted(
            $outOfOrderId,
            $outOfOrderClass,
            'Tests\\TestCase',
            $this->timeAt(10_000_000_100),
        );
        $extension->recordPrepared($outOfOrderId, $this->timeAt(10_000_000_050));

        $rows = $extension->records();
        $missingStartRow = $this->rowFor($rows, 'test', $missingStartId);
        $outOfOrderRow = $this->rowFor($rows, 'test', $outOfOrderId);

        $this->assertSame('incomplete', $missingStartRow['status']);
        $this->assertSame('missing_preparation_started', $missingStartRow['reason']);
        $this->assertSame('incomplete', $outOfOrderRow['status']);
        $this->assertSame('out_of_order_prepared', $outOfOrderRow['reason']);
    }

    public function test_marks_open_event_pairs_incomplete_when_finalized(): void
    {
        $extension = new FeatureSuiteSetupTimingExtension;
        $className = 'Tests\\Feature\\OpenEventPairTest';
        $missingPreparedId = $className.'::test_missing_prepared';
        $missingFinishedId = $className.'::test_missing_finished';

        $extension->recordTestSuiteStarted($className, $this->timeAt(20_000_000_000));
        $extension->recordPreparationStarted(
            $missingPreparedId,
            $className,
            'Tests\\TestCase',
            $this->timeAt(20_000_000_100),
        );
        $extension->recordPreparationStarted(
            $missingFinishedId,
            $className,
            'Tests\\TestCase',
            $this->timeAt(20_000_000_200),
        );
        $extension->recordPrepared($missingFinishedId, $this->timeAt(20_000_000_300));
        $extension->finalize();

        $rows = $extension->records();

        $this->assertSame(
            'missing_prepared',
            $this->rowFor($rows, 'test', $missingPreparedId)['reason'],
        );
        $this->assertSame(
            'missing_finished',
            $this->rowFor($rows, 'test', $missingFinishedId)['reason'],
        );
    }

    public function test_writes_structured_jsonl_rows_to_the_configured_path(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'feature-suite-setup-');
        $this->assertNotFalse($path);

        try {
            $extension = new FeatureSuiteSetupTimingExtension($path);
            $className = 'Tests\\Feature\\OutputTest';
            $testId = $className.'::test_example';

            $extension->recordTestSuiteStarted($className, $this->timeAt(30_000_000_000));
            $extension->recordPreparationStarted(
                $testId,
                $className,
                'Tests\\TestCase',
                $this->timeAt(30_000_000_100),
            );
            $extension->recordPrepared($testId, $this->timeAt(30_000_000_200));
            $extension->recordFinished($testId, $this->timeAt(30_000_000_300));
            $extension->flush();

            $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

            $this->assertNotFalse($lines);
            $this->assertCount(2, $lines);
            $this->assertSame('class_suite_startup', json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR)['record_type']);
            $this->assertSame($testId, json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR)['test_id']);
        } finally {
            unlink($path);
        }
    }

    private function rowFor(array $rows, string $recordType, string $identifier): array
    {
        foreach ($rows as $row) {
            $rowIdentifier = $recordType === 'test' ? ($row['test_id'] ?? null) : ($row['test_class'] ?? null);

            if ($row['record_type'] === $recordType && $rowIdentifier === $identifier) {
                return $row;
            }
        }

        $this->fail("No {$recordType} timing row found for {$identifier}.");
    }

    private function timeAt(int $nanoseconds): HRTime
    {
        return HRTime::fromSecondsAndNanoseconds(
            intdiv($nanoseconds, 1_000_000_000),
            $nanoseconds % 1_000_000_000,
        );
    }
}
