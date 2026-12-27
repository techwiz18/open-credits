<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Unit;

use OpenCredits\Credits\Service\Earning;
use OpenCredits\Credits\Service\EarningContext;
use OpenCredits\Credits\Service\Ledger;
use PHPUnit\Framework\TestCase;

/**
 * The earning module's award decision chain with stub collaborators: context
 * defaults, visibility/first-post, scope, daily limits, dedupe, locked-row
 * award request (inflation flag), and alert dispatch.
 */
class EarningModuleTest extends TestCase
{
    public function testContextDefaultsToVisibleAndNotFirstPost(): void
    {
        $context = new EarningContext('post', 7);

        $this->assertSame('post', $context->trigger);
        $this->assertSame(7, $context->userId);
        $this->assertSame(0, $context->contentId);
        $this->assertSame('', $context->contentType);
        $this->assertSame(0, $context->nodeId);
        $this->assertSame([], $context->userGroupIds);
        $this->assertNull($context->dedupeKey);
        $this->assertTrue($context->isVisible);
        $this->assertFalse($context->isFirstPost);

        $raw = new EarningContext('post', 7, 42, 'post', 3, [2, 3], 'post:42', false, true);
        $this->assertSame(42, $raw->contentId);
        $this->assertSame('post', $raw->contentType);
        $this->assertSame(3, $raw->nodeId);
        $this->assertSame([2, 3], $raw->userGroupIds);
        $this->assertSame('post:42', $raw->dedupeKey);
        $this->assertFalse($raw->isVisible);
        $this->assertTrue($raw->isFirstPost);
    }

    public function testContextCarriesRawEventFacts(): void
    {
        $default = new EarningContext('thread', 7);
        $this->assertTrue($default->isInsert);
        $this->assertFalse($default->wasVisible);
        $this->assertTrue($default->isCounted);
        $this->assertFalse($default->isSelfReaction);

        $update = new EarningContext('thread', 7, isInsert: false, wasVisible: true);
        $this->assertFalse($update->isInsert);
        $this->assertTrue($update->wasVisible);
    }

    public function testRawEventFactsGateTheAward(): void
    {
        $cases = [
            'visible insert' => [new EarningContext('thread', 7), true],
            'hidden insert' => [new EarningContext('thread', 7, isVisible: false), false],
            'thread visibility transition' => [new EarningContext('thread', 7, isInsert: false, wasVisible: false), true],
            'thread visible resave' => [new EarningContext('thread', 7, isInsert: false, wasVisible: true), false],
            'post visibility transition' => [new EarningContext('post', 7, isInsert: false, wasVisible: false), true],
            'post visible resave' => [new EarningContext('post', 7, isInsert: false, wasVisible: true), false],
            'reaction insert counted' => [new EarningContext('reaction_received', 7, isCounted: true), true],
            'reaction uncounted' => [new EarningContext('reaction_received', 7, isCounted: false), false],
            'self reaction' => [new EarningContext('reaction_received', 7, isSelfReaction: true), false],
            'reaction update' => [new EarningContext('reaction_received', 7, isInsert: false), false],
            'register insert' => [new EarningContext('register', 7), true],
            'register update' => [new EarningContext('register', 7, isInsert: false), false],
        ];
        foreach ($cases as $label => [$context, $expected]) {
            $recorder = new EarningTestRecorder();
            $earning = $this->makeEarning(
                new EarningTestDb(),
                $recorder,
                function (): array {
                    return [$this->row()];
                }
            );
            $this->assertSame($expected, $earning->award($context), $label);
            $this->assertCount($expected ? 1 : 0, $recorder->applied, $label);
        }
    }

    public function testHiddenAndFirstPostContextsSkipTheWholeChain(): void
    {
        $db = new EarningTestDb();
        $recorder = new EarningTestRecorder();
        $rowsRead = 0;
        $earning = $this->makeEarning($db, $recorder, function () use (&$rowsRead): array {
            $rowsRead++;
            return [$this->row()];
        });

        $this->assertFalse($earning->award(new EarningContext('post', 7, isVisible: false)));
        $this->assertFalse($earning->award(new EarningContext('post', 7, isFirstPost: true)));
        $this->assertSame(2, $rowsRead, 'Events are still looked up, then refused by scope.');
        $this->assertSame([], $recorder->applied);
        $this->assertSame([], $recorder->alerts);
        $this->assertSame([], $db->reads);
    }

    public function testScopedRowAppliesWithContextNodeAndEarnerGroups(): void
    {
        $row = $this->row([
            'forum_ids' => '5',
            'usergroup_ids' => '[3]',
            'max_per_day' => 0,
            'send_alert' => 1,
        ]);
        $db = new EarningTestDb();
        $recorder = new EarningTestRecorder();
        $app = new EarningTestApp();
        $app->user = new EarningTestUser();
        $earning = $this->makeEarning($db, $recorder, function () use ($row): array {
            return [$row];
        }, $app);

        // Wrong node refuses; matching node with the earner's loaded group pays.
        $this->assertFalse($earning->award(new EarningContext('post', 7, nodeId: 9)));
        $this->assertTrue($earning->award(new EarningContext('post', 7, nodeId: 5)));
        $this->assertCount(1, $recorder->applied);
        $this->assertSame(7, $recorder->applied[0]['args'][0]);
        $this->assertSame(1, $recorder->applied[0]['args'][1]);
        $this->assertSame(10.0, $recorder->applied[0]['args'][2]);
        $this->assertSame('post', $recorder->applied[0]['args'][3]);
        $this->assertSame(0, $recorder->applied[0]['args'][4]);
        $this->assertSame('', $recorder->applied[0]['args'][5]);
        $this->assertSame('', $recorder->applied[0]['args'][6]);
        $this->assertTrue($recorder->applied[0]['args'][7], 'Awards always request the inflation clamp.');
        $this->assertCount(1, $recorder->alerts);
        $this->assertSame([7, $row, 'post', 4.0], $recorder->alerts[0]);

        // Explicit context groups also satisfy scope without the app lookup.
        $explicit = $this->makeEarning($db, $recorder, function () use ($row): array {
            return [$row];
        });
        $this->assertTrue($explicit->award(new EarningContext('post', 7, nodeId: 5, userGroupIds: [3])));
    }

