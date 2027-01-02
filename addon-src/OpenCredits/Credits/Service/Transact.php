<?php

namespace OpenCredits\Credits\Service;

use XF\Service\AbstractService;

/**
 * Façade for every money path. Award decisions live in Service/Earning;
 * balance changes, the xf_user.oc_credits mirror and xf_oc_transaction rows
 * are authored only by Service/LedgerWrite.php; member mints also pass
 * through Service/InflationMint.php.
 */
class Transact extends AbstractService
{
    /**
     * Balances for a user across currencies, cached per request.
     * Each row: currency_id, title, prefix, suffix, decimals, is_primary, balance.
     */
    public function balancesFor(int $userId, bool $visibleOnly): array
    {
        if ($userId <= 0) {
            return [];
        }
        return $this->requestCache()->balances($userId, $visibleOnly, function () use ($userId, $visibleOnly): array {
            return $this->db()->fetchAll(
                'SELECT c.currency_id, c.title, c.prefix, c.suffix, c.decimals, c.is_primary,'
                . ' COALESCE(b.balance, 0) AS balance'
                . ' FROM xf_oc_currency AS c'
                . ' LEFT JOIN xf_oc_balance AS b ON b.currency_id = c.currency_id AND b.user_id = ?'
                . ' WHERE c.active = 1' . ($visibleOnly ? ' AND c.visible = 1' : '')
                . ' ORDER BY c.currency_id',
                $userId
            );
        });
    }

    public function requestCache(): RequestCache
    {
        return RequestCache::instance();
    }

    /**
     * Bulk-fill the balance cache for many users in two small queries.
     * Thread views call this once per page so the postbit's per-author
     * getter hits cache instead of issuing one query per author (N+1).
     * Users/currencies already cached are skipped; unknown ids simply get
     * zero-balance rows like balancesFor() returns.
     */
    public function preloadBalances(array $userIds, bool $visibleOnly = true): void
    {
        $cache = $this->requestCache();
        $missing = [];
        foreach ($userIds as $id) {
            $id = (int)$id;
            if ($id > 0 && !$cache->hasBalances($id, $visibleOnly)) {
                $missing[$id] = $id;
            }
        }
        if (!$missing) {
            return;
        }
        $currencies = $this->db()->fetchAll(
            'SELECT currency_id, title, prefix, suffix, decimals, is_primary FROM xf_oc_currency WHERE active = 1'
            . ($visibleOnly ? ' AND visible = 1' : '')
            . ' ORDER BY currency_id'
        );
        $balances = [];
        if ($currencies) {
            $placeholders = implode(',', array_fill(0, count($missing), '?'));
            foreach ($this->db()->fetchAll(
                'SELECT user_id, currency_id, balance FROM xf_oc_balance'
                . " WHERE user_id IN ({$placeholders})",
                array_values($missing)
            ) as $row) {
                $balances[(int)$row['user_id']][(int)$row['currency_id']] = $row['balance'];
            }
        }
        foreach ($missing as $id) {
            $rows = [];
            foreach ($currencies as $currency) {
                $cid = (int)$currency['currency_id'];
                $rows[] = [
                    'currency_id' => $cid,
                    'title' => (string)$currency['title'],
                    'prefix' => (string)$currency['prefix'],
                    'suffix' => (string)$currency['suffix'],
                    'decimals' => (int)$currency['decimals'],
                    'is_primary' => (int)$currency['is_primary'],
                    // Same shape the lazy query's COALESCE(..., 0) returns:
                    // the balance column is decimal(10,2), so a missing row
                    // is the string '0.00', not a float.
                    'balance' => $balances[$id][$cid] ?? '0.00',
                ];
            }
            $cache->storeBalances($id, $visibleOnly, $rows);
        }
    }

    public function primaryCurrencyId(): int
    {
        return $this->requestCache()->primaryCurrencyId(function (): int {
            try {
                $id = (int)$this->db()->fetchOne(
                    'SELECT currency_id FROM xf_oc_currency WHERE is_primary = 1 LIMIT 1'
                );
            } catch (\Throwable $e) {
                $id = 0;
            }
            return $id > 0 ? $id : 1;
        });
    }

