<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Unit;

use OpenCredits\Credits\Service\EarnAlert;
use OpenCredits\Credits\Service\Earning;
use OpenCredits\Credits\Service\EarningContext;
use OpenCredits\Credits\Service\Ledger;
use PHPUnit\Framework\TestCase;

/**
 * The earning module's award decision chain with stub collaborators: context
 * defaults, raw event facts, scope, daily limits, dedupe, locked-row award
 * request (inflation flag), alert dispatch, and the daily-login flow.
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

    public function testHiddenAndFirstPostEventFactsSkipLimitsAndAward(): void
    {
        $db = new EarningTestDb();
        $recorder = new EarningTestRecorder();
        $earning = $this->makeEarning($db, $recorder, function (): array {
            return [$this->row()];
        });

        $this->assertFalse($earning->award(new EarningContext('post', 7, isVisible: false)));
        $this->assertFalse($earning->award(new EarningContext('post', 7, isFirstPost: true)));
        $this->assertSame([], $recorder->applied);
        $this->assertSame([], $recorder->alerts->sent);
        $this->assertSame(0, $db->reads, 'Refused event facts query neither limits nor the write.');
    }

    public function testScopedRowAppliesWithContextNodeAndEarnerGroups(): void
    {
        $row = $this->row([
            'forum_ids' => '5',
            'usergroup_ids' => '[3]',
            'max_per_day' => 0,
            'send_alert' => 1,
            'decimals' => 3,
            'currency_title' => 'Tokens',
            'currency_prefix' => 'T',
            'currency_suffix' => 'c',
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
        $this->assertCount(1, $recorder->alerts->sent);
        $this->assertSame([
            'userId' => 7,
            'amount' => 4.0,
            'currencyId' => 1,
            'currencyTitle' => 'Tokens',
            'prefix' => 'T',
            'suffix' => 'c',
            'decimals' => 3,
            'trigger' => 'post',
            'sender' => null,
            'reason' => null,
        ], $recorder->alerts->sent[0]);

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
        $db->dailyLimitUsed = 1;
        $recorder = new EarningTestRecorder();
        $earning = $this->makeEarning($db, $recorder, function () use ($row): array {
            return [$row];
        });

        $this->assertFalse($earning->award(new EarningContext('post', 7)));
        $this->assertSame([], $recorder->applied, 'At the daily cap no award write runs.');
        $this->assertSame([], $recorder->alerts->sent);

        $dedupeDb = new EarningTestDb();
        $dedupeDb->dedupeUsed = true;
        $dedupeRecorder = new EarningTestRecorder();
        $dedupe = $this->makeEarning($dedupeDb, $dedupeRecorder, function () use ($row): array {
            return [$row];
        });
        $this->assertFalse($dedupe->award(new EarningContext('post', 7, dedupeKey: 'reaction:9')));
        $this->assertSame([], $dedupeRecorder->applied, 'A used dedupe key skips the award write.');
        $this->assertSame([], $dedupeRecorder->alerts->sent);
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
        $this->assertSame([], $recorder->alerts->sent, 'A refused award (locked-row standing) sends no alert.');
    }

    public function testUnflaggedAwardDoesNotSendAlert(): void
    {
        $row = $this->row(['send_alert' => 0]);
        $recorder = new EarningTestRecorder();
        $earning = $this->makeEarning(
            new EarningTestDb(),
            $recorder,
            function () use ($row): array {
                return [$row];
            }
        );

        $this->assertTrue($earning->award(new EarningContext('post', 7)));
        $this->assertSame([], $recorder->alerts->sent);
    }

    public function testNonPositiveUserDoesNotReadEvents(): void
    {
        foreach ([0, -7] as $userId) {
            $db = new EarningTestDb();
            $recorder = new EarningTestRecorder();
            $reads = 0;
            $earning = $this->makeEarning($db, $recorder, function () use (&$reads): array {
                $reads++;
                return [$this->row()];
            });

            $this->assertFalse($earning->award(new EarningContext('post', $userId)), (string)$userId);
            $this->assertSame(0, $reads, (string)$userId);
        }
    }

    public function testDailyLoginNonPositiveUserDoesNothing(): void
    {
        foreach ([0, -7] as $userId) {
            $db = new DailyLoginTestDb();
            $recorder = new EarningTestRecorder();
            $earning = $this->makeEarning($db, $recorder, static function (): array {
                return [];
            });

            $this->assertFalse($earning->awardDailyLoginIfNeeded($userId), (string)$userId);
            $this->assertSame(0, $db->begins, (string)$userId);
            $this->assertSame([], $db->claimInserts, (string)$userId);
        }
    }

    public function testDailyLoginFastPathSkipsAwardAndClaim(): void
    {
        $db = new DailyLoginTestDb();
        $db->transactionCounts = [1];
        $recorder = new EarningTestRecorder();
        $earning = $this->makeEarning($db, $recorder, function (): array {
            return [$this->row()];
        });

        $this->assertFalse($earning->awardDailyLoginIfNeeded(7), 'A ledger row today skips the fast path.');
        $this->assertSame(0, $db->begins);
        $this->assertSame([], $recorder->applied);

        $claimedDb = new DailyLoginTestDb();
        $claimedDb->claimCount = 1;
        $claimed = $this->makeEarning($claimedDb, $recorder, function (): array {
            return [$this->row()];
        });
        $this->assertFalse($claimed->awardDailyLoginIfNeeded(7), 'A claim marker today skips the fast path.');
        $this->assertSame(0, $claimedDb->begins);
        $this->assertSame([], $recorder->applied);
    }

    public function testDailyLoginStandingAndRegistrationDayComeFromTheLockedRow(): void
    {
        $cases = [
            'banned' => ['valid', true, 1],
            'rejected' => ['rejected', false, 1],
            'disabled' => ['disabled', false, 1],
            'registration day' => ['valid', false, 86400],
        ];
        foreach ($cases as $label => [$state, $banned, $registerDate]) {
            $db = new DailyLoginTestDb();
            $db->lockedUser = [
                'user_id' => 7,
                'user_state' => $state,
                'is_banned' => $banned ? 1 : 0,
                'register_date' => $registerDate,
            ];
            $recorder = new EarningTestRecorder();
            $earning = $this->makeEarning($db, $recorder, function (): array {
                return [$this->row()];
            });

            $this->assertFalse($earning->awardDailyLoginIfNeeded(7), $label);
            $this->assertSame([], $recorder->applied, $label . ' must not attempt the award');
            $this->assertSame([], $db->claimInserts, $label . ' leaves no claim marker');
            $this->assertSame(1, $db->commits, $label . ' commits the read-only transaction');
        }
    }

    public function testDailyLoginEligibleAwardsOnceWithTheLoginContentId(): void
    {
        $db = new DailyLoginTestDb();
        $db->lockedUser = [
            'user_id' => 7,
            'user_state' => 'valid',
            'is_banned' => 0,
            'register_date' => 1,
        ];
        $recorder = new EarningTestRecorder();
        $earning = $this->makeEarning($db, $recorder, function (): array {
            return [$this->row()];
        });

        $this->assertTrue($earning->awardDailyLoginIfNeeded(7));
        $this->assertCount(1, $recorder->applied);
        $this->assertSame(7, $recorder->applied[0]['args'][0]);
        $this->assertSame(1, $recorder->applied[0]['args'][1]);
        $this->assertSame(10.0, $recorder->applied[0]['args'][2]);
        $this->assertSame(Ledger::TRIGGER_DAILY_LOGIN, $recorder->applied[0]['args'][3]);
        $this->assertSame(7, $recorder->applied[0]['args'][4]);
        $this->assertSame([], $db->claimInserts);
        $this->assertSame(1, $db->commits);
    }

    public function testDailyLoginRecheckInsideLockSkipsAward(): void
    {
        $db = new DailyLoginTestDb();
        $db->transactionCounts = [0, 1];
        $db->lockedUser = [
            'user_id' => 7,
            'user_state' => 'valid',
            'is_banned' => 0,
            'register_date' => 1,
        ];
        $recorder = new EarningTestRecorder();
        $earning = $this->makeEarning($db, $recorder, function (): array {
            return [$this->row()];
        });

        $this->assertFalse($earning->awardDailyLoginIfNeeded(7));
        $this->assertSame([], $recorder->applied);
        $this->assertSame([], $db->claimInserts);
        $this->assertSame(1, $db->begins);
        $this->assertSame(1, $db->commits);
    }

    public function testDailyLoginFaucetBoundMarksClaim(): void
    {
        $db = new DailyLoginTestDb();
        $db->lockedUser = [
            'user_id' => 7,
            'user_state' => 'valid',
            'is_banned' => 0,
            'register_date' => 1,
        ];
        $db->balance = 8.0;
        $db->earnedToday = 8.0;
        $recorder = new EarningTestRecorder();
        $earning = $this->makeEarning(
            $db,
            $recorder,
            function (): array {
                return [$this->row()];
            },
            null,
            static function (): ?float {
                return null;
            },
            static function (): int {
                return 1;
            },
            static function (): array {
                return ['faucet' => 8.0];
            }
        );

        $this->assertFalse($earning->awardDailyLoginIfNeeded(7));
        $this->assertSame([[7, 86400]], $db->claimInserts);
        $this->assertSame(1, $db->commits);
    }

    public function testDailyLoginCapBoundLeavesNoMarker(): void
    {
        $db = new DailyLoginTestDb();
        $db->lockedUser = [
            'user_id' => 7,
            'user_state' => 'valid',
            'is_banned' => 0,
            'register_date' => 1,
        ];
        $db->balance = 5.0;
        $recorder = new EarningTestRecorder();
        $earning = $this->makeEarning(
            $db,
            $recorder,
            function (): array {
                return [$this->row()];
            },
            null,
            static function (): ?float {
                return null;
            }
        );

        $this->assertFalse($earning->awardDailyLoginIfNeeded(7));
        $this->assertSame([], $db->claimInserts);
        $this->assertSame(1, $db->commits);
    }

    public function testDailyLoginNoPrimaryEventKeepsFaucetBoundClaimVerdict(): void
    {
        $db = new DailyLoginTestDb();
        $db->lockedUser = [
            'user_id' => 7,
            'user_state' => 'valid',
            'is_banned' => 0,
            'register_date' => 1,
        ];
        $recorder = new EarningTestRecorder();
        $earning = $this->makeEarning(
            $db,
            $recorder,
            function (): array {
                return [$this->row(['currency_id' => 2])];
            },
            null,
            static function (): ?float {
                return null;
            },
            static function (): int {
                return 1;
            },
            static function (): array {
                return ['faucet' => 8.0];
            }
        );

        $this->assertFalse($earning->awardDailyLoginIfNeeded(7));
        $this->assertSame([[7, 86400]], $db->claimInserts);
    }

    public function testDailyLoginRollsBackWhenTheAwardThrows(): void
    {
        $db = new DailyLoginTestDb();
        $db->lockedUser = [
            'user_id' => 7,
            'user_state' => 'valid',
            'is_banned' => 0,
            'register_date' => 1,
        ];
        $recorder = new EarningTestRecorder();
        $earning = $this->makeEarning(
            $db,
            $recorder,
            function (): array {
                return [$this->row()];
            },
            null,
            static function (): ?float {
                throw new \RuntimeException('boom');
            }
        );

        try {
            $earning->awardDailyLoginIfNeeded(7);
            $this->fail('The award exception should propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertSame(0, $db->commits);
        $this->assertSame(1, $db->rollbacks);
        $this->assertSame([], $db->claimInserts);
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
        ?callable $applyAward = null,
        ?callable $primaryCurrencyId = null,
        ?callable $inflationSettings = null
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

        $recorder->alerts = new EarningTestAlerts();

        return new Earning(
            $db,
            $app,
            $eventRows,
            $applyAward,
            $recorder->alerts,
            static function (): int {
                return 86400;
            },
            $primaryCurrencyId ?? static function (): int {
                return 1;
            },
            $inflationSettings ?? static function (): array {
                return ['faucet' => 0.0];
            }
        );
    }
}

class EarningTestRecorder
{
    /** @var array<int, array{args: array<int, mixed>}> */
    public array $applied = [];

    public EarningTestAlerts $alerts;
}

