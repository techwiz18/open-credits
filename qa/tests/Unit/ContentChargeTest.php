<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Unit;

use OpenCredits\Credits\Service\ContentCharge;
use OpenCredits\Credits\Service\Ledger;
use OpenCredits\Credits\Service\LedgerWrite;
use OpenCredits\Credits\Service\RequestCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Price rules for [charge] premium content: one purchase unlocks the whole
 * post, so the post costs its highest valid block at the currency's
 * precision. Non-positive, over-precise, and malformed blocks are ignored.
 * Pure — the parser-based extraction lives in the integration suite.
 */
class ContentChargeTest extends TestCase
{
    protected function setUp(): void
    {
        \XF::$time = 1700000000;
    }

    protected function tearDown(): void
    {
        \XF::$time = 0;
    }

    public function testHighestValidBlockWins(): void
    {
        $this->assertSame(50.0, ContentCharge::priceOf(['5', '50', '2.50'], 2));
        $this->assertSame(20.0, ContentCharge::priceOf(['20', '1.5'], 0));
        $this->assertSame(2.5, ContentCharge::priceOf(['2.50'], 2));
    }

    public function testNonPositivePricesAreIgnored(): void
    {
        $this->assertNull(ContentCharge::priceOf(['0', '-10'], 2));
        $this->assertSame(5.0, ContentCharge::priceOf(['0', '5'], 2));
    }

    public function testOverPrecisePricesAreIgnored(): void
    {
        $this->assertNull(ContentCharge::priceOf(['1.5'], 0));
        $this->assertSame(1.5, ContentCharge::priceOf(['1.5'], 2));
        $this->assertNull(ContentCharge::priceOf(['10.999'], 2));
    }

    public function testMalformedPricesAreIgnored(): void
    {
        $this->assertNull(ContentCharge::priceOf(['abc', ''], 2));
        $this->assertSame(5.0, ContentCharge::priceOf(['abc', '5'], 2));
    }

    public function testOverflowingPricesAreIgnored(): void
    {
        // A digits-only option regex still admits a value too large for a float.
        $this->assertNull(ContentCharge::priceOf([str_repeat('9', 400)], 2));
    }

    public function testNoBlocksHasNoPrice(): void
    {
        $this->assertNull(ContentCharge::priceOf([], 2));
    }

    /**
     * Several [charge] blocks on one post share one prior-purchase read per
     * member, while a different member or content asks the database again.
     */
    public function testAccessReadsPaidOncePerContentAndMember(): void
    {
        $db = new class {
            /** @var int */
            public $reads = 0;

            public function fetchOne($sql, array $params = [])
            {
                $this->reads++;
                return null;
            }
        };
        $charge = new ContentCharge(
            $db,
            new LedgerWrite($db, static function (): int {
                return 1;
            }, RequestCache::instance()),
            function (): void {
            }
        );

        $content = new class {
            public $user_id = 2;

            public function getEntityContentType(): string
            {
                return 'post';
            }

            public function getEntityId(): int
            {
                return 10;
            }
        };
        $visitor = new class {
            public $user_id = 1;

            public function hasPermission($group, $permission): bool
            {
                return $permission === 'ocView';
            }
        };

        $this->assertSame('locked', $charge->access($content, $visitor));
        $this->assertSame(1, $db->reads, 'First access reads the charge row');
        $this->assertSame('locked', $charge->access($content, $visitor));
        $this->assertSame(1, $db->reads, 'A repeat access for the same content and member is memoised');

        $otherVisitor = new class {
            public $user_id = 3;

            public function hasPermission($group, $permission): bool
            {
                return $permission === 'ocView';
            }
        };
        $this->assertSame('locked', $charge->access($content, $otherVisitor));
        $this->assertSame(2, $db->reads, 'A different member reads the database');

        $otherContent = new class {
            public $user_id = 2;

            public function getEntityContentType(): string
            {
                return 'post';
            }

            public function getEntityId(): int
            {
                return 11;
            }
        };
        $this->assertSame('locked', $charge->access($otherContent, $visitor));
        $this->assertSame(3, $db->reads, 'A different content reads the database');
    }

