<?php

namespace OpenCredits\Credits\Service;

/**
 * Shared member-mint module: owns the inflation settings and applicability,
 * the locked balance and daily-faucet allowance reads, the clamp verdict,
 * the LedgerWrite commit, and the faucet row recorded inside the caller's
 * transaction only after a successful commit. Callers own the transaction,
 * the member/code locks and the post-commit event.
 *
 * Redeem uses the all-or-nothing mode: a capped code stays unused instead of
 * half-consumed. Member-facing adjustments use the partial-credit mode and
 * track the faucet ledger whenever inflation is enabled, so switching the
 * faucet on mid-day still sees the morning's earnings.
 */
class InflationMint
{
    /** @var mixed DB adapter */
    protected $db;

    /** @var mixed Options object holding the ocInflation* settings. */
    protected $options;

    /** @var callable(): int Primary currency id. */
    protected $primaryCurrencyId;

    /** @var LedgerWrite Commits the balance and ledger row. */
    protected $ledgerWrite;

    /** @var callable(): int Start of the current earning day. */
    protected $dayStart;

    /**
     * @param mixed $db
     * @param mixed $options
     * @param callable(): int $primaryCurrencyId
     * @param callable(): int $dayStart
     */
    public function __construct(
        $db,
        $options,
        callable $primaryCurrencyId,
        LedgerWrite $ledgerWrite,
        callable $dayStart
    ) {
        $this->db = $db;
        $this->options = $options;
        $this->primaryCurrencyId = $primaryCurrencyId;
        $this->ledgerWrite = $ledgerWrite;
        $this->dayStart = $dayStart;
    }

    /**
     * Inflation settings, primary currency only. Amounts are in currency
     * units; 0 disables the individual lever.
     */
    public function settings(): array
    {
        $options = $this->options;
        $rate = (float)($options->ocInflationDemurrageRate ?? 0);
        return [
            'enabled' => (bool)($options->ocInflationEnabled ?? false),
            'cap' => max(0.0, (float)($options->ocInflationBalanceCap ?? 0)),
            'faucet' => max(0.0, (float)($options->ocInflationFaucetDaily ?? 0)),
            'rate' => max(0.0, min(100.0, $rate)),
            'days' => max(1, (int)($options->ocInflationDemurrageDays ?? 7)),
        ];
    }

    /**
     * Inflation control applies to the primary currency only.
     */
    public function applies(int $currencyId): bool
    {
        return $currencyId > 0 && $currencyId === (int)call_user_func($this->primaryCurrencyId);
    }

    /**
     * All-or-nothing member mint for redeem: when the full amount does not
     * fit the cap and daily faucet, nothing is committed and 'capped' is
     * returned so the caller can leave the code unused. Otherwise the
     * movement goes through LedgerWrite with the pinned precision, and the
     * faucet row is recorded inside the same caller transaction only after a
     * successful commit and only when the faucet is on. Returns the
     * LedgerWrite verdict or 'capped'.
     *
     * $movement carries trigger, content_type, content_id, note, overdraft,
     * event_id and log_date; currency_id and the member leg are filled here.
     */
    public function commitAllOrNothing(
        int $userId,
        int $currencyId,
        float $amount,
        int $decimals,
        array $movement
    ): string {
        $faucetDayStart = 0;
        if ($this->applies($currencyId)) {
            $settings = $this->settings();
            if ($settings['enabled']) {
                [$balance, $earnedToday, $faucetDayStart] = $this->allowance($userId, $currencyId, $settings);
                if (!InflationClamp::fitsFull(
                    $amount,
                    $balance,
                    $earnedToday,
                    $settings['cap'],
                    $settings['faucet'],
                    $decimals
                )) {
                    return 'capped';
                }
            }
        }

        $credited = null;
        return $this->commitMovement(
            $userId,
            $currencyId,
            $amount,
            $decimals,
            $movement,
            $faucetDayStart,
            $credited
        );
    }