class EarningTestAlerts extends EarnAlert
{
    /** @var array<int, array<string, mixed>> */
    public array $sent = [];

    public function __construct()
    {
    }

    public function send(
        int $userId,
        float $amount,
        int $currencyId,
        string $currencyTitle,
        string $prefix,
        string $suffix,
        int $decimals,
        string $trigger,
        ?\XF\Entity\User $sender = null,
        ?string $reason = null
    ): void {
        $this->sent[] = [
            'userId' => $userId,
            'amount' => $amount,
            'currencyId' => $currencyId,
            'currencyTitle' => $currencyTitle,
            'prefix' => $prefix,
            'suffix' => $suffix,
            'decimals' => $decimals,
            'trigger' => $trigger,
            'sender' => $sender,
            'reason' => $reason,
        ];
    }
}

class EarningTestDb
{
    /** How many limit/dedupe lookups the fake has been asked for. */
    public int $reads = 0;

    /** Stub tally for a trigger/currency daily-limit count. */
    public int $dailyLimitUsed = 0;

    /** Stub verdict for whether a dedupe marker row exists. */
    public bool $dedupeUsed = false;

    /**
     * @param array<int, mixed> $params
     * @return mixed
     */
    public function fetchOne($sql, array $params = [])
    {
        $this->reads++;
        $sql = (string)$sql;
        if (strpos($sql, 'COUNT(*)') !== false) {
            return $this->dailyLimitUsed;
        }
        if (strpos($sql, 'LIMIT 1') !== false) {
            return $this->dedupeUsed ? 1 : 0;
        }
        return 0;
    }
}

