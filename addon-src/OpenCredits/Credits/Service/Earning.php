<?php

namespace OpenCredits\Credits\Service;

/**
 * The one award decision chain: eligibility (visibility, first post, forum and
 * group scope), daily limits, dedupe keys, inflation/faucet clamping, and alert
 * dispatch. Account standing is enforced by the award write on the same locked
 * user row as the ledger movement, so this module never trusts an unlocked
 * entity read for it.
 *
 * Callers supply an EarningContext with the raw facts; Transact's
 * awardByTrigger() and award() are the public entry points.
 */
class Earning
{
    /** @var mixed DB adapter */
    protected $db;

    /** @var mixed XenForo app, used for the earner's group lookup. */
    protected $app;

    /** @var callable(string): array Active event rows for a trigger. */
    protected $eventRows;

    /**
     * Applies one award movement with locked-row standing, inflation
     * clamping, and ledger/event/cache handling. Returns the credited amount
     * on success or null when refused.
     *
     * @var callable(int, int, float, string, int, string, string, bool): ?float
     */
    protected $applyAward;

    /** @var callable(int, array, string, float): void Sends an award alert. */
    protected $dispatchAlert;

    /** @var callable(): int Start of the current earning day. */
    protected $dayStart;

    /**
     * @param mixed $db
     * @param mixed $app
     * @param callable(string): array $eventRows
     * @param callable(int, int, float, string, int, string, string, bool): ?float $applyAward
     * @param callable(int, array, string, float): void $dispatchAlert
     * @param callable(): int $dayStart
     */
    public function __construct(
        $db,
        $app,
        callable $eventRows,
        callable $applyAward,
        callable $dispatchAlert,
        callable $dayStart
    ) {
        $this->db = $db;
        $this->app = $app;
        $this->eventRows = $eventRows;
        $this->applyAward = $applyAward;
        $this->dispatchAlert = $dispatchAlert;
        $this->dayStart = $dayStart;
    }

    /**
     * Awards every active event for the context's trigger, applying each
     * event's visibility/first-post/forum/group scope, daily cap, dedupe key,
     * clamp and alert. Returns true if at least one award applied.
     */
    public function award(EarningContext $context): bool
    {
        $userId = $context->userId;
        if ($userId <= 0) {
            return false;
        }
        $rows = call_user_func($this->eventRows, $context->trigger);
        if (!$rows) {
            return false;
        }
        if (!$this->isEventEligible($context)) {
            return false;
        }

        $groupIds = $context->userGroupIds;
        if ($groupIds === [] && $this->needsGroups($rows)) {
            $groupIds = $this->loadEarnerGroupIds($userId);
        }

        $applied = false;
        foreach ($rows as $row) {
            // Standing is enforced on the locked member row by the award write
            // below, so participation is not decided from an unlocked entity.
            if (!AwardScope::eligible(
                $row,
                $context->nodeId,
                $groupIds,
                $context->isVisible,
                $context->isFirstPost,
                true
            )) {
                continue;
            }
            $currencyId = (int)$row['currency_id'];
            if (!$this->passesDailyLimit(
                $userId,
                $context->trigger,
                (int)$row['max_per_day'],
                $currencyId
            )) {
                continue;
            }
            if ($context->dedupeKey !== null && $context->dedupeKey !== ''
                && $this->dedupeKeyUsed(
                    $userId,
                    $context->trigger,
                    $context->contentType,
                    $context->contentId,
                    $context->dedupeKey
                )
            ) {
                continue;
            }
            $credited = call_user_func(
                $this->applyAward,
                $userId,
                $currencyId,
                (float)$row['amount'],
                $context->trigger,
                $context->contentId,
                (string)$context->dedupeKey,
                $context->contentType,
                true
            );
            if ($credited !== null) {
                $applied = true;
                if (!empty($row['send_alert'])) {
                    call_user_func($this->dispatchAlert, $userId, $row, $context->trigger, (float)$credited);
                }
            }
        }
        return $applied;
    }

    /**
     * Raw event facts: only visible, counted, non-self events award. Inserts
     * award; updates award only for a thread/post becoming visible, since
     * re-saving visible content or editing another entity must not pay again.
     */
    protected function isEventEligible(EarningContext $context): bool
    {
        if (!$context->isVisible || !$context->isCounted || $context->isSelfReaction) {
            return false;
        }
        if (!$context->isInsert) {
            return !$context->wasVisible
                && in_array($context->trigger, [Ledger::TRIGGER_THREAD, Ledger::TRIGGER_POST], true);
        }
        return true;
    }

    /**
     * Whether any event row carries a usergroup restriction, so the earner's
     * groups need loading.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    protected function needsGroups(array $rows): bool
    {
        foreach ($rows as $row) {
            $rawGroups = $row['usergroup_ids'] ?? null;
            if (is_string($rawGroups)
                ? ($rawGroups !== '' && $rawGroups !== '[]' && $rawGroups !== 'null')
                : !empty($rawGroups)
            ) {
                return true;
            }
        }
        return false;
    }

    protected function dedupeKeyUsed(
        int $userId,
        string $trigger,
        string $contentType,
        int $contentId,
        string $dedupeKey
    ): bool {
        return (bool)$this->db->fetchOne(
            'SELECT transaction_id FROM xf_oc_transaction'
            . ' WHERE user_id = ? AND `trigger` = ? AND content_type = ? AND content_id = ? AND note = ? LIMIT 1',
            [$userId, $trigger, substr($contentType, 0, 25), $contentId, substr($dedupeKey, 0, 255)]
        );
    }

    /**
     * Primary + secondary group ids of the earner, for usergroup-scoped
     * events. Only called when at least one event carries a restriction.
     */
    protected function loadEarnerGroupIds(int $userId): array
    {
        try {
            $user = $this->app->em()->find('XF:User', $userId);
            if (!$user) {
                return [];
            }
            return array_values(array_unique(array_merge(
                [(int)$user->user_group_id],
                array_map('intval', (array)$user->secondary_group_ids)
            )));
        } catch (\Throwable $e) {
            \XF::logException($e, false, 'OpenCredits earner groups lookup failed: ');
            return [];
        }
    }

    protected function passesDailyLimit(
        int $userId,
        string $trigger,
        int $maxPerDay,
        int $currencyId
    ): bool {
        if ($maxPerDay <= 0) {
            return true;
        }
        $count = (int)$this->db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_transaction WHERE user_id = ? AND currency_id = ? AND log_date >= ?'
            . ' AND note != ? AND `trigger` = ?',
            [$userId, $currencyId, call_user_func($this->dayStart), Ledger::NOTE_BACKFILL, $trigger]
        );
        return $count < $maxPerDay;
    }
}
