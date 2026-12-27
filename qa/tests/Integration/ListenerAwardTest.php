<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Integration;

use OpenCredits\Credits\Service\Ledger;
use OpenCredits\Credits\Service\RequestCache;
use OpenCredits\Credits\Service\Transact;
use XF\Entity\Post;
use XF\Entity\ReactionContent;
use XF\Entity\Thread;
use XF\Entity\User;

/**
 * The entity-post-save listeners map raw XenForo events into the earning
 * context and let Service\Earning decide. Exercises the real entity-event
 * boundary: hidden inserts, first posts, moderation approval transitions,
 * reaction counting/self/dedupe, node resolution, and registration standing.
 */
class ListenerAwardTest extends IntegrationTestCase
{
    protected const AUTHOR = 'octest_listener_author';
    protected const REACTOR = 'octest_listener_reactor';
    protected const EXTRA_REACTOR = 'octest_listener_reactor2';
    protected const REG_USER = 'octest_listener_reg';

    /** @var \XF\Db\AbstractAdapter */
    protected $db;

    protected ?Transact $transact = null;
    protected int $currencyId = 0;
    protected int $forumNodeId = 0;
    protected int $authorId = 0;
    protected int $reactorId = 0;

    /** @var array<string, mixed> */
    protected array $originalOptions = [];

    /** @var array<int, mixed> Original forum_ids keyed by event_id. */
    protected array $eventSnapshots = [];

    /** @var int[] */
    protected array $testUserIds = [];

    /** @var int[] */
    protected array $threadIds = [];

