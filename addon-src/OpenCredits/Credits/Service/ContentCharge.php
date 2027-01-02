<?php

namespace OpenCredits\Credits\Service;

/**
 * One decision for [charge] premium content: what a member sees on a post,
 * what it costs them and what a purchase does. Render and the unlock POST act
 * on the same charge quote, so a locked box, an unlock and the charge row can
 * never disagree.
 *
 * Price rules: one purchase unlocks the whole post, so the post costs its
 * highest valid block at the currency's precision — otherwise a reader could
 * pay the cheapest block and read the rest. Non-positive, over-precise, and
 * malformed blocks are ignored. A purchase is idempotent per (content,
 * member, currency) and never overdraws, even when the currency allows a
 * negative balance.
 */
class ContentCharge
{
    /** Why a locked member cannot buy; in the order quote() applies them. */
    public const NO_CURRENCY = 'no_currency';
    public const NO_PRICE = 'no_price';
    public const GUEST = 'guest';
    public const STANDING = 'standing';
    public const AUTHOR_CANNOT_RECEIVE = 'author';
    public const NO_FUNDS = 'funds';

    /** @var mixed DB adapter */
    protected $db;

    /** @var LedgerWrite The one author of balances and ledger rows. */
    protected $ledgerWrite;

    /** @var callable(int, int, float, string, int): void Post-commit adjust event. */
    protected $postCommit;

    /**
     * Per-request prior-purchase answers: [contentType:contentId][userId].
     * Only the hasPaid fact is memoised, never the verdict — permissions can
     * differ within one request. Purchase clears the content's entry.
     *
     * @var array<string, array<string, bool>>
     */
    protected $paidMemo = [];

    /** @var callable(): int */
    protected $primaryCurrencyId;

    /** @var callable(int, int): float Member balance, by user and currency. */
    protected $balance;

    /** @var array<int, array<string, mixed>|null> */
    protected $currencyMemo = [];

    /** @var array<int, bool> */
    protected $receiveMemo = [];

    /**
     * @param mixed $db
     * @param callable(int, int, float, string, int): void $postCommit
     * @param callable(): int $primaryCurrencyId
     * @param callable(int, int): float $balance
     */
    public function __construct(
        $db,
        LedgerWrite $ledgerWrite,
        callable $postCommit,
        callable $primaryCurrencyId,
        callable $balance
    ) {
        $this->db = $db;
        $this->ledgerWrite = $ledgerWrite;
        $this->postCommit = $postCommit;
        $this->primaryCurrencyId = $primaryCurrencyId;
        $this->balance = $balance;
    }

    /**
     * Charge prices found in a message, using XenForo's own parser/AST so the
     * result matches what actually renders: `[code]`/`[plain]` contents are
     * skipped and malformed tags (e.g. spaces around `=`) are ignored.
     *
     * @return string[]
     */
    public static function amountsInMessage(string $message): array
    {
        try {
            $app = \XF::app();
            $parser = $app->bbCode()->parser();
            $rules = $app->bbCode()->rules('post:post');
            $ast = $parser->parse($message, $rules);
        } catch (\Throwable $e) {
            return [];
        }

        $amounts = [];
        self::collectAmounts($ast, $amounts);
        return array_values(array_unique($amounts));
    }

    /**
     * Highest valid price among raw block options, at the currency's
     * precision. Pure so the rules are unit-testable without XenForo.
     *
     * @param string[] $rawAmounts
     */
    public static function priceOf(array $rawAmounts, int $decimals): ?float
    {
        $decimals = max(0, $decimals);
        $max = null;
        foreach ($rawAmounts AS $raw) {
            $raw = trim((string)$raw);
            if ($raw === '' || !is_numeric($raw)) {
                continue;
            }
            $candidate = (float)$raw;
            if (!is_finite($candidate)
                || $candidate <= 0
                || abs($candidate - round($candidate, $decimals)) > 0.00001) {
                continue;
            }
            $candidate = round($candidate, $decimals);
            if ($max === null || $candidate > $max) {
                $max = $candidate;
            }
        }
        return $max;
    }

    /**
     * The stored post's price: the highest valid [charge] block in its
     * message, ignoring blocks inside a post quote.
     */
    public static function priceForMessage(string $message, int $decimals): ?float
    {
        return self::priceOf(self::amountsInMessage($message), $decimals);
    }