    public function testPurchaseCommitsOneTwoLegMovementAndChargeRow(): void
    {
        $db = new PurchaseDbStub(PurchaseDbStub::validUsers());
        $ledger = new LedgerWriteSpy($db, 'ok');
        $events = [];
        $charge = new ContentCharge($db, $ledger, static function (...$args) use (&$events): void {
            $events[] = $args;
        });

        $status = $charge->purchase(1, 2, 3, 12.5, 'post', 10);

        $this->assertSame('ok', $status);
        $this->assertCount(1, $ledger->movements);
        $movement = $ledger->movements[0];
        $this->assertSame(3, $movement['currency_id']);
        $this->assertSame(Ledger::TRIGGER_CHARGE, $movement['trigger']);
        $this->assertSame('post', $movement['content_type']);
        $this->assertSame(10, $movement['content_id']);
        $this->assertSame('Charge: post #10', $movement['note']);
        $this->assertSame(1700000000, $movement['log_date']);
        $this->assertSame('never', $movement['overdraft']);
        $this->assertSame([
            ['user_id' => 1, 'amount' => -12.5],
            ['user_id' => 2, 'amount' => 12.5],
        ], $movement['legs']);

        $this->assertTrue($db->began);
        $this->assertTrue($db->committed);
        $this->assertFalse($db->rolledBack);
        $this->assertSame([[
            'table' => 'xf_oc_charge',
            'row' => [
                'content_type' => 'post',
                'content_id' => 10,
                'user_id' => 1,
                'author_user_id' => 2,
                'currency_id' => 3,
                'amount' => 12.5,
                'charge_date' => 1700000000,
            ],
        ]], $db->inserts);
        $this->assertSame([
            [1, 3, -12.5, 'post', 10],
            [2, 3, 12.5, 'post', 10],
        ], $events);
    }

    public function testPurchaseStoresQuantizedLegAmounts(): void
    {
        $db = new PurchaseDbStub(PurchaseDbStub::validUsers());
        $ledger = new LedgerWriteSpy($db, 'ok');
        $ledger->decimals = 2;
        $events = [];
        $charge = new ContentCharge($db, $ledger, static function (...$args) use (&$events): void {
            $events[] = $args;
        });

        $this->assertSame('ok', $charge->purchase(1, 2, 3, 12.345, 'post', 10));
        $this->assertSame([
            ['user_id' => 1, 'amount' => -12.345],
            ['user_id' => 2, 'amount' => 12.345],
        ], $ledger->movements[0]['legs']);
        $this->assertSame(12.35, $db->inserts[0]['row']['amount']);
        $this->assertSame([
            [1, 3, -12.35, 'post', 10],
            [2, 3, 12.35, 'post', 10],
        ], $events);
    }

    public static function ledgerFailures(): array
    {
        return [
            'inactive currency' => ['currency_inactive', 'invalid'],
            'zero after rounding' => ['zero', 'invalid'],
            'insufficient funds' => ['insufficient', 'no_funds'],
            'missing user' => ['no_user', 'invalid_author'],
        ];
    }

    #[DataProvider('ledgerFailures')]
    public function testPurchaseMapsLedgerVerdictsAndWritesNothingOnFailure(string $verdict, string $expected): void
    {
        $db = new PurchaseDbStub(PurchaseDbStub::validUsers());
        $ledger = new LedgerWriteSpy($db, $verdict);
        $events = [];
        $charge = new ContentCharge($db, $ledger, static function (...$args) use (&$events): void {
            $events[] = $args;
        });

        $this->assertSame($expected, $charge->purchase(1, 2, 3, 5.0, 'post', 10));
        $this->assertCount(1, $ledger->movements);
        $this->assertTrue($db->began);
        $this->assertFalse($db->committed);
        $this->assertTrue($db->rolledBack);
        $this->assertSame([], $db->inserts);
        $this->assertSame([], $events);
    }

    public function testExistingPurchaseReturnsAlreadyPaidWithoutLedgerWrite(): void
    {
        $db = new PurchaseDbStub(PurchaseDbStub::validUsers(), 9);
        $ledger = new LedgerWriteSpy($db, 'ok');
        $events = [];
        $charge = new ContentCharge($db, $ledger, static function (...$args) use (&$events): void {
            $events[] = $args;
        });

        $this->assertSame('already_paid', $charge->purchase(1, 2, 3, 5.0, 'post', 10));
        $this->assertSame([], $ledger->movements);
        $this->assertTrue($db->committed);
        $this->assertFalse($db->rolledBack);
        $this->assertSame([], $db->inserts);
        $this->assertSame([], $events);
    }

    public function testInactiveCurrencyIsRefusedBeforeAlreadyPaid(): void
    {
        $db = new PurchaseDbStub(
            PurchaseDbStub::validUsers(),
            9,
            ['decimals' => 2, 'active' => 0]
        );
        $ledger = new LedgerWriteSpy($db, 'ok');
        $charge = new ContentCharge($db, $ledger, static function (): void {
        });

        $this->assertSame('invalid', $charge->purchase(1, 2, 3, 5.0, 'post', 10));
        $this->assertSame([], $ledger->movements);
        $this->assertTrue($db->rolledBack);
        $this->assertFalse($db->committed);
    }

