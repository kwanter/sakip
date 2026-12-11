<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Telemetry\HRTime;
use PHPUnit\Event\Test\Finished as TestFinished;
use PHPUnit\Event\Test\FinishedSubscriber as TestFinishedSubscriber;
use PHPUnit\Event\Test\PreparationStarted as TestPreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber as TestPreparationStartedSubscriber;
use PHPUnit\Event\Test\Prepared as TestPrepared;
use PHPUnit\Event\Test\PreparedSubscriber as TestPreparedSubscriber;
use PHPUnit\Event\TestRunner\Finished as TestRunnerFinished;
use PHPUnit\Event\TestRunner\FinishedSubscriber as TestRunnerFinishedSubscriber;
use PHPUnit\Event\TestSuite\Started as TestSuiteStarted;
use PHPUnit\Event\TestSuite\StartedSubscriber as TestSuiteStartedSubscriber;
use PHPUnit\Event\TestSuite\TestSuiteForTestClass;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;
use RuntimeException;

final class FeatureSuiteSetupTimingExtension implements Extension
{
    private const OUTPUT_PATH_ENV = 'FEATURE_SUITE_SETUP_TIMING_FILE';

    private array $classSuiteStarts = [];

    private array $classRows = [];

    private array $testStates = [];

    private bool $finalized = false;

    public function __construct(private ?string $outputPath = null) {}

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $this->outputPath ??= getenv(self::OUTPUT_PATH_ENV) ?: null;

        // The opt-in probe is not registered in phpunit.xml; explicit activation requires an output file.
        if ($this->outputPath === null) {
            throw new RuntimeException(self::OUTPUT_PATH_ENV.' must name the JSONL output file.');
        }

        $facade->registerSubscribers(
            new FeatureSuiteSetupTestSuiteStartedSubscriber($this),
            new FeatureSuiteSetupPreparationStartedSubscriber($this),
            new FeatureSuiteSetupPreparedSubscriber($this),
            new FeatureSuiteSetupTestFinishedSubscriber($this),
            new FeatureSuiteSetupRunnerFinishedSubscriber($this),
        );
    }

    public function recordTestSuiteStarted(string $className, HRTime $at): void
    {
        if (isset($this->classSuiteStarts[$className])) {
            return;
        }

        $this->classSuiteStarts[$className] = $at;
        $this->classRows[$className] = [
            'record_type' => 'class_suite_startup',
            'test_class' => $className,
            'status' => 'pending',
            'duration_nanoseconds' => null,
            'reason' => null,
        ];
    }

    public function recordPreparationStarted(
        string $testId,
        string $testClass,
        string $harnessBaseClass,
        HRTime $at,
    ): void {
        $this->completeClassSuiteStartup($testClass, $at);

        if (isset($this->testStates[$testId])) {
            $this->markTimingRowIncomplete($testId, 'duplicate_preparation_started');

            return;
        }

        $this->testStates[$testId] = [
            'test_class' => $testClass,
            'harness_base_class' => $harnessBaseClass,
            'preparation_started' => $at,
            'prepared' => null,
            'finished' => null,
            'status' => 'pending',
            'reason' => null,
        ];
    }

    public function recordPrepared(string $testId, HRTime $at): void
    {
        if (! isset($this->testStates[$testId])) {
            $this->testStates[$testId] = [
                'test_class' => null,
                'harness_base_class' => null,
                'preparation_started' => null,
                'prepared' => null,
                'finished' => null,
                'status' => 'incomplete',
                'reason' => 'missing_preparation_started',
            ];

            return;
        }

        if ($this->testStates[$testId]['status'] !== 'pending') {
            return;
        }

        $start = $this->testStates[$testId]['preparation_started'];

        if (! $start instanceof HRTime) {
            $this->markTimingRowIncomplete($testId, 'missing_preparation_started');

            return;
        }

        if ($this->durationNanoseconds($start, $at) === null) {
            $this->markTimingRowIncomplete($testId, 'out_of_order_prepared');

            return;
        }

        $this->testStates[$testId]['prepared'] = $at;
    }

    public function recordFinished(string $testId, HRTime $at): void
    {
        if (! isset($this->testStates[$testId])) {
            $this->testStates[$testId] = [
                'test_class' => null,
                'harness_base_class' => null,
                'preparation_started' => null,
                'prepared' => null,
                'finished' => null,
                'status' => 'incomplete',
                'reason' => 'missing_preparation_started',
            ];

            return;
        }

        if ($this->testStates[$testId]['status'] !== 'pending') {
            return;
        }

        $start = $this->testStates[$testId]['preparation_started'];
        $prepared = $this->testStates[$testId]['prepared'];

        if (! $start instanceof HRTime) {
            $this->markTimingRowIncomplete($testId, 'missing_preparation_started');

            return;
        }

        if (! $prepared instanceof HRTime) {
            $this->markTimingRowIncomplete($testId, 'missing_prepared');

            return;
        }

        if ($this->durationNanoseconds($start, $at) === null
            || $this->durationNanoseconds($prepared, $at) === null) {
            $this->markTimingRowIncomplete($testId, 'out_of_order_finished');

            return;
        }

        $this->testStates[$testId]['finished'] = $at;
        $this->testStates[$testId]['status'] = 'complete';
    }

    public function finalize(): void
    {
        if ($this->finalized) {
            return;
        }

        foreach ($this->classRows as $className => $row) {
            if ($row['status'] === 'pending') {
                $this->classRows[$className]['status'] = 'incomplete';
                $this->classRows[$className]['reason'] = 'missing_first_preparation_started';
            }
        }

        foreach ($this->testStates as $testId => $state) {
            if ($state['status'] !== 'pending') {
                continue;
            }

            $reason = $state['prepared'] instanceof HRTime ? 'missing_finished' : 'missing_prepared';
            $this->markTimingRowIncomplete($testId, $reason);
        }

        $this->finalized = true;
    }

    public function records(): array
    {
        $rows = array_values($this->classRows);

        foreach ($this->testStates as $testId => $state) {
            $start = $state['preparation_started'];
            $prepared = $state['prepared'];
            $finished = $state['finished'];

            $row = [
                'record_type' => 'test',
                'test_id' => $testId,
                'test_class' => $state['test_class'],
                'harness_base_class' => $state['harness_base_class'],
                'status' => $state['status'],
                'preparation_duration_nanoseconds' => $start instanceof HRTime && $prepared instanceof HRTime
                    ? $this->durationNanoseconds($start, $prepared)
                    : null,
                'full_lifecycle_duration_nanoseconds' => $start instanceof HRTime && $finished instanceof HRTime
                    ? $this->durationNanoseconds($start, $finished)
                    : null,
                'post_preparation_duration_nanoseconds' => $prepared instanceof HRTime && $finished instanceof HRTime
                    ? $this->durationNanoseconds($prepared, $finished)
                    : null,
                'reason' => $state['reason'],
            ];

            $rows[] = $row;
        }

        return $rows;
    }

    public function flush(): void
    {
        if ($this->outputPath === null) {
            throw new RuntimeException(self::OUTPUT_PATH_ENV.' must name the JSONL output file.');
        }

        $this->finalize();
        $lines = array_map(
            static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR),
            $this->records(),
        );
        $contents = $lines === [] ? '' : implode(PHP_EOL, $lines).PHP_EOL;

        if (file_put_contents($this->outputPath, $contents, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write Feature suite timing output to '.$this->outputPath.'.');
        }
    }

    private function completeClassSuiteStartup(string $className, HRTime $firstPreparationStarted): void
    {
        if (isset($this->classRows[$className]) && $this->classRows[$className]['status'] !== 'pending') {
            return;
        }

        if (! isset($this->classSuiteStarts[$className])) {
            $this->classRows[$className] = [
                'record_type' => 'class_suite_startup',
                'test_class' => $className,
                'status' => 'incomplete',
                'duration_nanoseconds' => null,
                'reason' => 'missing_test_suite_started',
            ];

            return;
        }

        $duration = $this->durationNanoseconds($this->classSuiteStarts[$className], $firstPreparationStarted);

        $this->classRows[$className] = [
            'record_type' => 'class_suite_startup',
            'test_class' => $className,
            'status' => $duration === null ? 'incomplete' : 'complete',
            'duration_nanoseconds' => $duration,
            'reason' => $duration === null ? 'out_of_order_class_suite_startup' : null,
        ];
    }

    private function markTimingRowIncomplete(string $testId, string $reason): void
    {
        $this->testStates[$testId]['status'] = 'incomplete';
        $this->testStates[$testId]['reason'] = $reason;
    }

    private function durationNanoseconds(HRTime $start, HRTime $end): ?int
    {
        if ($end->seconds() < $start->seconds()
            || ($end->seconds() === $start->seconds() && $end->nanoseconds() < $start->nanoseconds())) {
            return null;
        }

        return ($end->seconds() - $start->seconds()) * 1_000_000_000
            + $end->nanoseconds()
            - $start->nanoseconds();
    }
}