    /**
     * The charge quote: what this member sees and can buy on this content.
     * `price` and `currency_id` are resolved only for a locked member or the
     * author; `reason` is set only when locked and the member cannot buy.
     * The standing, receivability and balance reads are advisory: purchase()
     * re-checks under lock.
     *
     * Outside forum posts there is nothing to charge for: the block shows to
     * guests and to members who may view the add-on.
     *
     * @param mixed $content The rendered entity, if any
     * @param mixed $visitor
     * @param string|null $option The block's own price, shown when the post
     *        has no valid saved price
     *
     * @return array{verdict: string, reason: ?string, currency_id: int, price: ?float, balance: ?float, unlocks: int, earned: float}
     */
    public function quote($content, $visitor, ?string $option = null): array
    {
        $userId = (int)($visitor->user_id ?? 0);
        $quote = [
            'verdict' => ChargeAccess::DENIED,
            'reason' => null,
            'currency_id' => 0,
            'price' => null,
            'balance' => null,
            'unlocks' => 0,
            'earned' => 0.0,
        ];

        if (!is_object($content)
            || !method_exists($content, 'getEntityContentType')
            || $content->getEntityContentType() !== 'post'
        ) {
            if ($userId <= 0 || $visitor->hasPermission('general', 'ocView')) {
                $quote['verdict'] = ChargeAccess::BYPASS;
            }
            return $quote;
        }

        $verdict = $quote['verdict'] = $this->access($content, $visitor);
        $isAuthor = ChargeAccess::isAuthor($verdict);
        if ($verdict === ChargeAccess::DENIED || (ChargeAccess::allows($verdict) && !$isAuthor)) {
            return $quote;
        }

        $currencyId = (int)($this->primaryCurrencyId)();
        $currency = $this->activeCurrency($currencyId);
        $saved = null;
        if ($currency) {
            $decimals = (int)$currency['decimals'];
            $saved = $this->savedPrice($content, $decimals);
            $quote['currency_id'] = $currencyId;
            $quote['price'] = $saved ?? self::priceOf([(string)$option], $decimals);
        }

        if ($isAuthor) {
            if ($currency) {
                $stats = $this->memoUnlockStats('post', (int)$content->getEntityId(), $currencyId);
                $quote['unlocks'] = $stats['count'];
                $quote['earned'] = $stats['total'];
            }
            return $quote;
        }

        if ($currency && $userId > 0) {
            $quote['balance'] = (float)($this->balance)($userId, $currencyId);
        }

        if (!$currency) {
            $quote['reason'] = self::NO_CURRENCY;
        } elseif ($saved === null) {
            $quote['reason'] = self::NO_PRICE;
        } elseif ($userId <= 0) {
            $quote['reason'] = self::GUEST;
        } elseif (!AccountStanding::canUnlock((string)$visitor->user_state, !empty($visitor->is_banned))) {
            $quote['reason'] = self::STANDING;
        } elseif (!$this->authorCanReceive((int)$content->user_id)) {
            $quote['reason'] = self::AUTHOR_CANNOT_RECEIVE;
        } elseif ($quote['balance'] < $saved) {
            $quote['reason'] = self::NO_FUNDS;
        }

        return $quote;
    }

