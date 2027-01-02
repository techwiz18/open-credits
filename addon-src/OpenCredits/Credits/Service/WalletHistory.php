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
        $references = [];
        $ids = ['user' => [], 'thread' => [], 'post' => []];
        foreach ($transactions as $key => $txn) {
            [$kind, $id] = $references[$key] = $this->reference($txn);
            if ($kind !== null) {
                $ids[$kind][] = $id;
            }
        }
        ['user' => $userIds, 'thread' => $threadIds, 'post' => $postIds] = $ids;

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
        foreach ($transactions as $key => $txn) {
            [$kind, $id] = $references[$key];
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
            } elseif ($txn->trigger === Ledger::TRIGGER_CHARGE) {
                $entry['label'] = $amount < 0 ? 'Premium content unlocked' : 'Premium content sold';
            }

            if ($kind === 'user') {
                if (isset($users[$id]) && $users[$id]->canViewBasicProfile($profileError)) {
                    $entry['detailUser'] = $users[$id];
                }
            } elseif ($kind === 'thread') {
                if (isset($threads[$id]) && $threads[$id]->canView()) {
                    $entry['detailThread'] = $threads[$id];
                    if ($txn->trigger === Ledger::TRIGGER_REACTION) {
                        $entry['detail'] = 'on';
                    }
                }
            } elseif ($kind === 'post') {
                if (isset($posts[$id]) && $posts[$id]->canView()) {
                    $threadId = (int)$posts[$id]->thread_id;
                    if (isset($postThreads[$threadId]) && $postThreads[$threadId]->canView()) {
                        $entry['detailThread'] = $postThreads[$threadId];
                        $entry['detail'] = match ($txn->trigger) {
                            Ledger::TRIGGER_REACTION => 'on your reply in',
                            Ledger::TRIGGER_CHARGE => 'in',
                            default => 'in reply to',
                        };
                    }
                }
            }
            $entries[] = $entry;
        }
        return $entries;
    }

    /**
     * What a ledger row points at, for both the bulk load and the projection.
     *
     * @param mixed $txn
     *
     * @return array{0: 'user'|'thread'|'post'|null, 1: int} kind (null = no link) and id
     */
    private function reference($txn): array
    {
        // Backfill rows aggregate many items; content_id is 0 (or the member
        // id for a per-member run), so it is never a link.
        if (Ledger::isBackfillNote((string)($txn->note ?? ''))) {
            return [null, 0];
        }
        $kind = match ($txn->trigger) {
            Ledger::TRIGGER_TRANSFER => 'user',
            Ledger::TRIGGER_THREAD => 'thread',
            Ledger::TRIGGER_POST => 'post',
            Ledger::TRIGGER_REACTION => in_array($txn->content_type, ['thread', 'post'], true)
                ? $txn->content_type
                : null,
            Ledger::TRIGGER_CHARGE => $txn->content_type === 'post' ? 'post' : null,
            default => null,
        };
        return [$kind, (int)$txn->content_id];
    }
}