class DailyLoginTestDb extends EarningTestDb
{
    /** @var array<string, mixed>|null */
    public ?array $lockedUser = null;

    /** @var int[] Ledger row counts returned for today's daily_login queries. */
    public array $transactionCounts = [];

    public int $claimCount = 0;
    public float $balance = 0.0;
    public float $earnedToday = 0.0;

    /** @var array<int, array<int, mixed>> */
    public array $claimInserts = [];

    public int $begins = 0;
    public int $commits = 0;
    public int $rollbacks = 0;

    public function beginTransaction(): void
    {
        $this->begins++;
    }

    public function commit(): void
    {
        $this->commits++;
    }

    public function rollBack(): void
    {
        $this->rollbacks++;
    }

    /**
     * @param mixed $params
     * @return array<string, mixed>|null
     */
    public function fetchRow($sql, $params = [])
    {
        return $this->lockedUser;
    }

    /**
     * @param array<int, mixed> $params
     * @return mixed
     */
    public function query($sql, array $params = [])
    {
        if (strpos((string)$sql, 'INSERT') !== false) {
            $this->claimInserts[] = $params;
        }
        return 0;
    }

    /**
     * @param array<int, mixed> $params
     * @return mixed
     */
    public function fetchOne($sql, array $params = [])
    {
        $sql = (string)$sql;
        if (strpos($sql, 'COUNT(*) FROM xf_oc_transaction') !== false) {
            return $this->transactionCounts ? array_shift($this->transactionCounts) : 0;
        }
        if (strpos($sql, 'COUNT(*) FROM xf_oc_daily_claim') !== false) {
            return $this->claimCount;
        }
        if (strpos($sql, 'FROM xf_oc_balance') !== false) {
            return $this->balance;
        }
        if (strpos($sql, 'FROM xf_oc_faucet') !== false) {
            return $this->earnedToday;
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