    /**
     * Buys the content at the quoted price. Status is 'ok', 'allowed' (nothing
     * to buy), 'denied', 'unavailable', 'price_changed' or 'no_funds'.
     *
     * @param mixed $content
     * @param mixed $visitor
     * @param string|null $seenPrice The price the member was shown; checked
     *        only when sent
     * @param callable(): void|null $beforePurchase Runs only when a purchase
     *        is about to be attempted, and may throw to stop it
     *
     * @return array{status: string, price: ?float, currency_id: int}
     */
    public function unlock($content, $visitor, ?string $seenPrice = null, ?callable $beforePurchase = null): array
    {
        $quote = $this->quote($content, $visitor);
        $result = static fn (string $status): array => [
            'status' => $status,
            'price' => $quote['price'],
            'currency_id' => $quote['currency_id'],
        ];

        if ($quote['verdict'] === ChargeAccess::DENIED) {
            return $result('denied');
        }
        $authorId = (int)($content->user_id ?? 0);
        if ($authorId <= 0) {
            return $result('unavailable');
        }
        if (ChargeAccess::allows($quote['verdict'])) {
            return $result('allowed');
        }

        switch ($quote['reason']) {
            case self::GUEST:
            case self::STANDING:
                return $result('denied');
            case self::NO_CURRENCY:
            case self::NO_PRICE:
            case self::AUTHOR_CANNOT_RECEIVE:
                return $result('unavailable');
        }

        if ($seenPrice !== null
            && (!is_numeric($seenPrice) || abs((float)$seenPrice - $quote['price']) > 0.00001)
        ) {
            return $result('price_changed');
        }
        if ($quote['reason'] === self::NO_FUNDS) {
            return $result('no_funds');
        }

        if ($beforePurchase) {
            $beforePurchase();
        }
        $status = $this->purchase(
            (int)$visitor->user_id,
            $authorId,
            $quote['currency_id'],
            $quote['price'],
            (string)$content->getEntityContentType(),
            (int)$content->getEntityId()
        );
        if ($status === 'ok' || $status === 'already_paid') {
            return $result('ok');
        }
        return $result($status === 'no_funds' ? 'no_funds' : 'unavailable');
    }

    /** @return array<string, mixed>|null */
    protected function activeCurrency(int $currencyId): ?array
    {
        if (!array_key_exists($currencyId, $this->currencyMemo)) {
            $row = $this->db->fetchRow(
                'SELECT decimals, active FROM xf_oc_currency WHERE currency_id = ?',
                $currencyId
            );
            $this->currencyMemo[$currencyId] = $row && (int)$row['active'] ? $row : null;
        }
        return $this->currencyMemo[$currencyId];
    }

    protected function authorCanReceive(int $authorId): bool
    {
        if (!array_key_exists($authorId, $this->receiveMemo)) {
            $row = $this->db->fetchRow(
                'SELECT user_state, is_banned FROM xf_user WHERE user_id = ?',
                $authorId
            );
            $this->receiveMemo[$authorId] = $row
                && AccountStanding::canReceive((string)$row['user_state'], !empty($row['is_banned']));
        }
        return $this->receiveMemo[$authorId];
    }

    /**
     * The saved post's price, cached per message at the currency's precision.
     *
     * @param mixed $content
     */
    protected function savedPrice($content, int $decimals): ?float
    {
        $message = (string)$content->message;
        $key = $content->getEntityContentType() . ':' . $content->getEntityId() . ':' . $decimals
            . ':' . md5($message);
        return RequestCache::instance()->price($key, function () use ($message, $decimals): ?float {
            return self::priceOf($this->amountsIn($message), $decimals);
        });
    }

    /**
     * Seam over the static parser call, so unit tests need no XenForo.
     *
     * @return string[]
     */
    protected function amountsIn(string $message): array
    {
        return self::amountsInMessage($message);
    }

    /** @return array{count: int, total: float} */
    protected function memoUnlockStats(string $contentType, int $contentId, int $currencyId): array
    {
        $key = $contentType . ':' . $contentId . ':' . $currencyId;
        return RequestCache::instance()->unlockStats($key, function () use ($contentType, $contentId, $currencyId): array {
            return $this->unlockStats($contentType, $contentId, $currencyId);
        });
    }