    /**
     * Active event rows for a trigger, with their currency, from the
     * request cache. Earning's award loop and AwardScope's node-context
     * question read the same rows, so a content save pays for one query.
     *
     * @return array<int,array<string,mixed>>
     */
    public function eventRowsForTrigger(string $trigger): array
    {
        return $this->requestCache()->eventRows($trigger, function () use ($trigger): array {
            // Event configs are request-static: bulk content saves must not
            // refetch identical rows per save. Admin event saves run in their
            // own requests, so no invalidation is needed here.
            return $this->db()->fetchAll(
                'SELECT e.*, c.decimals, c.title AS currency_title,'
                . ' c.prefix AS currency_prefix, c.suffix AS currency_suffix'
                . ' FROM xf_oc_event AS e'
                . ' INNER JOIN xf_oc_currency AS c ON c.currency_id = e.currency_id AND c.active = 1'
                . ' WHERE e.`trigger` = ? AND e.active = 1 ORDER BY e.event_id',
                $trigger
            );
        });
    }

    /**
     * Awards EVERY active event registered for the trigger (e.g. a thread
     * event in each currency). Returns true if at least one applied.
     *
     * Thin delegate for direct integrators: builds the context with the
     * default raw content facts (visible, not a first post). $nodeId and
     * $userGroupIds scope events carrying forum/group restrictions; $dedupeKey
     * (e.g. a per-reactor marker) is stored in the ledger note and skips the
     * award when an identical row already exists.
     */
    public function awardByTrigger(
        string $trigger,
        int $userId,
        int $contentId = 0,
        string $contentType = '',
        int $nodeId = 0,
        array $userGroupIds = [],
        ?string $dedupeKey = null
    ): bool {
        return $this->award(new EarningContext(
            $trigger,
            $userId,
            $contentId,
            $contentType,
            $nodeId,
            $userGroupIds,
            $dedupeKey
        ));
    }

    /**
     * Context-based award entry: the Earning module owns the full decision
     * chain, with raw visibility/first-post facts defaulting to visible and
     * not a first post on EarningContext.
     */
    public function award(EarningContext $context): bool
    {
        return $this->earning()->award($context);
    }

    /**
     * The earning module. Owns award eligibility (scope, visibility,
     * first-post), daily limits, dedupe, clamp and alert dispatch; the award
     * write shares the privileged adjust writer with locked-row standing on.
     */
    public function earning(): Earning
    {
        return new Earning(
            $this->db(),
            $this->app,
            function (string $trigger): array {
                return $this->eventRowsForTrigger($trigger);
            },
            function (
                int $userId,
                int $currencyId,
                float $amount,
                string $trigger,
                int $contentId,
                string $note,
                string $contentType,
                bool $respectInflation
            ): ?float {
                $credited = null;
                if (!$this->writeAdjustment(
                    $userId,
                    $currencyId,
                    $amount,
                    $trigger,
                    $contentId,
                    $note,
                    $contentType,
                    $respectInflation,
                    $credited,
                    true
                )) {
                    return null;
                }
                return (float)$credited;
            },
            $this->earnAlert(),
            function (): int {
                return self::dayStart();
            },
            function (): int {
                return $this->primaryCurrencyId();
            },
            function (): array {
                return $this->inflationMint()->settings();
            }
        );
    }

    /**
     * The earn-alert module: the one owner of award and transfer alert
     * payloads and delivery.
     */
    public function earnAlert(): EarnAlert
    {
        return new EarnAlert($this->app);
    }

    /**
     * Current balance for a user/currency, read directly (missing row = 0).
     * Integrators: check this before charging if you need a pre-write
     * balance; adjust() still enforces the currency's allow_negative policy.
     * Note the check holds no lock, so re-verify after concurrent writes.
     */
    public function getBalance(int $userId, int $currencyId): float
    {
        if ($userId <= 0) {
            return 0.0;
        }
        return (float)$this->db()->fetchOne(
            'SELECT COALESCE(balance, 0) FROM xf_oc_balance WHERE user_id = ? AND currency_id = ?',
            [$userId, $currencyId]
        );
    }

