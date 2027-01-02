<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Service;

/**
 * One page of a member's wallet history in one currency, newest first, as
 * display rows. Counterparties and content links are resolved in bulk (no
 * per-row queries) and visibility is checked against the current visitor.
 * Reads only.
 */
final class WalletHistory
{
    /** @var mixed XenForo app */
    protected $app;

    /**
     * @param mixed $app
     */
    public function __construct($app)
    {
        $this->app = $app;
    }

    /**
     * A page outside the range is clamped into it; an empty history is page 1.
     *
     * @param mixed $user XF user whose history this is
     *
     * @return array{entries: array<int, array<string, mixed>>, total: int, page: int}
     */
    public function page($user, int $currencyId, int $page, int $perPage): array
    {
        $finder = $this->app->finder('OpenCredits\Credits:Transaction')
            ->where('user_id', $user->user_id)
            ->where('currency_id', $currencyId)
            ->order('log_date', 'DESC')->order('transaction_id', 'DESC');

        $total = $finder->total();
        $page = max(1, min($page, (int)ceil($total / $perPage)));

        return [
            'entries' => $this->entries($finder->limitByPage($page, $perPage)->fetch()),
            'total' => $total,
            'page' => $page,
        ];
    }

    /**
     * @param iterable<mixed> $transactions
     *
     * @return array<int, array<string, mixed>>
     */
    protected function entries($transactions): array
    {
        $userIds = [];
        $threadIds = [];
        $postIds = [];
        foreach ($transactions as $txn) {
            if (Ledger::isBackfillNote((string)($txn->note ?? ''))) {
                // Backfill rows aggregate many items; content_id is 0 (or the
                // member id for a per-member run), so never treat it as a link.
                continue;
            }
            if ($txn->trigger === Ledger::TRIGGER_TRANSFER) {
                $userIds[] = (int)$txn->content_id;
            } elseif ($txn->trigger === Ledger::TRIGGER_THREAD
                || ($txn->trigger === Ledger::TRIGGER_REACTION && $txn->content_type === 'thread')
            ) {
                $threadIds[] = (int)$txn->content_id;
            } elseif ($txn->trigger === Ledger::TRIGGER_POST
                || ($txn->trigger === Ledger::TRIGGER_REACTION && $txn->content_type === 'post')
            ) {
                $postIds[] = (int)$txn->content_id;
            } elseif ($txn->trigger === Ledger::TRIGGER_CHARGE && $txn->content_type === 'post') {
                $postIds[] = (int)$txn->content_id;
            }
        }

        $users = $userIds
            ? $this->app->finder('XF:User')->where('user_id', $userIds)->fetch()->toArray()
            : [];
        $threads = $threadIds
            ? $this->app->finder('XF:Thread')->where('thread_id', $threadIds)->fetch()->toArray()
            : [];
        $posts = $postIds
            ? $this->app->finder('XF:Post')->where('post_id', $postIds)->fetch()->toArray()
            : [];
        $postThreadIds = [];
        foreach ($posts as $postId => $post) {
            $postThreadIds[] = (int)$post->thread_id;
        }
        $postThreads = $postThreadIds
            ? $this->app->finder('XF:Thread')->where('thread_id', array_unique($postThreadIds))->fetch()->toArray()
            : [];

        $entries = [];
        $profileError = null;
        foreach ($transactions as $txn) {
            $amount = (float)$txn->amount;
            $entry = [
                'label' => Ledger::label((string)$txn->trigger),
                'detail' => '',
                'detailUser' => null,
                'detailThread' => null,
                'amount' => $amount,
                'logDate' => (int)$txn->log_date,
            ];
            if (Ledger::isBackfillNote((string)($txn->note ?? ''))) {
                $entry['label'] = Ledger::NOTE_BACKFILL;
            } elseif ($txn->trigger === Ledger::TRIGGER_TRANSFER) {
                $entry['label'] = $amount < 0 ? 'Transfer sent' : 'Transfer received';
                $otherId = (int)$txn->content_id;
                if (isset($users[$otherId]) && $users[$otherId]->canViewBasicProfile($profileError)) {
                    $entry['detailUser'] = $users[$otherId];
                }
            } elseif ($txn->trigger === Ledger::TRIGGER_THREAD
                || ($txn->trigger === Ledger::TRIGGER_REACTION && $txn->content_type === 'thread')
            ) {
                $threadId = (int)$txn->content_id;
                if (isset($threads[$threadId]) && $threads[$threadId]->canView()) {
                    $entry['detailThread'] = $threads[$threadId];
                    if ($txn->trigger === Ledger::TRIGGER_REACTION) {
                        $entry['detail'] = 'on';
                    }
                }
            } elseif ($txn->trigger === Ledger::TRIGGER_POST
                || ($txn->trigger === Ledger::TRIGGER_REACTION && $txn->content_type === 'post')
            ) {
                $postId = (int)$txn->content_id;
                if (isset($posts[$postId]) && $posts[$postId]->canView()) {
                    $threadId = (int)$posts[$postId]->thread_id;
                    if (isset($postThreads[$threadId]) && $postThreads[$threadId]->canView()) {
                        $entry['detailThread'] = $postThreads[$threadId];
                        $entry['detail'] = $txn->trigger === Ledger::TRIGGER_REACTION ? 'on your reply in' : 'in reply to';
                    }
                }
            } elseif ($txn->trigger === Ledger::TRIGGER_CHARGE) {
                $entry['label'] = $amount < 0 ? 'Premium content unlocked' : 'Premium content sold';
                $postId = (int)$txn->content_id;
                if (isset($posts[$postId]) && $posts[$postId]->canView()) {
                    $threadId = (int)$posts[$postId]->thread_id;
                    if (isset($postThreads[$threadId]) && $postThreads[$threadId]->canView()) {
                        $entry['detailThread'] = $postThreads[$threadId];
                        $entry['detail'] = 'in';
                    }
                }
            }
            $entries[] = $entry;
        }
        return $entries;
    }
}