    /**
     * Partial-credit member mint for adjustments: the clamp trims the request
     * to cap/faucet headroom and reports the actual credit. Member-facing
     * adjustments set $respectInflation; trusted calls bypass inflation and
     * only carry the currency's overdraft policy through to LedgerWrite.
     * When inflation is enabled the faucet row is tracked even if the faucet
     * is currently off, so switching it on mid-day still sees morning
     * earnings. A clamp to zero commits nothing and returns 'zero'.
     *
     * $movement carries trigger, content_type, content_id, note, overdraft,
     * event_id and log_date; currency_id and the member leg are filled here.
     */
    public function commitPartial(
        int $userId,
        int $currencyId,
        float $amount,
        int $decimals,
        array $movement,
        bool $respectInflation,
        ?float &$credited = null
    ): string {
        $credited = null;
        $faucetDayStart = 0;
        if ($respectInflation && $amount > 0 && $this->applies($currencyId)) {
            $settings = $this->settings();
            if ($settings['enabled']) {
                [$balance, $earnedToday, $faucetDayStart] = $this->allowance($userId, $currencyId, $settings, true);
                $amount = InflationClamp::credited(
                    $amount,
                    $balance,
                    $earnedToday,
                    $settings['cap'],
                    $settings['faucet'],
                    $decimals
                );
                if ($amount <= 0.0) {
                    return 'zero';
                }
            }
        }

        return $this->commitMovement(
            $userId,
            $currencyId,
            $amount,
            $decimals,
            $movement,
            $faucetDayStart,
            $credited
        );
    }

    /**
     * Commits the single-leg mint through LedgerWrite and, on success, records
     * the committed (quantized) amount in the faucet ledger when this mint
     * tracks one. $credited receives that amount on 'ok'.
     *
     * @param array<string, mixed> $movement
     */
    private function commitMovement(
        int $userId,
        int $currencyId,
        float $amount,
        int $decimals,
        array $movement,
        int $faucetDayStart,
        ?float &$credited
    ): string {
        $movement['currency_id'] = $currencyId;
        $movement['legs'] = [['user_id' => $userId, 'amount' => $amount]];
        $movement['decimals'] = $decimals;
        $applied = null;
        $verdict = $this->ledgerWrite->commit($movement, $applied);
        if ($verdict === 'ok') {
            $credited = (float)($applied[0]['amount'] ?? $amount);
            if ($faucetDayStart > 0) {
                $this->recordFaucet($userId, $currencyId, $faucetDayStart, $credited);
            }
        }
        return $verdict;
    }

    /**
     * Locks and reads the member's balance and, when the faucet is on, the
     * day's already-credited amount. Returns [balance, earnedToday,
     * faucetDayStart]; faucetDayStart is resolved whenever the faucet is on
     * or $alwaysTrack is true (adjustments track even with the faucet off).
     *
     * @param array<string, mixed> $settings
     * @return array{0: float, 1: float, 2: int}
     */
    protected function allowance(int $userId, int $currencyId, array $settings, bool $alwaysTrack = false): array
    {
        $db = $this->db;
        $balance = (float)$db->fetchOne(
            'SELECT COALESCE(balance, 0) FROM xf_oc_balance WHERE user_id = ? AND currency_id = ? FOR UPDATE',
            [$userId, $currencyId]
        );
        $earnedToday = 0.0;
        $faucetDayStart = 0;
        if ($settings['faucet'] > 0 || $alwaysTrack) {
            $faucetDayStart = (int)call_user_func($this->dayStart);
        }
        if ($settings['faucet'] > 0) {
            $earnedToday = (float)$db->fetchOne(
                'SELECT COALESCE(amount, 0) FROM xf_oc_faucet'
                . ' WHERE user_id = ? AND currency_id = ? AND day_start = ? FOR UPDATE',
                [$userId, $currencyId, $faucetDayStart]
            );
        }
        return [$balance, $earnedToday, $faucetDayStart];
    }

    /**
     * Adds the member mint to the daily faucet ledger. Must run inside the
     * caller's transaction so it commits or rolls back with the movement.
     */
    protected function recordFaucet(int $userId, int $currencyId, int $dayStart, float $amount): void
    {
        $this->db->query(
            'INSERT INTO xf_oc_faucet (user_id, currency_id, day_start, amount) VALUES (?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE amount = amount + VALUES(amount)',
            [$userId, $currencyId, $dayStart, $amount]
        );
    }
}
