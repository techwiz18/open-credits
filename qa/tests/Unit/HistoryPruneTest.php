<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Unit;

use OpenCredits\Credits\Service\HistoryPrune;
use PHPUnit\Framework\TestCase;

/**
 * The prune run's time-limited step, pinned without a database: it accumulates
 * each batch's totals, resumes from the last boundary, and a non-positive
 * cutoff is a no-op.
 */
class HistoryPruneTest extends TestCase
{
    public function testStepStopsAtTheBudgetAndResumesFromItsState(): void
    {
        $prune = $this->prune(100, [
            ['snapshots' => 1, 'deleted' => 50, 'next' => 5000],
            ['snapshots' => 2, 'deleted' => 30, 'next' => null],
        ]);

        // A zero budget still commits one batch, then asks to be resumed.
        $first = $prune->step($prune->start(7), 0);
        $this->assertFalse($first['done']);
        $this->assertSame(50, $first['state']['deleted']);

        $second = $prune->step($first['state'], 0);
        $this->assertTrue($second['done']);
        $this->assertSame(80, $second['state']['deleted']);
        $this->assertSame(3, $second['state']['snapshots']);
        $this->assertSame([[100, 0, 5000], [100, 5000, 5000]], $prune->calls);
    }

    public function testNonPositiveCutoffIsANoOp(): void
    {
        $prune = $this->prune(0, [
            ['snapshots' => 1, 'deleted' => 1, 'next' => null],
        ]);

        $result = $prune->step($prune->start(7), 60);

        $this->assertTrue($result['done']);
        $this->assertSame(0, $result['state']['deleted']);
        $this->assertSame([], $prune->calls, 'No batch runs without a usable cutoff.');
    }

    public function testStepHandsOverEachCommittedBatchBeforeALaterOneFails(): void
    {
        $prune = $this->prune(100, [
            ['snapshots' => 1, 'deleted' => 50, 'next' => 5000],
            new \RuntimeException('lock wait timeout'),
        ]);
        $saved = [];

        try {
            $prune->step($prune->start(7), 60, 5000, static function (array $state) use (&$saved): void {
                $saved[] = $state;
            });
            $this->fail('The failure reaches the caller.');
        } catch (\RuntimeException $e) {
            $this->assertSame('lock wait timeout', $e->getMessage());
        }

        $this->assertSame([['cutoff' => 100, 'next' => 5000, 'snapshots' => 1, 'deleted' => 50]], $saved);
    }

    public function testStepReportsAFailureOnTheFirstBatch(): void
    {
        $prune = $this->prune(100, [new \RuntimeException('lock wait timeout')]);

        $this->expectException(\RuntimeException::class);
        $prune->step($prune->start(7), 60);
    }

    /**
     * @param array<int, array{snapshots: int, deleted: int, next: ?int}|\Throwable> $results
     * @return HistoryPrune&object{calls: array<int, array{int, int, int}>}
     */
    private function prune(int $cutoff, array $results): HistoryPrune
    {
        return new class(null, static function (): int {
            return 0;
        }, $cutoff, $results) extends HistoryPrune {
            public array $calls = [];

            /** @var array<int, array{snapshots: int, deleted: int, next: ?int}|\Throwable> */
            private array $results;

            private int $fixedCutoff;

            /**
             * @param array<int, array{snapshots: int, deleted: int, next: ?int}|\Throwable> $results
             */
            public function __construct($db, callable $dayStart, int $fixedCutoff, array $results)
            {
                parent::__construct($db, $dayStart);
                $this->fixedCutoff = $fixedCutoff;
                $this->results = $results;
            }

            public function cutoff(int $days): int
            {
                return $this->fixedCutoff;
            }

            public function prune(int $cutoff, int $startAfterUserId = 0, int $batchSize = 0): array
            {
                $this->calls[] = [$cutoff, $startAfterUserId, $batchSize];
                $result = array_shift($this->results)
                    ?? ['snapshots' => 0, 'deleted' => 0, 'next' => null];
                if ($result instanceof \Throwable) {
                    throw $result;
                }
                return $result;
            }
        };
    }
}