    public function testZeroAfterRoundingIsRefusedBeforeAlreadyPaid(): void
    {
        $db = new PurchaseDbStub(
            PurchaseDbStub::validUsers(),
            9,
            ['decimals' => 0, 'active' => 1]
        );
        $ledger = new LedgerWriteSpy($db, 'ok');
        $charge = new ContentCharge($db, $ledger, static function (): void {
        });

        $this->assertSame('invalid', $charge->purchase(1, 2, 3, 0.4, 'post', 10));
        $this->assertSame([], $ledger->movements);
        $this->assertTrue($db->rolledBack);
        $this->assertFalse($db->committed);
    }

    public function testBlockedStandingReturnsInvalidAuthorWithoutLedgerWrite(): void
    {
        $db = new PurchaseDbStub([
            ['user_id' => 1, 'user_state' => 'email_confirm', 'is_banned' => 0],
            ['user_id' => 2, 'user_state' => 'valid', 'is_banned' => 0],
        ]);
        $ledger = new LedgerWriteSpy($db, 'ok');
        $charge = new ContentCharge($db, $ledger, static function (): void {
        });

        $this->assertSame('invalid_author', $charge->purchase(1, 2, 3, 5.0, 'post', 10));
        $this->assertSame([], $ledger->movements);
        $this->assertTrue($db->rolledBack);
        $this->assertSame([], $db->inserts);
    }

    public function testInputValidationPreservesStatuses(): void
    {
        $db = new PurchaseDbStub(PurchaseDbStub::validUsers());
        $ledger = new LedgerWriteSpy($db, 'ok');
        $charge = new ContentCharge($db, $ledger, static function (): void {
        });

        $this->assertSame('self', $charge->purchase(1, 1, 3, 5.0, 'post', 10));
        $this->assertSame('invalid', $charge->purchase(1, 2, 3, 0.0, 'post', 10));
        $this->assertSame('invalid', $charge->purchase(1, 2, 3, 5.0, '', 10));
        $this->assertFalse($db->began);
        $this->assertSame([], $ledger->movements);
    }
}

final class PurchaseDbStub
{
    public bool $began = false;
    public bool $committed = false;
    public bool $rolledBack = false;
    /** @var array<int, array{table: string, row: array<string, mixed>}> */
    public array $inserts = [];
    /** @var array<int, array<string, mixed>> */
    public array $lockedRows;
    /** @var mixed */
    public $existing;
    /** @var array<string, mixed>|null */
    public $currency;

    /**
     * @param array<int, array<string, mixed>> $lockedRows
     * @param mixed $existing
     * @param array<string, mixed>|null $currency
     */
    public function __construct(array $lockedRows, $existing = null, ?array $currency = null)
    {
        $this->lockedRows = $lockedRows;
        $this->existing = $existing;
        $this->currency = $currency ?? ['decimals' => 2, 'active' => 1];
    }

    /** @return array<int, array<string, mixed>> */
    public static function validUsers(): array
    {
        return [
            ['user_id' => 1, 'user_state' => 'valid', 'is_banned' => 0],
            ['user_id' => 2, 'user_state' => 'valid', 'is_banned' => 0],
        ];
    }

    public function beginTransaction(): void
    {
        $this->began = true;
    }

    public function commit(): void
    {
        $this->committed = true;
    }

    public function rollBack(): void
    {
        $this->rolledBack = true;
    }

    /** @return array<int, array<string, mixed>> */
    public function fetchAll($sql, array $params = []): array
    {
        return $this->lockedRows;
    }

    /** @return mixed */
    public function fetchOne($sql, array $params = [])
    {
        return $this->existing;
    }

    /** @return mixed */
    public function fetchRow($sql, $params = [])
    {
        return $this->currency;
    }

    /** @param array<string, mixed> $data */
    public function insert($table, array $data): void
    {
        $this->inserts[] = ['table' => $table, 'row' => $data];
    }
}

final class LedgerWriteSpy extends LedgerWrite
{
    public string $verdict;
    public ?int $decimals = null;
    /** @var array<int, array<string, mixed>> */
    public array $movements = [];

    /** @param mixed $db */
    public function __construct($db, string $verdict)
    {
        parent::__construct($db, static function (): int {
            return 1;
        }, RequestCache::instance());
        $this->verdict = $verdict;
    }

    public function commit(array $movement, ?array &$applied = null): string
    {
        $this->movements[] = $movement;
        $applied = null;
        if ($this->verdict === 'ok') {
            $applied = [];
            foreach ($movement['legs'] ?? [] as $leg) {
                $amount = (float)($leg['amount'] ?? 0.0);
                if ($this->decimals !== null) {
                    $amount = round($amount, $this->decimals);
                }
                $applied[] = [
                    'user_id' => (int)$leg['user_id'],
                    'amount' => $amount,
                    'content_id' => $leg['content_id'] ?? null,
                ];
            }
        }
        return $this->verdict;
    }
}