    /**
     * Charges a member to unlock premium content and credits the author.
     * Idempotent per (content, payer, currency): a member never pays twice
     * for the same content, even if its price changes. Never overdraws. The
     * charge row and the two ledger legs commit in one transaction through
     * LedgerWrite.
     *
     * Returns 'ok', 'already_paid', 'self', 'no_funds', 'invalid' or
     * 'invalid_author' (the payer may not unlock, or the author may not
     * receive credits).
     */
    public function purchase(
        int $fromUserId,
        int $toUserId,
        int $currencyId,
        float $amount,
        string $contentType,
        int $contentId
    ): string {
        if ($fromUserId <= 0 || $toUserId <= 0 || $contentId <= 0 || $amount <= 0 || $contentType === '') {
            return 'invalid';
        }
        if ($fromUserId === $toUserId) {
            return 'self';
        }
        $type = substr($contentType, 0, 25);
        $db = $this->db;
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
                return 'invalid_author';
            }
            foreach ($locked AS $row) {
                // The payer must be allowed to spend, the author to receive;
                // both verdicts read the locked row so a concurrent ban or
                // state change cannot race the write.
                $allowed = (int)$row['user_id'] === $fromUserId
                    ? AccountStanding::canUnlock((string)$row['user_state'], !empty($row['is_banned']))
                    : AccountStanding::canReceive((string)$row['user_state'], !empty($row['is_banned']));
                if (!$allowed) {
                    $db->rollBack();
                    return 'invalid_author';
                }
            }
            // Currency/rounding checks stay before already_paid to keep the
            // pre-cutover status order: inactive and zero-rounded prices win.
            $currency = $db->fetchRow(
                'SELECT decimals, active FROM xf_oc_currency WHERE currency_id = ?',
                $currencyId
            );
            if (!$currency || !(int)$currency['active']) {
                $db->rollBack();
                return 'invalid';
            }
            if (round($amount, (int)$currency['decimals']) <= 0) {
                $db->rollBack();
                return 'invalid';
            }
            // One purchase per content item, regardless of the price paid.
            $existing = $db->fetchOne(
                'SELECT charge_id FROM xf_oc_charge WHERE content_type = ? AND content_id = ?'
                . ' AND user_id = ? AND currency_id = ?',
                [$type, $contentId, $fromUserId, $currencyId]
            );
            if ($existing) {
                $db->commit();
                // Another request may have bought since this memo was read.
                unset($this->paidMemo[self::memoKey($contentType, $contentId)]);
                return 'already_paid';
            }
            $now = \XF::$time;
            $applied = null;
            $verdict = $this->ledgerWrite->commit([
                'currency_id' => $currencyId,
                'trigger' => Ledger::TRIGGER_CHARGE,
                'content_type' => $type,
                'content_id' => $contentId,
                'note' => 'Charge: ' . $type . ' #' . $contentId,
                'log_date' => $now,
                'overdraft' => 'never',
                'legs' => [
                    ['user_id' => $fromUserId, 'amount' => -$amount],
                    ['user_id' => $toUserId, 'amount' => $amount],
                ],
            ], $applied);
            if ($verdict !== 'ok') {
                $db->rollBack();
                if ($verdict === 'insufficient') {
                    return 'no_funds';
                }
                if ($verdict === 'no_user') {
                    return 'invalid_author';
                }
                // currency_inactive and zero both mean the price cannot be paid.
                return 'invalid';
            }
            // LedgerWrite quantized the legs; the charge row and events
            // report what actually moved.
            $amount = (float)$applied[1]['amount'];
            $db->insert('xf_oc_charge', [
                'content_type' => $type,
                'content_id' => $contentId,
                'user_id' => $fromUserId,
                'author_user_id' => $toUserId,
                'currency_id' => $currencyId,
                'amount' => $amount,
                'charge_date' => $now,
            ]);
            $db->commit();
            // A purchase is visible to the next access check in this request.
            unset($this->paidMemo[self::memoKey($contentType, $contentId)]);
            ($this->postCommit)($fromUserId, $currencyId, -$amount, $type, $contentId);
            ($this->postCommit)($toUserId, $currencyId, $amount, $type, $contentId);
            return 'ok';
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * The one access verdict for this content and visitor, gathered from the
     * entity, the visitor and the charge row. Render and the unlock POST both
     * branch on it; ChargeAccess owns the priority.
     */
    public function access($content, $visitor): string
    {
        $userId = (int)($visitor->user_id ?? 0);
        $authorId = (int)($content->user_id ?? 0);
        $canView = $userId <= 0 || $visitor->hasPermission('general', 'ocView');
        $isAuthor = $userId > 0 && $userId === $authorId;
        $isStaff = $userId > 0
            && (!empty($visitor->is_staff) || !empty($visitor->is_admin) || !empty($visitor->is_moderator));
        $isBypass = $userId > 0 && $visitor->hasPermission('general', 'ocChargeFree');
        // A denied visitor never sees the block and resolve() ignores paid
        // state for them, so skip the lookup that cannot change the verdict
        // (and would otherwise throw before the denial).
        $maySeeBlock = ChargeAccess::resolve($canView, $authorId > 0, $isAuthor, $isStaff, $isBypass, false)
            !== ChargeAccess::DENIED;
        $hasPaid = $maySeeBlock && $userId > 0 && $this->memoHasPaid(
            $userId,
            (string)$content->getEntityContentType(),
            (int)$content->getEntityId()
        );

        return ChargeAccess::resolve($canView, $authorId > 0, $isAuthor, $isStaff, $isBypass, $hasPaid);
    }

