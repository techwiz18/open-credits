<?php

namespace OpenCredits\Credits\Service;

/**
 * The one award decision chain: eligibility (visibility, first post, forum and
 * group scope), daily limits, dedupe keys, inflation/faucet clamping, and alert
 * dispatch. Account standing is enforced by the award write on the same locked
 * user row as the ledger movement, so this module never trusts an unlocked
 * entity read for it.
 *
 * Also owns the once-a-day login lifecycle: standing and registration-day
 * suppression from the locked user row, the lock/recheck, the award, and the
 * faucet-bound claim marker.
 *
 * Callers supply an EarningContext with the raw facts; Transact's
 * awardByTrigger(), award() and awardDailyLoginIfNeeded() are the public
 * entry points.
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

    /** @var EarnAlert The one owner of earn-alert payloads and delivery. */
    protected $alerts;

    /** @var callable(): int Start of the current earning day. */
    protected $dayStart;

    /** @var callable(): int Primary currency id (inflation applies to it only). */
    protected $primaryCurrencyId;

    /** @var callable(): array Inflation settings, including the daily faucet. */
    protected $inflationSettings;

    /**
     * @param mixed $db
     * @param mixed $app
     * @param callable(string): array $eventRows
     * @param callable(int, int, float, string, int, string, string, bool): ?float $applyAward
     * @param EarnAlert $alerts
     * @param callable(): int $dayStart
     * @param callable(): int $primaryCurrencyId
     * @param callable(): array $inflationSettings
     */
    public function __construct(
        $db,
        $app,
        callable $eventRows,
        callable $applyAward,
        EarnAlert $alerts,
        callable $dayStart,
        callable $primaryCurrencyId,
        callable $inflationSettings
    ) {
        $this->db = $db;
        $this->app = $app;
        $this->eventRows = $eventRows;
        $this->applyAward = $applyAward;
        $this->alerts = $alerts;
        $this->dayStart = $dayStart;
        $this->primaryCurrencyId = $primaryCurrencyId;
        $this->inflationSettings = $inflationSettings;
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
                    $this->alerts->send(
                        userId: $userId,
                        amount: (float)$credited,
                        currencyId: (int)$row['currency_id'],
                        currencyTitle: (string)($row['currency_title'] ?? 'Credits'),
                        prefix: (string)($row['currency_prefix'] ?? ''),
                        suffix: (string)($row['currency_suffix'] ?? ''),
                        decimals: (int)($row['decimals'] ?? 2),
                        trigger: $context->trigger
                    );
                }
            }
        }
        return $applied;
    }

    /**
     * Daily login: exactly once per calendar day, regardless of event config.
     * Called from the visitor_setup listener (every request for logged-in
     * users). Fast path avoids the transaction when already awarded or
     * claimed; the user-row lock serializes concurrent first-requests of the
     * day, and standing plus registration-day suppression come from that
     * locked row.
     *
     * When the faucet clamps the award to zero, a claim marker is recorded so
     * later requests today short-circuit on the fast path instead of retrying
     * a write transaction on every page view. Cap-bound clamps leave no
     * marker: cap headroom can free later the same day. Ineligible members and
     * registration day leave no marker either.
     */
    public function awardDailyLoginIfNeeded(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $db = $this->db;
        $start = call_user_func($this->dayStart);
        $already = (int)$db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_transaction WHERE user_id = ? AND `trigger` = ? AND log_date >= ?',
            [$userId, Ledger::TRIGGER_DAILY_LOGIN, $start]
        );
        if ($already > 0) {
            return false;
        }
        $claimed = (int)$db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_daily_claim WHERE user_id = ? AND day_start = ?',
            [$userId, $start]
        );
        if ($claimed > 0) {
            return false;
        }
        $db->beginTransaction();
        try {
            $lockedUser = $db->fetchRow(
                'SELECT user_id, user_state, is_banned, register_date FROM xf_user WHERE user_id = ? FOR UPDATE',
                $userId
            );
            if (!$lockedUser
                || !AccountStanding::canEarn(
                    (string)$lockedUser['user_state'],
                    !empty($lockedUser['is_banned'])
                )
                || (int)$lockedUser['register_date'] >= $start
            ) {
                $db->commit();
                return false;
            }
            $recheck = (int)$db->fetchOne(
                'SELECT COUNT(*) FROM xf_oc_transaction WHERE user_id = ? AND `trigger` = ? AND log_date >= ?',
                [$userId, Ledger::TRIGGER_DAILY_LOGIN, $start]
            );
            if ($recheck > 0) {
                $db->commit();
                return false;
            }
            $recheckClaim = (int)$db->fetchOne(
                'SELECT COUNT(*) FROM xf_oc_daily_claim WHERE user_id = ? AND day_start = ?',
                [$userId, $start]
            );
            if ($recheckClaim > 0) {
                $db->commit();
                return false;
            }
            $awarded = $this->award(new EarningContext(
                Ledger::TRIGGER_DAILY_LOGIN,
                $userId,
                $userId
            ));
            $mark = InflationClamp::shouldMarkClaimed(
                $awarded,
                $this->hasActiveEvents(Ledger::TRIGGER_DAILY_LOGIN),
                true
            );
            if ($mark) {
                // Only faucet-bound clamps mark the day: faucet exhaustion
                // never frees the same day, but cap headroom can (a later
                // transfer, charge, or demurrage burn frees it), so a
                // cap-bound member retries instead of finding a stale
                // marker. Every amount must clamp on the faucet alone.
                $mark = $this->dailyAwardsFaucetBound($userId, $start);
            }
            if ($mark) {
                $db->query(
                    'INSERT IGNORE INTO xf_oc_daily_claim (user_id, day_start) VALUES (?, ?)',
                    [$userId, $start]
                );
            }
            $db->commit();
            return $awarded;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * Whether every active primary-currency daily_login event clamps to zero
     * on the faucet alone (cap ignored). Reads under the caller's locks.
     * Secondary-currency events need no check: with no clamp they either
     * awarded (contradicting the marker path) or are dust that never credits.
     */
    protected function dailyAwardsFaucetBound(int $userId, int $dayStart): bool
    {
        $primaryId = (int)call_user_func($this->primaryCurrencyId);
        $amounts = [];
        $decimals = 2;
        foreach (call_user_func($this->eventRows, Ledger::TRIGGER_DAILY_LOGIN) as $row) {
            if ((int)($row['currency_id'] ?? 0) === $primaryId) {
                $amounts[] = (float)($row['amount'] ?? 0);
                $decimals = (int)($row['decimals'] ?? $decimals);
            }
        }
        if ($amounts === []) {
            return true;
        }
        $settings = call_user_func($this->inflationSettings);
        $db = $this->db;
        $balance = (float)$db->fetchOne(
            'SELECT COALESCE(balance, 0) FROM xf_oc_balance WHERE user_id = ? AND currency_id = ? FOR UPDATE',
            [$userId, $primaryId]
        );
        $earnedToday = 0.0;
        if ($settings['faucet'] > 0) {
            $earnedToday = (float)$db->fetchOne(
                'SELECT COALESCE(amount, 0) FROM xf_oc_faucet'
                . ' WHERE user_id = ? AND currency_id = ? AND day_start = ? FOR UPDATE',
                [$userId, $primaryId, $dayStart]
            );
        }
        return InflationClamp::allFaucetBound($amounts, $balance, $earnedToday, $settings['faucet'], $decimals);
    }

    /**
     * Whether any active event exists for a trigger (used to tell "nothing
     * configured" apart from "configured but clamped to zero").
     */
    protected function hasActiveEvents(string $trigger): bool
    {
        return (bool)call_user_func($this->eventRows, $trigger);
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