    public function testDailyLimitAndDedupeSkipBeforeTheAwardWrite(): void
    {
        $row = $this->row(['max_per_day' => 1]);
        $db = new EarningTestDb();
        $db->results['COUNT(*) FROM xf_oc_transaction WHERE user_id = ? AND currency_id = ?'] = 1;
        $recorder = new EarningTestRecorder();
        $earning = $this->makeEarning($db, $recorder, function () use ($row): array {
            return [$row];
        });

        $this->assertFalse($earning->award(new EarningContext('post', 7)));
        $this->assertSame([], $recorder->applied, 'At the daily cap no award write runs.');
        $this->assertSame(86400, $db->reads[0][1][2], 'The cap counts from the injected day start.');
        $this->assertSame(Ledger::NOTE_BACKFILL, $db->reads[0][1][3], 'Backfill rows do not consume the cap.');

        $db->results = ['note = ?' => 1];
        $dedupe = $this->makeEarning($db, $recorder, function () use ($row): array {
            return [$row];
        });
        $this->assertFalse($dedupe->award(new EarningContext('post', 7, dedupeKey: 'reaction:9')));
        $this->assertSame([], $recorder->applied, 'A used dedupe key skips the award write.');
    }

    public function testRefusedAwardReturnsFalseWithoutAlert(): void
    {
        $row = $this->row(['send_alert' => 1]);
        $db = new EarningTestDb();
        $recorder = new EarningTestRecorder();
        $earning = $this->makeEarning($db, $recorder, function () use ($row): array {
            return [$row];
        }, null, static function (): ?float {
            return null;
        });

        $this->assertFalse($earning->award(new EarningContext('post', 7)));
        $this->assertSame([], $recorder->alerts, 'A refused award (locked-row standing) sends no alert.');
    }

    public function testNonPositiveUserDoesNotReadEvents(): void
    {
        $db = new EarningTestDb();
        $recorder = new EarningTestRecorder();
        $reads = 0;
        $earning = $this->makeEarning($db, $recorder, function () use (&$reads): array {
            $reads++;
            return [$this->row()];
        });

        $this->assertFalse($earning->award(new EarningContext('post', 0)));
        $this->assertSame(0, $reads);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function row(array $overrides = []): array
    {
        return $overrides + [
            'currency_id' => 1,
            'amount' => 10.00,
            'max_per_day' => 0,
            'send_alert' => 1,
            'forum_ids' => null,
            'usergroup_ids' => null,
        ];
    }

    private function makeEarning(
        EarningTestDb $db,
        EarningTestRecorder $recorder,
        callable $eventRows,
        ?EarningTestApp $app = null,
        ?callable $applyAward = null
    ): Earning {
        $app = $app ?? new EarningTestApp();
        $applyAward = $applyAward ?? static function (
            int $userId,
            int $currencyId,
            float $amount,
            string $trigger,
            int $contentId,
            string $note,
            string $contentType,
            bool $respectInflation
        ) use ($recorder): float {
            $recorder->applied[] = [
                'args' => [$userId, $currencyId, $amount, $trigger, $contentId, $note, $contentType, $respectInflation],
            ];
            return 4.0;
        };

        return new Earning(
            $db,
            $app,
            $eventRows,
            $applyAward,
            static function (int $userId, array $row, string $trigger, float $credited) use ($recorder): void {
                $recorder->alerts[] = [$userId, $row, $trigger, $credited];
            },
            static function (): int {
                return 86400;
            }
        );
    }
}

class EarningTestRecorder
{
    /** @var array<int, array{args: array<int, mixed>}> */
    public array $applied = [];

    /** @var array<int, array<int, mixed>> */
    public array $alerts = [];
}

class EarningTestDb
{
    /** @var array<int, array{0: string, 1: array<int, mixed>}> */
    public array $reads = [];

    /** @var array<string, mixed> */
    public array $results = [];

    /**
     * @param array<int, mixed> $params
     * @return mixed
     */
    public function fetchOne($sql, array $params = [])
    {
        $this->reads[] = [(string)$sql, $params];
        foreach ($this->results as $needle => $value) {
            if (strpos((string)$sql, (string)$needle) !== false) {
                return $value;
            }
        }
        return 0;
    }
}

class EarningTestApp
{
    /** @var mixed */
    public $user;

    public function em()
    {
        return $this;
    }

    /** @return mixed */
    public function find($entity, $id)
    {
        return $this->user;
    }
}

class EarningTestUser
{
    /** @var int */
    public $user_group_id = 2;

    /** @var int[] */
    public $secondary_group_ids = [3];
}
