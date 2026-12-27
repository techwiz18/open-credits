<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Unit;

use OpenCredits\Credits\Service\EarnAlert;
use OpenCredits\Credits\Service\Ledger;
use PHPUnit\Framework\TestCase;

/**
 * EarnAlert's payload shape: the exact keys/types the alert template reads,
 * currency-decimal rounding, and the trigger-label reason default.
 */
class EarnAlertTest extends TestCase
{
    public function testPayloadCarriesExactExtraKeysTypesAndRoundedAmount(): void
    {
        $payload = EarnAlert::payload(
            amount: 12.3456,
            currencyId: 3,
            currencyTitle: 'Tokens',
            prefix: 'T',
            suffix: 'c',
            decimals: 2,
            trigger: 'post'
        );

        $this->assertSame([
            'amount' => 12.35,
            'currency_id' => 3,
            'currency_title' => 'Tokens',
            'prefix' => 'T',
            'suffix' => 'c',
            'decimals' => 2,
            'reason' => Ledger::label('post'),
        ], $payload);
    }

    public function testPayloadRoundsToZeroDecimalCurrencyAndHonoursExplicitReason(): void
    {
        $payload = EarnAlert::payload(
            amount: 13.0,
            currencyId: 9,
            currencyTitle: 'Points',
            prefix: '',
            suffix: '',
            decimals: 0,
            trigger: Ledger::TRIGGER_TRANSFER,
            reason: 'Transfer from alice'
        );

        $this->assertSame(13.0, $payload['amount']);
        $this->assertSame(0, $payload['decimals']);
        $this->assertSame('Transfer from alice', $payload['reason']);
    }
}