final readonly class FeatureSuiteSetupTestSuiteStartedSubscriber implements TestSuiteStartedSubscriber
{
    public function __construct(private FeatureSuiteSetupTimingExtension $extension) {}

    public function notify(TestSuiteStarted $event): void
    {
        $suite = $event->testSuite();

        if ($suite instanceof TestSuiteForTestClass) {
            $this->extension->recordTestSuiteStarted($suite->className(), $event->telemetryInfo()->time());
        }
    }
}

final readonly class FeatureSuiteSetupPreparationStartedSubscriber implements TestPreparationStartedSubscriber
{
    public function __construct(private FeatureSuiteSetupTimingExtension $extension) {}

    public function notify(TestPreparationStarted $event): void
    {
        $test = $event->test();

        if (! $test instanceof TestMethod) {
            return;
        }

        $testClass = $test->className();
        $parentClass = get_parent_class($testClass);
        $harnessBaseClass = $parentClass === false ? $testClass : $parentClass;

        // PHPUnit's event ID includes the dataset name; the method name alone would collide.
        $this->extension->recordPreparationStarted(
            $test->id(),
            $testClass,
            $harnessBaseClass,
            $event->telemetryInfo()->time(),
        );
    }
}

final readonly class FeatureSuiteSetupPreparedSubscriber implements TestPreparedSubscriber
{
    public function __construct(private FeatureSuiteSetupTimingExtension $extension) {}

    public function notify(TestPrepared $event): void
    {
        if ($event->test() instanceof TestMethod) {
            $this->extension->recordPrepared($event->test()->id(), $event->telemetryInfo()->time());
        }
    }
}

final readonly class FeatureSuiteSetupTestFinishedSubscriber implements TestFinishedSubscriber
{
    public function __construct(private FeatureSuiteSetupTimingExtension $extension) {}

    public function notify(TestFinished $event): void
    {
        if ($event->test() instanceof TestMethod) {
            $this->extension->recordFinished($event->test()->id(), $event->telemetryInfo()->time());
        }
    }
}

final readonly class FeatureSuiteSetupRunnerFinishedSubscriber implements TestRunnerFinishedSubscriber
{
    public function __construct(private FeatureSuiteSetupTimingExtension $extension) {}

    public function notify(TestRunnerFinished $event): void
    {
        $this->extension->flush();
    }
}