    /**
     * Apply a balance change. $respectInflation is used by member-facing
     * earning paths: it clamps the credit to the primary currency's balance
     * cap and daily faucet. Admin/integrator calls leave it false (trusted)
     * and are never gated by account standing. $credited receives the amount
     * actually credited (after clamping). Both the mint clamp/faucet row and
     * the ledger write go through InflationMint and LedgerWrite under the
     * currency's overdraft policy.
     */
    public function adjust(int $userId, int $currencyId, float $amount, string $trigger, int $contentId = 0, string $note = '', string $contentType = '', bool $respectInflation = false, &$credited = null): bool
    {
        return $this->writeAdjustment(
            $userId,
            $currencyId,
            $amount,
            $trigger,
            $contentId,
            $note,
            $contentType,
            $respectInflation,
            $credited,
            false
        );
    }

    /**
     * Shared award/adjust writer. $requireStanding enforces AccountStanding
     * on the same locked xf_user row as the movement, which the Earning module
     * opts into; the public privileged adjust() keeps it off.
     */
    protected function writeAdjustment(
        int $userId,
        int $currencyId,
        float $amount,
        string $trigger,
        int $contentId,
        string $note,
        string $contentType,
        bool $respectInflation,
        &$credited,
        bool $requireStanding
    ): bool {
        if ($userId <= 0 || $amount == 0.0) {
            return false;
        }

        $db = $this->db();
        $db->beginTransaction();
        try {
            $user = $db->fetchRow(
                'SELECT user_id, user_state, is_banned FROM xf_user WHERE user_id = ? FOR UPDATE',
                $userId
            );
            if (!$user) {
                $db->rollBack();
                return false;
            }
            if ($requireStanding && !AccountStanding::canEarn(
                (string)$user['user_state'],
                !empty($user['is_banned'])
            )) {
                $db->rollBack();
                return false;
            }
            // Quantize to the currency's smallest unit so the ledger never
            // holds sub-decimal values that would display misleadingly
            // (e.g. 0.50 stored on a 0-decimal currency renders as "1").
            // Inactive currencies fail closed: awards skip them upstream and
            // direct writes are refused here.
            $currency = $db->fetchRow(
                'SELECT decimals, active FROM xf_oc_currency WHERE currency_id = ?',
                $currencyId
            );
            if (!$currency || !(int)$currency['active']) {
                $db->rollBack();
                return false;
            }
            $decimals = (int)$currency['decimals'];
            $amount = round($amount, $decimals);
            if ($amount == 0.0) {
                $db->rollBack();
                return false;
            }
            $creditedAmount = null;
            $verdict = $this->inflationMint()->commitPartial(
                $userId,
                $currencyId,
                $amount,
                $decimals,
                [
                    'trigger' => $trigger,
                    'content_type' => $contentType,
                    'content_id' => $contentId,
                    'note' => $note,
                    'overdraft' => 'currency',
                ],
                $respectInflation,
                $creditedAmount
            );
            if ($verdict !== 'ok') {
                $db->rollBack();
                return false;
            }
            $db->commit();
            $credited = $creditedAmount;
            $this->requestCache()->invalidate();
            $this->fireAdjustEvent([$userId, $currencyId, $creditedAmount, $trigger, $contentId]);
            return true;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    public function transfer(int $fromUserId, int $toUserId, float $amount, int $currencyId = 1): bool
    {
        if ($fromUserId === $toUserId || $amount <= 0) {
            return false;
        }
        $db = $this->db();
        $db->beginTransaction();
        try {
            $first = min($fromUserId, $toUserId);
            $second = max($fromUserId, $toUserId);
            $locked = $db->fetchAll(
                'SELECT user_id, user_state, is_banned FROM xf_user'
                . ' WHERE user_id IN (?, ?) ORDER BY user_id FOR UPDATE',
                [$first, $second]
            );
            if (count($locked) !== 2) {
                $db->rollBack();
                return false;
            }
            // Account standing is enforced here, not only in the controller,
            // so integrators calling the service cannot bypass it. The state
            // comes from the locked row, so a concurrent ban cannot slip in
            // between the check and the write.
            foreach ($locked AS $row) {
                $allowed = (int)$row['user_id'] === $fromUserId
                    ? AccountStanding::canSend((string)$row['user_state'], !empty($row['is_banned']))
                    : AccountStanding::canReceive((string)$row['user_state'], !empty($row['is_banned']));
                if (!$allowed) {
                    $db->rollBack();
                    return false;
                }
            }
            $applied = null;
            $verdict = $this->ledgerWrite()->commit([
                'currency_id' => $currencyId,
                'trigger' => Ledger::TRIGGER_TRANSFER,
                'overdraft' => 'never',
                'legs' => [
                    ['user_id' => $fromUserId, 'amount' => -$amount, 'content_id' => $toUserId],
                    ['user_id' => $toUserId, 'amount' => $amount, 'content_id' => $fromUserId],
                ],
            ], $applied);
            if ($verdict !== 'ok') {
                $db->rollBack();
                return false;
            }
            // LedgerWrite quantized the legs; post-commit hooks and the alert
            // report what actually moved.
            $amount = (float)$applied[1]['amount'];
            $db->commit();
            $this->fireAdjustEvent([$fromUserId, $currencyId, -$amount, Ledger::TRIGGER_TRANSFER, $toUserId]);
            $this->fireAdjustEvent([$toUserId, $currencyId, $amount, Ledger::TRIGGER_TRANSFER, $fromUserId]);
            $sender = $this->app->em()->find('XF:User', $fromUserId);
            $currency = $this->currencyAlertFacts($currencyId);
            $this->earnAlert()->send(
                userId: $toUserId,
                amount: $amount,
                currencyId: $currencyId,
                currencyTitle: $currency['currencyTitle'],
                prefix: $currency['prefix'],
                suffix: $currency['suffix'],
                decimals: $currency['decimals'],
                trigger: Ledger::TRIGGER_TRANSFER,
                sender: $sender ?: null,
                reason: 'Transfer from ' . ($sender ? $sender->username : 'a member')
            );
            return true;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * Currency metadata for an earn alert, with the same defaults when the
     * currency entity cannot be loaded.
     *
     * @return array{currencyTitle: string, prefix: string, suffix: string, decimals: int}
     */
    protected function currencyAlertFacts(int $currencyId): array
    {
        $currency = $this->app->em()->find('OpenCredits\Credits:Currency', $currencyId);
        if (!$currency) {
            return [
                'currencyTitle' => 'Credits',
                'prefix' => '',
                'suffix' => '',
                'decimals' => 2,
            ];
        }
        return [
            'currencyTitle' => (string)$currency->title,
            'prefix' => (string)$currency->prefix,
            'suffix' => (string)$currency->suffix,
            'decimals' => (int)$currency->decimals,
        ];
    }

    /**
     * Content-charge module for [charge] premium content. Owns the post price
     * and the purchase; the legacy wrappers below keep existing callers and
     * tests on their entry points.
     */
    public function contentCharge(): ContentCharge
    {
        return $this->requestCache()->contentCharge(function (): ContentCharge {
            return new ContentCharge(
                $this->db(),
                $this->ledgerWrite(),
                function (int $userId, int $currencyId, float $amount, string $contentType, int $contentId): void {
                    $this->fireAdjustEvent([$userId, $currencyId, $amount, Ledger::TRIGGER_CHARGE, $contentId]);
                },
                fn (): int => $this->primaryCurrencyId(),
                fn (int $userId, int $currencyId): float => $this->getBalance($userId, $currencyId)
            );
        });
    }

    /**
     * Charges a member to unlock premium content and credits the author.
     * Idempotent per (content, payer, currency): a member never pays twice
     * for the same content, even if its price changes. Never overdraws.
     *
     * Returns 'ok', 'already_paid', 'self', 'no_funds', 'invalid' or
     * 'invalid_author' (the payer may not unlock, or the author may not
     * receive credits).
     */
    public function chargeForContent(
        int $fromUserId,
        int $toUserId,
        int $currencyId,
        float $amount,
        string $contentType,
        int $contentId
    ): string {
        return $this->contentCharge()->purchase(
            $fromUserId,
            $toUserId,
            $currencyId,
            $amount,
            $contentType,
            $contentId
        );
    }

    /**
     * Fires a post-commit event without letting a listener turn a completed
     * charge into a reported failure.
     */
    protected function fireAdjustEvent(array $args): void
    {
        try {
            $this->app->fire('oc_credits_adjust', $args);
        } catch (\Throwable $e) {
            \XF::logException($e, false, 'OpenCredits adjust event failed: ');
        }
    }

    /**
     * Whether the member has already unlocked this content item (any price).
     * Pass $currencyId = 0 to ignore the currency (used before resolving the
     * primary currency so existing buyers keep access).
     */
    public function hasPaidForContent(int $userId, string $contentType, int $contentId, int $currencyId = 0): bool
    {
        return $this->contentCharge()->hasPaid($userId, $contentType, $contentId, $currencyId);
    }

    /**
     * Number of members who have unlocked a content item at a given price.
     * Intended for the author-facing stats line.
     */
    public function unlockCountFor(string $contentType, int $contentId, int $currencyId, float $amount): int
    {
        return $this->contentCharge()->unlockCount($contentType, $contentId, $currencyId, $amount);
    }

    /**
     * Redeems a coupon code for a member. Owns its transaction and locks the
     * code row, so limited-use caps stay exact under concurrency.
     *
     * Returns 'ok' or a failure code: 'not_found', 'inactive', 'expired',
     * 'exhausted', 'already_redeemed', 'ineligible', 'invalid_amount',
     * 'capped'. On 'ok', $granted receives ['amount', 'currency_id'] for the
     * result view. 'capped' leaves the code unused so it can be redeemed
     * after spending.
     */
    public function redeem(int $userId, string $code, ?array &$granted = null): string
    {
        $granted = null;
        if ($userId <= 0) {
            return 'not_found';
        }
        $code = \OpenCredits\Credits\Entity\Code::normalize($code);
        if ($code === '') {
            return 'not_found';
        }

        $db = $this->db();
        $db->beginTransaction();
        try {
            $row = $db->fetchRow(
                'SELECT * FROM xf_oc_code WHERE code = ? FOR UPDATE',
                $code
            );
            if (!$row) {
                $db->rollBack();
                return 'not_found';
            }
            if (!(int)$row['active']) {
                $db->rollBack();
                return 'inactive';
            }
            if ((int)$row['expiry_date'] > 0 && (int)$row['expiry_date'] <= \XF::$time) {
                $db->rollBack();
                return 'expired';
            }
            $already = (int)$db->fetchOne(
                'SELECT COUNT(*) FROM xf_oc_transaction'
                . ' WHERE user_id = ? AND `trigger` = ? AND content_id = ?',
                [$userId, Ledger::TRIGGER_REDEEM, (int)$row['code_id']]
            );
            if ($already > 0) {
                $db->rollBack();
                return 'already_redeemed';
            }
            if ((int)$row['max_uses'] > 0 && (int)$row['uses'] >= (int)$row['max_uses']) {
                $db->rollBack();
                return 'exhausted';
            }

            $userRow = $db->fetchRow(
                'SELECT user_id, user_state, is_banned FROM xf_user WHERE user_id = ? FOR UPDATE',
                $userId
            );
            if (!$userRow) {
                $db->rollBack();
                return 'invalid_amount';
            }
            // Redeeming is earning: the same verdict as awards, enforced at
            // the locked row so an integrator cannot skip the controller.
            if (!AccountStanding::canEarn((string)$userRow['user_state'], !empty($userRow['is_banned']))) {
                $db->rollBack();
                return 'ineligible';
            }
            $currencyId = (int)$row['currency_id'];
            $currency = $db->fetchRow(
                'SELECT decimals, active, allow_negative FROM xf_oc_currency WHERE currency_id = ?',
                $currencyId
            );
            if (!$currency || !(int)$currency['active']) {
                $db->rollBack();
                return 'invalid_amount';
            }
            $amount = round((float)$row['amount'], (int)$currency['decimals']);
            if ($amount <= 0) {
                $db->rollBack();
                return 'invalid_amount';
            }
            // Redeem is all-or-nothing — a capped code stays unused instead
            // of half-consumed — while adjust() takes partial credit; the
            // shared mint module owns the clamp, ledger commit and faucet row.
            // Faucet rows only when the faucet is on (historic redeem
            // behavior); adjust() alone keeps the always-track ledger for a
            // mid-day faucet switch-on.
            $verdict = $this->inflationMint()->commitAllOrNothing(
                $userId,
                $currencyId,
                $amount,
                (int)$currency['decimals'],
                [
                    'trigger' => Ledger::TRIGGER_REDEEM,
                    'content_type' => 'code',
                    'content_id' => (int)$row['code_id'],
                    'note' => 'code #' . (int)$row['code_id'],
                ]
            );
            if ($verdict === 'capped') {
                $db->rollBack();
                return 'capped';
            }
            if ($verdict !== 'ok') {
                $db->rollBack();
                return 'invalid_amount';
            }
            $db->query(
                'UPDATE xf_oc_code SET uses = uses + 1 WHERE code_id = ?',
                (int)$row['code_id']
            );
            $db->commit();
            $this->requestCache()->invalidate();
            $this->fireAdjustEvent([$userId, $currencyId, $amount, Ledger::TRIGGER_REDEEM, (int)$row['code_id']]);
            $granted = ['amount' => $amount, 'currency_id' => $currencyId];
            return 'ok';
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * The ledger write module. Callers keep their own transaction, side
     * tables and post-commit event; the module drops the request cache.
     */
    public function ledgerWrite(): LedgerWrite
    {
        return new LedgerWrite($this->db(), function (): int {
            return $this->primaryCurrencyId();
        }, $this->requestCache());
    }

    /**
     * Shared member-mint module: inflation settings/applicability, the
     * clamp verdict, the LedgerWrite commit and faucet tracking.
     */
    public function inflationMint(): InflationMint
    {
        return new InflationMint(
            $this->db(),
            $this->app->options(),
            function (): int {
                return $this->primaryCurrencyId();
            },
            $this->ledgerWrite(),
            function (): int {
                return self::dayStart();
            }
        );
    }

    /**
     * Historical-backfill runner. The admin Tools action goes through this
     * module; the controller only parses the form and maps the verdict.
     */
    public function backfillRunner(): BackfillRunner
    {
        return new BackfillRunner($this->db(), $this->ledgerWrite());
    }

    /**
     * Demurrage runner for the whole pass. The cron job, admin Tools action,
     * and CLI command all go through this module; the legacy wrappers below
     * keep existing callers and the characterization tests on their entry
     * points without exposing the token/cursor protocol.
     */
    public function demurrageRunner(): DemurrageRunner
    {
        $currencyId = $this->primaryCurrencyId();
        $db = $this->db();

        return new DemurrageRunner(
            $db,
            function (): array {
                return $this->inflationMint()->settings();
            },
            $currencyId,
            $this->ledgerWrite(),
            function (int $userId, float $amount) use ($currencyId): void {
                $this->fireAdjustEvent([$userId, $currencyId, -$amount, Ledger::TRIGGER_DEMURRAGE, 0]);
            }
        );
    }

    /**
     * Snapshot for the admin Tools page. Delegates to the runner so the
     * in-flight cursor exclusion has a single owner.
     */
    public function demurragePreview(): array
    {
        return $this->demurrageRunner()->preview();
    }

    /**
     * One batch, kept for the characterization tests and existing callers.
     * A zero budget makes the module stop after its first batch.
     */
    public function demurrageStep(int $batchSize = 500, bool $ignoreInterval = false): array
    {
        return $this->demurrageRunner()->run($batchSize, $ignoreInterval, 0);
    }

    /**
     * Run the whole pass within an optional time budget.
     */
    public function runDemurrage(int $batchSize = 500, bool $ignoreInterval = false, ?int $timeBudget = null): array
    {
        return $this->demurrageRunner()->run($batchSize, $ignoreInterval, $timeBudget);
    }

    /**
     * Start of the current earning day as a UTC timestamp. Follows the
     * ocDayBoundary option: shared UTC midnight (default, ungameable),
     * board time-zone midnight, or a fixed UTC offset in hours.
     */
    public static function dayStart(): int
    {
        $now = \XF::$time;
        $mode = 'utc';
        $offsetHours = 0;
        $tzName = '';
        try {
            $options = \XF::app()->options();
            $mode = (string)($options->ocDayBoundary ?? 'utc');
            $offsetHours = (int)($options->ocDayOffsetHours ?? 0);
            $tzName = (string)($options->guestTimeZone ?? '');
        } catch (\Throwable $e) {
            $mode = 'utc';
        }
        return self::dayStartAt($now, $mode, $offsetHours, $tzName);
    }

    /**
     * Pure boundary math, split out of dayStart() so it can be unit-tested
     * without booting XenForo. Unknown or invalid input falls back to UTC
     * midnight, the safe, ungameable default.
     *
     * @param int $now Unix timestamp to resolve the day start for
     * @param string $mode 'utc' | 'board' | 'fixed'
     * @param int $offsetHours Fixed offset hours (clamped to -12..+14)
     * @param string $tzName Board time zone name (empty = UTC)
     */
    public static function dayStartAt(int $now, string $mode, int $offsetHours = 0, string $tzName = ''): int
    {
        if ($mode === 'board') {
            try {
                $tz = new \DateTimeZone($tzName !== '' ? $tzName : 'UTC');
                $midnight = (new \DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0);
                return (int)$midnight->format('U');
            } catch (\Throwable $e) {
                // Invalid time zone name: fall through to the UTC default.
            }
        } elseif ($mode === 'fixed') {
            $offsetHours = max(-12, min(14, $offsetHours));
            $shifted = $now + $offsetHours * 3600;
            return $shifted - ($shifted % 86400) - $offsetHours * 3600;
        }
        return $now - ($now % 86400);
    }

    /**
     * Actual member credit after the balance cap and daily faucet.
     * Historic signature kept for integrators: $faucetRemaining is today's
     * remaining allowance (PHP_FLOAT_MAX disables the faucet). New code
     * should call InflationClamp::credited() directly.
     */
    public static function calculateCredit(
        float $requested,
        float $balance,
        float $cap,
        float $faucetRemaining,
        int $decimals
    ): float {
        if ($faucetRemaining == 0.0) {
            return 0.0;
        }
        // Negative or PHP_FLOAT_MAX sentinel: faucet disabled, ignore it
        // (historic behavior); only a finite positive remainder clamps.
        $faucet = ($faucetRemaining < 0.0 || $faucetRemaining >= (PHP_FLOAT_MAX / 2))
            ? 0.0
            : $faucetRemaining;
        return InflationClamp::credited($requested, $balance, 0.0, $cap, $faucet, $decimals);
    }

    /**
     * Round down to the currency's smallest unit. Kept here for integrators;
     * new code should call InflationClamp::floorToDecimals() directly.
     */
    public static function floorToDecimals(float $value, int $decimals): float
    {
        return InflationClamp::floorToDecimals($value, $decimals);
    }

    /**
     * Demurrage burn for a balance. Kept for integrators; the runner owns
     * the math so previews and passes cannot drift.
     */
    public static function calculateDemurrage(float $balance, float $rate, int $decimals): float
    {
        return DemurrageRunner::burn($balance, $rate, $decimals);
    }

    /**
     * Daily login delegate: the Earning module owns standing/registration-day
     * eligibility from the locked row, the recheck, the award, and the
     * faucet-bound claim marker. Kept as the public integrator entry point.
     */
    public function awardDailyLoginIfNeeded(int $userId): bool
    {
        return $this->earning()->awardDailyLoginIfNeeded($userId);
    }

    /**
     * Compatibility delegate to the prune module, for integrators holding this
     * entry point; the admin path and tests call historyPrune() directly.
     * Returns ['snapshots' => upserted, 'deleted' => rows, 'next' => ?].
     */
    public function pruneHistory(int $cutoff, int $startAfterUserId = 0, int $batchSize = 0): array
    {
        return $this->historyPrune()->prune($cutoff, $startAfterUserId, $batchSize);
    }

    /**
     * History prune module for the admin Tools page, preview included.
     */
    public function historyPrune(): HistoryPrune
    {
        return new HistoryPrune($this->db(), function (): int {
            return self::dayStart();
        });
    }

    /**
     * Recomputes cached balances from snapshots plus the transaction log, including the
     * legacy primary-currency column.
     *
     * Single-pass when $batchSize <= 0 (small boards, CLI, tests). With a
     * batch size, rebuilds one user-id range per call so huge ledgers
     * complete across requests instead of one giant transaction: returns
     * ['rows' => rebuilt rows, 'next' => next startAfterUserId or null].
     */
    public function rebuildAllBalances(int $startAfterUserId = 0, int $batchSize = 0): array
    {
        $db = $this->db();
        if ($batchSize <= 0) {
            $db->beginTransaction();
            try {
                // Lock users first (ascending) so concurrent awards, which lock
                // the user row then the balance row, cannot deadlock with this
                // rebuild (which used to lock balances first).
                $db->query('SELECT user_id FROM xf_user ORDER BY user_id FOR UPDATE');
                // Live members only: ledger rows for deleted users stay as
                // financial history but must not resurrect balance rows (the
                // demurrage burn skips orphans the same way).
                $rows = $this->ledgerWrite()->rebuildBalances();
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }
            $this->requestCache()->invalidate();
            return ['rows' => $rows, 'next' => null];
        }

        $maxUserId = max(
            (int)$db->fetchOne('SELECT MAX(user_id) FROM xf_user'),
            (int)$db->fetchOne('SELECT MAX(user_id) FROM xf_oc_transaction'),
            (int)$db->fetchOne('SELECT MAX(user_id) FROM xf_oc_snapshot')
        );
        $endUserId = $startAfterUserId + $batchSize;
        $db->beginTransaction();
        try {
            $db->query(
                'SELECT user_id FROM xf_user WHERE user_id > ? AND user_id <= ? ORDER BY user_id FOR UPDATE',
                [$startAfterUserId, $endUserId]
            );
            $rows = $this->ledgerWrite()->rebuildBalances($startAfterUserId, $endUserId);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        $this->requestCache()->invalidate();
        return ['rows' => $rows, 'next' => $endUserId >= $maxUserId ? null : $endUserId];
    }

    /**
     * Full rebuild in batches (CLI, admin). Loops single-range rebuilds so
     * each transaction stays small.
     */
    public function rebuildAllBalancesFully(int $batchSize = 5000): int
    {
        $rows = 0;
        $next = 0;
        do {
            $result = $this->rebuildAllBalances($next, $batchSize);
            $rows += $result['rows'];
            $next = $result['next'];
        } while ($next !== null);
        return $rows;
    }

    /**
     * Rebuild ranges until finished or out of time, always at least one. A
     * range that fails after others committed asks to be resumed so their row
     * count is kept; one that fails first thing throws.
     *
     * @param array{next: int, rows: int} $state Start with both at 0.
     * @return array{done: bool, state: array{next: int, rows: int}}
     */
    public function rebuildStep(array $state, float $maxRunTime, int $batchSize = 5000): array
    {
        $started = microtime(true);
        $progressed = false;
        do {
            try {
                $result = $this->rebuildAllBalances($state['next'], $batchSize);
            } catch (\Throwable $e) {
                if (!$progressed) {
                    throw $e;
                }
                \XF::logException($e, false, 'OpenCredits rebuild paused: ');
                return ['done' => false, 'state' => $state];
            }
            $state['rows'] += $result['rows'];
            if ($result['next'] === null) {
                return ['done' => true, 'state' => $state];
            }
            $state['next'] = $result['next'];
            $progressed = true;
        } while (microtime(true) - $started < $maxRunTime);

        return ['done' => false, 'state' => $state];
    }
}
