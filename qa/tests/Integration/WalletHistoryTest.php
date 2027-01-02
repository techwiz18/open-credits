<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Integration;

use OpenCredits\Credits\Service\WalletHistory;

/**
 * The wallet history page, without the controller: paging and scoping, and how
 * each kind of ledger row is projected for the member viewing it.
 */
class WalletHistoryTest extends IntegrationTestCase
{
    protected const OWNER = 'octest_history_owner';
    protected const OTHER = 'octest_history_other';

    /** A currency id no other suite writes history for. */
    protected const CURRENCY = 987654;

    /** @var \XF\Db\AbstractAdapter */
    protected $db;

    protected int $ownerId = 0;
    protected int $otherId = 0;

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

        $this->ownerId = (int)$this->createThrowawayUser(self::OWNER, ['user_state' => 'valid'])->user_id;
        $this->otherId = (int)$this->createThrowawayUser(self::OTHER, ['user_state' => 'valid'])->user_id;
        // The register award fires on insert.
        $this->clearAwardRows($this->ownerId);
        $this->clearAwardRows($this->otherId);
    }

    protected function tearDown(): void
    {
        if ($this->db) {
            \XF::setVisitor(null);
            \XF::em()->clearEntityCache();
            $this->deleteTestThreads();
            $this->removeThrowawayUserByName(self::OWNER);
            $this->removeThrowawayUserByName(self::OTHER);
        }
        parent::tearDown();
    }

    public function testPagesTheOwnersRowsInOneCurrencyNewestFirst(): void
    {
        $this->seedRow(['amount' => 1, 'log_date' => 100]);
        $this->seedRow(['amount' => 2, 'log_date' => 300]);
        $this->seedRow(['amount' => 3, 'log_date' => 200]);
        // Same second: the later row comes first.
        $this->seedRow(['amount' => 4, 'log_date' => 300]);
        $this->seedRow(['amount' => 5, 'log_date' => 400, 'currency_id' => self::CURRENCY + 1]);
        $this->seedRow(['amount' => 6, 'log_date' => 400, 'user_id' => $this->otherId]);

        $first = $this->history(1, 3);
        $this->assertSame(4, $first['total']);
        $this->assertSame(1, $first['page']);
        $this->assertSame([4.0, 2.0, 3.0], array_column($first['entries'], 'amount'));
        $this->assertSame([300, 300, 200], array_column($first['entries'], 'logDate'));

        $second = $this->history(2, 3);
        $this->assertSame(2, $second['page']);
        $this->assertSame([1.0], array_column($second['entries'], 'amount'));
    }

    public function testClampsThePageIntoRange(): void
    {
        foreach ([1, 2, 3] AS $amount) {
            $this->seedRow(['amount' => $amount, 'log_date' => $amount]);
        }

        $past = $this->history(99, 2);
        $this->assertSame(2, $past['page']);
        $this->assertSame([1.0], array_column($past['entries'], 'amount'));

        $unset = $this->history(0, 2);
        $this->assertSame(1, $unset['page']);
        $this->assertSame([3.0, 2.0], array_column($unset['entries'], 'amount'));
    }

    public function testEmptyHistoryIsOneEmptyPage(): void
    {
        $this->assertSame(['entries' => [], 'total' => 0, 'page' => 1], $this->history(5, 10));
    }

    public function testTransfersLinkTheCounterparty(): void
    {
        $this->seedRow(['trigger' => 'transfer', 'amount' => -2, 'content_id' => $this->otherId, 'log_date' => 200]);
        $this->seedRow(['trigger' => 'transfer', 'amount' => 3, 'content_id' => $this->otherId, 'log_date' => 100]);

        [$sent, $received] = $this->history()['entries'];

        $this->assertSame(
            ['label', 'detail', 'detailUser', 'detailThread', 'amount', 'logDate'],
            array_keys($sent)
        );
        $this->assertSame('Transfer sent', $sent['label']);
        $this->assertSame($this->otherId, (int)$sent['detailUser']->user_id);
        $this->assertSame('', $sent['detail']);
        $this->assertNull($sent['detailThread']);
        $this->assertSame('Transfer received', $received['label']);
        $this->assertSame($this->otherId, (int)$received['detailUser']->user_id);
    }

    public function testAMissingCounterpartyStaysUnlinked(): void
    {
        $this->seedRow(['trigger' => 'transfer', 'amount' => -2, 'content_id' => 999999999]);

        $entry = $this->history()['entries'][0];

        $this->assertSame('Transfer sent', $entry['label']);
        $this->assertNull($entry['detailUser']);
    }

    public function testACounterpartyTheViewerMayNotSeeStaysUnlinked(): void
    {
        $this->seedRow(['trigger' => 'transfer', 'amount' => -2, 'content_id' => $this->otherId]);

        $entry = (new WalletHistory($this->appHidingProfiles($this->otherId)))
            ->page(\XF::em()->find('XF:User', $this->ownerId), self::CURRENCY, 1, 50)['entries'][0];

        $this->assertSame('Transfer sent', $entry['label']);
        $this->assertNull($entry['detailUser']);
    }

    public function testContentRowsLinkTheThread(): void
    {
        [$threadId, $postId] = $this->createThreadWithReply();
        $cases = [
            ['thread', 'thread', $threadId, 1, 'New thread', ''],
            ['reaction_received', 'thread', $threadId, 1, 'Reaction received', 'on'],
            ['post', 'post', $postId, 1, 'Reply', 'in reply to'],
            ['reaction_received', 'post', $postId, 1, 'Reaction received', 'on your reply in'],
            ['charge', 'post', $postId, -1, 'Premium content unlocked', 'in'],
            ['charge', 'post', $postId, 1, 'Premium content sold', 'in'],
        ];
        foreach ($cases AS $i => [$trigger, $contentType, $contentId, $amount]) {
            $this->seedRow([
                'trigger' => $trigger,
                'content_type' => $contentType,
                'content_id' => $contentId,
                'amount' => $amount,
                'log_date' => 1000 - $i,
            ]);
        }

        $entries = $this->history()['entries'];

        $this->assertCount(count($cases), $entries);
        foreach ($cases AS $i => [$trigger, $contentType, , , $label, $detail]) {
            $case = "{$trigger} on {$contentType}";
            $this->assertSame($label, $entries[$i]['label'], $case);
            $this->assertSame($detail, $entries[$i]['detail'], $case);
            $this->assertSame($threadId, (int)$entries[$i]['detailThread']->thread_id, $case);
            $this->assertNull($entries[$i]['detailUser'], $case);
        }
    }

    public function testContentTheViewerMayNotSeeStaysUnlinked(): void
    {
        [$deletedThreadId, $postInDeletedThread] = $this->createThreadWithReply();
        [, $deletedPostId] = $this->createThreadWithReply();
        $this->db->update('xf_thread', ['discussion_state' => 'deleted'], 'thread_id = ?', [$deletedThreadId]);
        $this->db->update('xf_post', ['message_state' => 'deleted'], 'post_id = ?', [$deletedPostId]);
        \XF::em()->clearEntityCache();

        $rows = [
            ['thread', 'thread', $deletedThreadId],
            ['reaction_received', 'thread', $deletedThreadId],
            ['post', 'post', $postInDeletedThread],
            ['post', 'post', $deletedPostId],
            ['reaction_received', 'post', $deletedPostId],
            ['charge', 'post', $deletedPostId],
            ['thread', 'thread', 999999999],
            ['post', 'post', 999999999],
        ];
        foreach ($rows AS [$trigger, $contentType, $contentId]) {
            $this->seedRow(['trigger' => $trigger, 'content_type' => $contentType, 'content_id' => $contentId]);
        }

        $entries = $this->history()['entries'];

        $this->assertCount(count($rows), $entries);
        foreach ($entries AS $entry) {
            $this->assertNull($entry['detailThread'], $entry['label']);
            $this->assertSame('', $entry['detail'], $entry['label']);
        }
    }

    public function testOtherTriggersAreALabelOnly(): void
    {
        $labels = [
            'register' => 'Registration',
            'daily_login' => 'Daily visit',
            'redeem' => 'Redeem code',
            'demurrage' => 'Demurrage',
            'octest_custom_event' => 'Octest Custom Event',
        ];
        $date = 1000;
        foreach (array_keys($labels) AS $trigger) {
            $this->seedRow(['trigger' => $trigger, 'log_date' => $date--]);
        }

        $entries = $this->history()['entries'];

        $this->assertSame(array_values($labels), array_column($entries, 'label'));
        $this->assertSame(['', '', '', '', ''], array_column($entries, 'detail'));
    }

    public function testBackfillRowsAreLabelledAndNeverLinked(): void
    {
        [$threadId] = $this->createThreadWithReply();
        // Backfill rows aggregate many items: a content id is never a link,
        // even when it happens to match real content.
        $this->seedRow([
            'trigger' => 'thread',
            'content_type' => 'thread',
            'content_id' => $threadId,
            'note' => 'Historical backfill',
        ]);
        $this->seedRow(['trigger' => 'transfer', 'content_id' => $this->otherId, 'note' => 'Historical backfill']);

        foreach ($this->history()['entries'] AS $entry) {
            $this->assertSame('Historical backfill', $entry['label']);
            $this->assertSame('', $entry['detail']);
            $this->assertNull($entry['detailThread']);
            $this->assertNull($entry['detailUser']);
        }
    }

    /**
     * A visible thread and reply by the other member.
     *
     * @return array{0: int, 1: int} thread id, reply post id
     */
    protected function createThreadWithReply(): array
    {
        $forum = \XF::finder('XF:Forum')->order('node_id')->fetchOne();
        if (!$forum) {
            $this->markTestSkipped('No forum node available.');
        }
        $thread = $this->createThreadAs($this->otherId, $forum, 'OC history test thread');
        $post = $this->createReplyAs($this->otherId, $thread);

        return [(int)$thread->thread_id, (int)$post->post_id];
    }

    /**
     * @return array{entries: array<int, array<string, mixed>>, total: int, page: int}
     */
    protected function history(int $page = 1, int $perPage = 50): array
    {
        $owner = \XF::em()->find('XF:User', $this->ownerId);
        \XF::setVisitor($owner);

        return (new WalletHistory(\XF::app()))->page($owner, self::CURRENCY, $page, $perPage);
    }

    /**
     * The real app, except that the user finder returns a member whose profile
     * the viewer may not see. Stock XenForo 2.3.10 never refuses a basic
     * profile, so only a double can reach the check add-ons override.
     */
    protected function appHidingProfiles(int $hiddenId): object
    {
        $hidden = new class($hiddenId) {
            public function __construct(public int $user_id)
            {
            }

            public function canViewBasicProfile(&$error = null): bool
            {
                return false;
            }
        };

        return new class(\XF::app(), $hidden) {
            public function __construct(private object $app, private object $hidden)
            {
            }

            public function finder(string $name): object
            {
                if ($name !== 'XF:User') {
                    return $this->app->finder($name);
                }
                return new class($this->hidden) {
                    public function __construct(private object $hidden)
                    {
                    }

                    public function where(string $column, array $ids): self
                    {
                        return $this;
                    }

                    public function fetch(): object
                    {
                        return new \XF\Mvc\Entity\ArrayCollection([$this->hidden->user_id => $this->hidden]);
                    }
                };
            }
        };
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function seedRow(array $row): void
    {
        $this->db->insert('xf_oc_transaction', $row + [
            'user_id' => $this->ownerId,
            'currency_id' => self::CURRENCY,
            'amount' => 1,
            'trigger' => 'octest_history',
            'content_type' => '',
            'content_id' => 0,
            'event_id' => 0,
            'note' => '',
            'log_date' => \XF::$time,
        ]);
    }
}