    /**
     * Prior-purchase answer for the access verdict, memoised per content and
     * member so several charge blocks on one post share a single read.
     */
    protected function memoHasPaid(int $userId, string $contentType, int $contentId): bool
    {
        $contentKey = self::memoKey($contentType, $contentId);
        $memberKey = (string)$userId;
        if (!array_key_exists($memberKey, $this->paidMemo[$contentKey] ?? [])) {
            $this->paidMemo[$contentKey][$memberKey] = $this->hasPaid(
                $userId,
                $contentType,
                $contentId
            );
        }
        return $this->paidMemo[$contentKey][$memberKey];
    }

    protected static function memoKey(string $contentType, int $contentId): string
    {
        return $contentType . ':' . $contentId;
    }

    /**
     * Whether the member has already unlocked this content item (any price).
     * Pass $currencyId = 0 to ignore the currency (used before resolving the
     * primary currency so existing buyers keep access). Always reads the DB.
     */
    public function hasPaid(int $userId, string $contentType, int $contentId, int $currencyId = 0): bool
    {
        if ($userId <= 0 || $contentId <= 0 || $contentType === '') {
            return false;
        }
        $sql = 'SELECT charge_id FROM xf_oc_charge WHERE user_id = ? AND content_type = ? AND content_id = ?';
        $params = [$userId, substr($contentType, 0, 25), $contentId];
        if ($currencyId > 0) {
            $sql .= ' AND currency_id = ?';
            $params[] = $currencyId;
        }
        $sql .= ' LIMIT 1';
        return (bool)$this->db->fetchOne($sql, $params);
    }

    /** Number of members who have unlocked a content item at a given price. */
    public function unlockCount(string $contentType, int $contentId, int $currencyId, float $amount): int
    {
        if ($contentId <= 0 || $contentType === '') {
            return 0;
        }
        return (int)$this->db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_charge WHERE content_type = ? AND content_id = ?'
            . ' AND currency_id = ? AND amount = ?',
            [$contentType, $contentId, $currencyId, $amount]
        );
    }

    /**
     * Every unlock of a content item in one currency, whatever price each
     * buyer paid, and the sum of what they paid. For the author's stats line.
     *
     * @return array{count: int, total: float}
     */
    protected function unlockStats(string $contentType, int $contentId, int $currencyId): array
    {
        $row = $this->db->fetchRow(
            'SELECT COUNT(*) AS unlocks, SUM(amount) AS total FROM xf_oc_charge'
            . ' WHERE content_type = ? AND content_id = ? AND currency_id = ?',
            [$contentType, $contentId, $currencyId]
        );
        return [
            'count' => (int)($row['unlocks'] ?? 0),
            'total' => (float)($row['total'] ?? 0),
        ];
    }

    /**
     * Removes unlock rows whose post no longer exists (e.g. a thread
     * hard-deleted in bulk, which skips the per-post delete listener).
     * Ledger rows stay as financial history.
     */
    public function purgeOrphans(): int
    {
        $stmt = $this->db->query(
            "DELETE c FROM xf_oc_charge AS c
             LEFT JOIN xf_post AS p ON (c.content_type = 'post' AND p.post_id = c.content_id)
             WHERE c.content_type = 'post' AND p.post_id IS NULL"
        );
        return (int)$stmt->rowsAffected();
    }

    protected static function collectAmounts(array $tree, array &$out): void
    {
        foreach ($tree AS $node) {
            if (!is_array($node)) {
                continue;
            }
            $tag = (string)($node['tag'] ?? '');
            if ($tag === 'charge') {
                $out[] = (string)($node['option'] ?? '');
                continue;
            }
            if ($tag === 'plain') {
                continue;
            }
            // A post quote ([QUOTE="name, post: 1, ..."]) carries someone
            // else's price.
            if ($tag === 'quote' && preg_match('/\bpost:\s*\d+/', (string)($node['option'] ?? ''))) {
                continue;
            }
            if ($tag === 'code' && strtolower((string)($node['option'] ?? '')) !== 'rich') {
                continue;
            }
            if (!empty($node['children']) && is_array($node['children'])) {
                self::collectAmounts($node['children'], $out);
            }
        }
    }
}
