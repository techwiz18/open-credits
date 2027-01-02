<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Unit;

use OpenCredits\Credits\Service\ChargeRedactor;
use PHPUnit\Framework\TestCase;

final class ChargeRedactorTest extends TestCase
{
    public function testReplacesChargeBlocksAndKeepsTheRest(): void
    {
        $tree = [
            'a ',
            self::tag('b', '[b]', [
                self::tag('charge', '[charge=5]', ['SECRET']),
                ' kept',
            ]),
            ' z',
        ];

        $this->assertSame('a [b]- kept[/b] z', ChargeRedactor::redactTree($tree, '-'));
    }

    public function testNestedContentOfABlockIsDroppedWithIt(): void
    {
        $tree = [self::tag('charge', '[CHARGE=5]', [self::tag('quote', '[quote]', ['SECRET'])])];

        $this->assertSame('', ChargeRedactor::redactTree($tree, ''));
    }

    public function testMessageWithoutATagIsReturnedUntouched(): void
    {
        $this->assertSame('plain [b]text', ChargeRedactor::redact('plain [b]text'));
    }

    public function testUnparseableChargedMessageFailsClosed(): void
    {
        // No XenForo in the unit suite, so the parser is unavailable here.
        $this->assertSame('-', ChargeRedactor::redact('a [Charge=5]SECRET[/charge]', '-'));
    }

    /**
     * @param array<int, mixed> $children
     * @return array<string, mixed>
     */
    private static function tag(string $name, string $open, array $children): array
    {
        return [
            'tag' => $name,
            'option' => null,
            'original' => [$open, "[/$name]"],
            'children' => $children,
        ];
    }
}