    /** @var int[] */
    protected array $reactionIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists('XF', false) || !\XF::app()) {
            $this->markTestSkipped('Set OC_XF_ROOT to a licensed XenForo install to run integration tests.');
        }
        if (!\XF::$time) {
            \XF::$time = time();
        }
        $this->db = \XF::db();
        $this->transact = \XF::app()->service('OpenCredits\Credits:Transact');
        $this->currencyId = $this->transact->primaryCurrencyId();

        $options = \XF::app()->options();
        foreach ([
            'ocInflationEnabled',
            'ocInflationBalanceCap',
            'ocInflationFaucetDaily',
            'ocInflationDemurrageRate',
            'ocInflationDemurrageDays',
            'ocSendEarnAlerts',
        ] as $key) {
            $this->originalOptions[$key] = $options->{$key} ?? null;
        }
        $options->ocInflationEnabled = true;
        $options->ocInflationBalanceCap = 0;
        $options->ocInflationFaucetDaily = 0;
        $options->ocInflationDemurrageRate = 0;
        $options->ocInflationDemurrageDays = 7;
        $options->ocSendEarnAlerts = 0;

        $forum = \XF::finder('XF:Forum')->order('node_id')->fetchOne();
        if (!$forum) {
            $this->markTestSkipped('No forum node available for listener integration tests.');
        }
        $this->forumNodeId = (int)$forum->node_id;

        $this->cleanupLeftoverThreads();
        $this->removeTestUsers([
            self::AUTHOR,
            self::REACTOR,
            self::EXTRA_REACTOR,
            self::REG_USER,
        ]);

        $author = $this->createUser(self::AUTHOR);
        $reactor = $this->createUser(self::REACTOR);
        $this->authorId = (int)$author->user_id;
        $this->reactorId = (int)$reactor->user_id;
        // Creating members fires the real register listener; clear its
        // baseline rows so content tests start from zero.
        $this->clearAwardRows($this->authorId);
        $this->clearAwardRows($this->reactorId);
    }

    protected function tearDown(): void
    {
        if ($this->db && $this->transact) {
            \XF::setVisitor(null);
            foreach (array_unique($this->reactionIds) as $reactionId) {
                $this->db->delete('xf_reaction_content', 'reaction_content_id = ?', [$reactionId]);
            }
            $this->reactionIds = [];

            foreach (array_unique($this->threadIds) as $threadId) {
                $thread = \XF::em()->find('XF:Thread', $threadId);
                if ($thread && $thread->exists()) {
                    try {
                        \XF::app()->service(\XF\Service\Thread\DeleterService::class, $thread)->delete('hard');
                    } catch (\Throwable $e) {
                        $this->db->delete('xf_thread', 'thread_id = ?', [$threadId]);
                    }
                }
            }
            $this->threadIds = [];

            foreach (array_unique($this->testUserIds) as $userId) {
                $this->deleteUser($userId);
            }
            $this->testUserIds = [];

            foreach ($this->eventSnapshots as $eventId => $forumIds) {
                $this->db->update('xf_oc_event', ['forum_ids' => $forumIds], 'event_id = ?', [$eventId]);
            }
            $this->eventSnapshots = [];
        }

        $options = \XF::app()->options();
        foreach ($this->originalOptions as $key => $value) {
            $options->{$key} = $value;
        }
        RequestCache::reset();
    }

    public function testVisibleThreadInsertAwardsAndResaveDoesNotPayAgain(): void
    {
        $thread = $this->createThread('OC listener test visible thread');

        $this->assertEqualsWithDelta(5.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(1, $this->ledgerCount($this->authorId, Ledger::TRIGGER_THREAD));
        $this->assertSame(0, $this->ledgerCount($this->authorId, Ledger::TRIGGER_POST));

        $thread->title = 'OC listener test edited thread title';
        $thread->save();

        $this->assertEqualsWithDelta(5.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(1, $this->ledgerCount($this->authorId, Ledger::TRIGGER_THREAD));
    }

    public function testHiddenThreadInsertDoesNotAwardAndApprovalTransitionAwards(): void
    {
        $thread = $this->createThread('OC listener test moderated thread', 'moderated');

        $this->assertEqualsWithDelta(0.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(0, $this->ledgerCount($this->authorId, Ledger::TRIGGER_THREAD));

        $thread->discussion_state = 'visible';
        $thread->save();

        $this->assertEqualsWithDelta(5.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(1, $this->ledgerCount($this->authorId, Ledger::TRIGGER_THREAD));

        $thread->title = 'OC listener test approved thread';
        $thread->save();

        $this->assertEqualsWithDelta(5.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(1, $this->ledgerCount($this->authorId, Ledger::TRIGGER_THREAD));
    }

    public function testThreadAwardUsesTheThreadNodeForForumScope(): void
    {
        $this->scopeEvent(Ledger::TRIGGER_THREAD, '[' . ($this->forumNodeId + 999999) . ']');
        $this->createThread('OC listener test wrong-scope thread');
        $this->assertSame(0, $this->ledgerCount($this->authorId, Ledger::TRIGGER_THREAD));

        $this->scopeEvent(Ledger::TRIGGER_THREAD, '[' . $this->forumNodeId . ']');
        $this->createThread('OC listener test right-scope thread');
        $this->assertEqualsWithDelta(5.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(1, $this->ledgerCount($this->authorId, Ledger::TRIGGER_THREAD));
    }

    public function testVisibleReplyAwardsAndFirstPostIsNotAwardedAsPost(): void
    {
        $thread = $this->createThread('OC listener test reply thread');
        $this->assertSame(1, $this->ledgerCount($this->authorId, Ledger::TRIGGER_THREAD));
        $this->assertSame(0, $this->ledgerCount($this->authorId, Ledger::TRIGGER_POST));

        $reply = $this->createReply($thread, 'visible');
        $this->assertSame(1, $this->ledgerCount($this->authorId, Ledger::TRIGGER_POST));
        $this->assertEqualsWithDelta(6.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(
            1,
            $this->ledgerCountForContent($this->authorId, Ledger::TRIGGER_POST, 'post', (int)$reply->post_id)
        );

        $reply->message = 'OC listener test edited reply';
        $reply->save();
        $this->assertEqualsWithDelta(6.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(1, $this->ledgerCount($this->authorId, Ledger::TRIGGER_POST));
    }

    public function testHiddenReplyDoesNotAwardAndApprovalTransitionAwards(): void
    {
        $thread = $this->createThread('OC listener test hidden reply thread');
        $this->createReply($thread, 'visible');
        $this->clearAwardRows($this->authorId);

        $hidden = $this->createReply($thread, 'moderated');
        $this->assertEqualsWithDelta(0.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(0, $this->ledgerCount($this->authorId, Ledger::TRIGGER_POST));

        $hidden->message_state = 'visible';
        $hidden->save();

        $this->assertEqualsWithDelta(1.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(
            1,
            $this->ledgerCountForContent($this->authorId, Ledger::TRIGGER_POST, 'post', (int)$hidden->post_id)
        );
    }

    public function testPostAwardUsesThreadNodeForForumScope(): void
    {
        $thread = $this->createThread('OC listener test post scope thread');
        $this->clearAwardRows($this->authorId);
        $this->scopeEvent(Ledger::TRIGGER_POST, '[' . ($this->forumNodeId + 999999) . ']');
        $this->createReply($thread, 'visible');
        $this->assertSame(0, $this->ledgerCount($this->authorId, Ledger::TRIGGER_POST));

        $this->scopeEvent(Ledger::TRIGGER_POST, '[' . $this->forumNodeId . ']');
        $this->createReply($thread, 'visible');
        $this->assertEqualsWithDelta(1.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(1, $this->ledgerCount($this->authorId, Ledger::TRIGGER_POST));
    }

    public function testReactionPaysOncePerReactorPerContentAcrossUnreactAndReact(): void
    {
        $thread = $this->createThread('OC listener test reaction thread');
        $reply = $this->createReply($thread, 'visible');
        $this->clearAwardRows($this->authorId);

        $reaction = $this->createReaction((int)$reply->post_id, $this->authorId, $this->reactorId);
        $this->assertEqualsWithDelta(2.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(1, $this->ledgerCount($this->authorId, Ledger::TRIGGER_REACTION));
        $this->assertSame(
            1,
            $this->ledgerCountForContent($this->authorId, Ledger::TRIGGER_REACTION, 'post', (int)$reply->post_id)
        );

        // Un-react removes the row; re-react with the same reactor dedupes.
        $reaction->delete();
        $this->createReaction((int)$reply->post_id, $this->authorId, $this->reactorId);
        $this->assertEqualsWithDelta(2.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(1, $this->ledgerCount($this->authorId, Ledger::TRIGGER_REACTION));

        // Another reactor is a different dedupe key and pays once.
        $secondReactor = $this->createUser(self::EXTRA_REACTOR);
        $this->clearAwardRows((int)$secondReactor->user_id);
        $this->createReaction((int)$reply->post_id, $this->authorId, (int)$secondReactor->user_id);
        $this->assertEqualsWithDelta(4.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(2, $this->ledgerCount($this->authorId, Ledger::TRIGGER_REACTION));
    }

    public function testUncountedAndSelfReactionsPayNothing(): void
    {
        $thread = $this->createThread('OC listener test no reaction thread');
        $reply = $this->createReply($thread, 'visible');
        $this->clearAwardRows($this->authorId);

        $this->createReaction((int)$reply->post_id, $this->authorId, $this->reactorId, 'post', false);
        $this->createReaction((int)$reply->post_id, $this->authorId, $this->authorId, 'post', true);
        $this->createReaction((int)$thread->thread_id, 0, $this->reactorId, 'thread', true);

        $this->assertEqualsWithDelta(0.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(0, $this->ledgerCount($this->authorId, Ledger::TRIGGER_REACTION));
        $this->assertSame(
            0,
            (int)$this->db->fetchOne(
                'SELECT COUNT(*) FROM xf_oc_transaction WHERE `trigger` = ? AND user_id = 0',
                [Ledger::TRIGGER_REACTION]
            )
        );
    }

    public function testReactionAwardResolvesContentThreadNodeForForumScope(): void
    {
        $thread = $this->createThread('OC listener test reaction scope thread');
        $reply = $this->createReply($thread, 'visible');
        $this->clearAwardRows($this->authorId);

        $this->scopeEvent(Ledger::TRIGGER_REACTION, '[' . ($this->forumNodeId + 999999) . ']');
        $wrongScope = $this->createReaction((int)$reply->post_id, $this->authorId, $this->reactorId);
        $this->assertSame(0, $this->ledgerCount($this->authorId, Ledger::TRIGGER_REACTION));
        $wrongScope->delete();

        $this->scopeEvent(Ledger::TRIGGER_REACTION, '[' . $this->forumNodeId . ']');
        $this->createReaction((int)$reply->post_id, $this->authorId, $this->reactorId);
        $this->assertEqualsWithDelta(2.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(
            1,
            $this->ledgerCountForContent($this->authorId, Ledger::TRIGGER_REACTION, 'post', (int)$reply->post_id)
        );

        $secondReactor = $this->createUser(self::EXTRA_REACTOR);
        $this->clearAwardRows((int)$secondReactor->user_id);
        $this->createReaction((int)$thread->thread_id, $this->authorId, (int)$secondReactor->user_id, 'thread');
        $this->assertEqualsWithDelta(4.0, $this->balanceOf($this->authorId), 0.0001);
        $this->assertSame(
            1,
            $this->ledgerCountForContent($this->authorId, Ledger::TRIGGER_REACTION, 'thread', (int)$thread->thread_id)
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('registrationStates')]
    public function testRegistrationAwardsFollowAccountStanding(string $state, bool $banned, bool $earns): void
    {
        $user = $this->createUser(self::REG_USER, $state, $banned);
        $userId = (int)$user->user_id;
        $label = "user_state={$state} banned=" . ($banned ? '1' : '0');

        $this->assertEqualsWithDelta($earns ? 10.0 : 0.0, $this->balanceOf($userId), 0.0001, $label);
        $this->assertSame($earns ? 1 : 0, $this->ledgerCount($userId, Ledger::TRIGGER_REGISTER), $label);
    }

    public static function registrationStates(): array
    {
        return [
            'active' => ['valid', false, true],
            'bounced email' => ['email_bounce', false, true],
            'awaiting email confirm' => ['email_confirm', false, true],
            'awaiting email change' => ['email_confirm_edit', false, true],
            'awaiting approval' => ['moderated', false, true],
            'banned' => ['valid', true, false],
            'rejected' => ['rejected', false, false],
            'disabled' => ['disabled', false, false],
        ];
    }

    public function testRegistrationResaveDoesNotAwardAgain(): void
    {
        $user = $this->createUser(self::REG_USER, 'valid');
        $userId = (int)$user->user_id;
        $this->assertSame(1, $this->ledgerCount($userId, Ledger::TRIGGER_REGISTER));

        $this->clearAwardRows($userId);
        $user->set('user_state', 'email_confirm');
        $user->save();

        $this->assertEqualsWithDelta(0.0, $this->balanceOf($userId), 0.0001);
        $this->assertSame(0, $this->ledgerCount($userId, Ledger::TRIGGER_REGISTER));
    }

    protected function createUser(string $username, string $state = 'valid', bool $banned = false): User
    {
        $existing = \XF::em()->findOne('XF:User', ['username' => $username]);
        if ($existing) {
            $this->deleteUser((int)$existing->user_id);
        }
        $user = \XF::repository('XF:User')->setupBaseUser();
        $user->username = $username;
        $user->email = $username . '-' . bin2hex(random_bytes(4)) . '@example.invalid';
        $user->user_group_id = 2;
        $user->user_state = $state;
        $user->is_banned = $banned ? 1 : 0;
        $user->Auth->setPassword(bin2hex(random_bytes(16)));
        $user->save();

        $this->testUserIds[] = (int)$user->user_id;
        return $user;
    }

    protected function createThread(string $title, string $state = 'visible'): Thread
    {
        \XF::setVisitor(\XF::em()->find('XF:User', $this->authorId));
        $forum = \XF::em()->find('XF:Forum', $this->forumNodeId);
        $creator = \XF::app()->service(\XF\Service\Thread\CreatorService::class, $forum);
        $creator->setPerformValidations(false);
        $creator->setContent($title, 'OC listener test body.');
        $creator->setDiscussionState($state);
        if (!$creator->validate($errors)) {
            $this->fail('Thread create failed: ' . json_encode($errors));
        }
        $thread = $creator->save();
        $this->threadIds[] = (int)$thread->thread_id;
        return $thread;
    }

    protected function createReply(Thread $thread, string $state = 'visible'): Post
    {
        \XF::setVisitor(\XF::em()->find('XF:User', $this->authorId));
        $fresh = \XF::em()->find('XF:Thread', (int)$thread->thread_id);
        $replier = \XF::app()->service(\XF\Service\Thread\ReplierService::class, $fresh);
        $replier->setPerformValidations(false);
        $replier->setMessage('OC listener test reply ' . uniqid('', true));
        $replier->getPost()->message_state = $state;
        if (!$replier->validate($errors)) {
            $this->fail('Reply create failed: ' . json_encode($errors));
        }
        return $replier->save();
    }

    protected function createReaction(
        int $contentId,
        int $authorId,
        int $reactorId,
        string $contentType = 'post',
        bool $counted = true
    ): ReactionContent {
        $reaction = \XF::em()->create('XF:ReactionContent');
        $reaction->bulkSet([
            'reaction_id' => 1,
            'content_type' => $contentType,
            'content_id' => $contentId,
            'reaction_user_id' => $reactorId,
            'reaction_date' => \XF::$time,
            'content_user_id' => $authorId,
            'is_counted' => $counted ? 1 : 0,
        ]);
        $reaction->save();
        $this->reactionIds[] = (int)$reaction->reaction_content_id;
        return $reaction;
    }

    protected function scopeEvent(string $trigger, string $forumIds): void
    {
        $rows = $this->db->fetchAll(
            'SELECT event_id, forum_ids FROM xf_oc_event WHERE `trigger` = ?',
            [$trigger]
        );
        foreach ($rows as $row) {
            $eventId = (int)$row['event_id'];
            if (!array_key_exists($eventId, $this->eventSnapshots)) {
                $this->eventSnapshots[$eventId] = $row['forum_ids'];
            }
            $this->db->update('xf_oc_event', ['forum_ids' => $forumIds], 'event_id = ?', [$eventId]);
        }
        RequestCache::reset();
    }

    protected function balanceOf(int $userId): float
    {
        return $this->transact->getBalance($userId, $this->currencyId);
    }

    protected function ledgerCount(int $userId, string $trigger): int
    {
        return (int)$this->db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_transaction WHERE user_id = ? AND `trigger` = ?',
            [$userId, $trigger]
        );
    }

    protected function ledgerCountForContent(
        int $userId,
        string $trigger,
        string $contentType,
        int $contentId
    ): int {
        return (int)$this->db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_transaction'
            . ' WHERE user_id = ? AND `trigger` = ? AND content_type = ? AND content_id = ?',
            [$userId, $trigger, $contentType, $contentId]
        );
    }

    protected function clearAwardRows(int $userId): void
    {
        foreach ([
            'xf_oc_transaction',
            'xf_oc_balance',
            'xf_oc_faucet',
            'xf_oc_daily_claim',
            'xf_oc_snapshot',
        ] as $table) {
            $this->db->delete($table, 'user_id = ?', [$userId]);
        }
        $this->db->delete('xf_user_alert', 'alerted_user_id = ?', [$userId]);
        $this->db->delete('xf_user_alert', "content_type = 'user' AND content_id = ?", [$userId]);
        RequestCache::reset();
    }

    protected function deleteUser(int $userId): void
    {
        $this->clearAwardRows($userId);
        $this->db->delete('xf_approval_queue', "content_type = 'user' AND content_id = ?", [$userId]);
        $this->db->delete('xf_user_reject', 'user_id = ?', [$userId]);
        $this->db->delete('xf_oc_charge', 'user_id = ? OR author_user_id = ?', [$userId, $userId]);

        $user = \XF::em()->find('XF:User', $userId);
        if ($user && $user->exists()) {
            $user->delete();
        }
    }

    /**
     * @param string[] $usernames
     */
    protected function removeTestUsers(array $usernames): void
    {
        foreach ($usernames as $username) {
            $existing = \XF::em()->findOne('XF:User', ['username' => $username]);
            if ($existing) {
                $this->deleteUser((int)$existing->user_id);
            }
        }
    }

    protected function cleanupLeftoverThreads(): void
    {
        $threads = \XF::finder('XF:Thread')
            ->where('title', 'LIKE', 'OC listener test %')
            ->fetch();
        foreach ($threads as $thread) {
            try {
                \XF::app()->service(\XF\Service\Thread\DeleterService::class, $thread)->delete('hard');
            } catch (\Throwable $e) {
                $this->db->delete('xf_thread', 'thread_id = ?', [(int)$thread->thread_id]);
            }
        }
    }
}
