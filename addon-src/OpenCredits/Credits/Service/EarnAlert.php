<?php

namespace OpenCredits\Credits\Service;

/**
 * The one owner of "you earned credits" alert payloads and delivery. Callers
 * pass explicit recipient, amount and currency facts; this class applies the
 * global option, rounds the amount to the currency's decimals, defaults the
 * reason from the trigger label, and never lets an alert failure break a
 * money path.
 */
class EarnAlert
{
    /** @var mixed */
    protected $app;

    /** @param mixed $app */
    public function __construct($app)
    {
        $this->app = $app;
    }

    /**
     * Builds the alert's extra_data from explicit facts. Pure so tests can pin
     * the exact keys/types the alert template reads.
     *
     * @return array{amount: float, currency_id: int, currency_title: string, prefix: string, suffix: string, decimals: int, reason: string}
     */
    public static function payload(
        float $amount,
        int $currencyId,
        string $currencyTitle,
        string $prefix,
        string $suffix,
        int $decimals,
        string $trigger,
        ?string $reason = null
    ): array {
        return [
            'amount' => round($amount, $decimals),
            'currency_id' => $currencyId,
            'currency_title' => $currencyTitle,
            'prefix' => $prefix,
            'suffix' => $suffix,
            'decimals' => $decimals,
            'reason' => $reason ?? Ledger::label($trigger),
        ];
    }

    /**
     * Sends a "you earned credits" alert (content_type user, action oc_earn).
     * Never throws: earning must not break because alerting failed.
     */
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
        if (empty($this->app->options()->ocSendEarnAlerts)) {
            return;
        }
        try {
            $receiver = $this->app->em()->find('XF:User', $userId);
            if (!$receiver) {
                return;
            }
            $this->app->repository('XF:UserAlert')->alertFromUser(
                $receiver,
                $sender,
                'user',
                $userId,
                'oc_earn',
                self::payload(
                    $amount,
                    $currencyId,
                    $currencyTitle,
                    $prefix,
                    $suffix,
                    $decimals,
                    $trigger,
                    $reason
                ),
                ['dependsOnAddOnId' => 'OpenCredits/Credits']
            );
        } catch (\Throwable $e) {
            \XF::logException($e, false, 'OpenCredits earn alert failed: ');
        }
    }
}
