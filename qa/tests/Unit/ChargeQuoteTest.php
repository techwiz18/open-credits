<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Unit;

use OpenCredits\Credits\Service\ContentCharge;
use OpenCredits\Credits\Service\LedgerWrite;
use OpenCredits\Credits\Service\RequestCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ChargeDoubles.php';

/**
 * The charge quote: what one member sees and can buy on one charged post.
 * Render and unlock both act on it, so every verdict, every cannot-buy reason
 * and every unlock status is pinned here.
 */
class ChargeQuoteTest extends TestCase
{
    protected function setUp(): void
    {
        \XF::$time = 1700000000;
        RequestCache::reset();
    }

    protected function tearDown(): void
    {
        \XF::$time = 0;
        RequestCache::reset();
    }

    public function testLockedMemberWhoCanBuy(): void
    {
        $this->assertSame([
            'verdict' => 'locked',
            'reason' => null,
            'currency_id' => 3,
            'price' => 5.0,
            'balance' => 20.0,
            'unlocks' => 0,
            'earned' => 0.0,
        ], $this->charge()->quote($this->post(), $this->member()));
    }

    public static function verdicts(): array
    {
        return [
            'denied' => ['denied', ['perms' => []]],
            'author' => ['author', ['user_id' => 2]],
            'staff' => ['staff', ['is_staff' => true]],
            'bypass' => ['bypass', ['perms' => ['ocView', 'ocChargeFree']]],
            'paid' => ['paid', [], ['paid' => true]],
            'locked' => ['locked', []],
        ];
    }

    #[DataProvider('verdicts')]
    public function testEveryVerdict(string $verdict, array $member, array $world = []): void
    {
        $quote = $this->charge($world)->quote($this->post(), $this->member($member));

        $this->assertSame($verdict, $quote['verdict']);
        $this->assertNull($quote['reason']);
    }

    public static function reasons(): array
    {
        return [
            'currency inactive' => ['no_currency', [], ['active' => 0]],
            'no saved price' => ['no_price', [], ['saved' => []]],
            'guest' => ['guest', ['user_id' => 0]],
            'standing' => ['standing', ['user_state' => 'email_confirm']],
            'banned' => ['standing', ['is_banned' => true]],
            'author cannot receive' => ['author', [], ['author_banned' => 1]],
            'funds' => ['funds', [], ['balance' => 4.99]],
        ];
    }

    #[DataProvider('reasons')]
    public function testEveryCannotBuyReason(string $reason, array $member, array $world = []): void
    {
        $quote = $this->charge($world)->quote($this->post(), $this->member($member));

        $this->assertSame('locked', $quote['verdict']);
        $this->assertSame($reason, $quote['reason']);
    }

    public function testUnsavedPriceShowsTheBlockPriceButCannotBeBought(): void
    {
        $quote = $this->charge(['saved' => []])->quote($this->post(), $this->member(), '7');

        $this->assertSame(7.0, $quote['price']);
        $this->assertSame('no_price', $quote['reason']);
    }

    public function testSavedPriceBeatsTheBlockOption(): void
    {
        $quote = $this->charge(['saved' => ['5', '50']])->quote($this->post(), $this->member(), '5');

        $this->assertSame(50.0, $quote['price']);
    }

    public function testAuthorSeesTheUnlockCountAndWhatWasPaid(): void
    {
        $quote = $this->charge(['count' => 4, 'total' => '14.00'])
            ->quote($this->post(), $this->member(['user_id' => 2]));

        $this->assertSame(4, $quote['unlocks']);
        $this->assertSame(14.0, $quote['earned']);
        $this->assertSame(5.0, $quote['price']);
    }

    public function testEarlierSalesStillCountWhenThePostHasNoValidPrice(): void
    {
        $quote = $this->charge(['count' => 2, 'total' => '8.00', 'saved' => []])
            ->quote($this->post(), $this->member(['user_id' => 2]));

        $this->assertNull($quote['price']);
        $this->assertSame(2, $quote['unlocks']);
        $this->assertSame(8.0, $quote['earned']);
    }

    public function testOutsideForumPostsOnlyViewPermissionMatters(): void
    {
        $charge = $this->charge();

        $this->assertSame('bypass', $charge->quote(null, $this->member())['verdict']);
        $this->assertSame('bypass', $charge->quote(null, $this->member(['user_id' => 0, 'perms' => []]))['verdict']);
        $this->assertSame('denied', $charge->quote(null, $this->member(['perms' => [], 'is_staff' => true]))['verdict']);
    }

    public static function unlockStatuses(): array
    {
        return [
            'bought' => ['ok', [], []],
            'price seen matches' => ['ok', [], [], '5'],
            'price changed' => ['price_changed', [], [], '3'],
            'garbled price' => ['price_changed', [], [], 'abc'],
            'price changed before funds' => ['price_changed', [], ['balance' => 1.0], '3'],
            'exempt' => ['allowed', ['is_staff' => true], []],
            'denied' => ['denied', ['perms' => []], []],
            'guest' => ['denied', ['user_id' => 0], []],
            'standing' => ['denied', ['user_state' => 'moderated'], []],
            'currency inactive' => ['unavailable', [], ['active' => 0]],
            'no saved price' => ['unavailable', [], ['saved' => []]],
            'author cannot receive' => ['unavailable', [], ['author_banned' => 1]],
            'funds' => ['no_funds', [], ['balance' => 1.0]],
        ];
    }

    #[DataProvider('unlockStatuses')]
    public function testUnlockActsOnTheQuote(
        string $status,
        array $member,
        array $world,
        ?string $seenPrice = null
    ): void {
        $db = $this->db($world);
        $ledger = new LedgerWriteSpy($db, 'ok');
        $guarded = 0;

        $result = $this->charge($world, $db, $ledger)->unlock(
            $this->post(),
            $this->member($member),
            $seenPrice,
            static function () use (&$guarded): void {
                $guarded++;
            }
        );

        $this->assertSame($status, $result['status']);
        $this->assertCount($status === 'ok' ? 1 : 0, $ledger->movements);
        $this->assertSame($status === 'ok' ? 1 : 0, $guarded, 'The guard runs only before a purchase');
    }

    public function testChangedPriceReportsTheNewPrice(): void
    {
        $result = $this->charge()->unlock($this->post(), $this->member(), '3');

        $this->assertSame(5.0, $result['price']);
        $this->assertSame(3, $result['currency_id']);
    }

    /**
     * @param array<string, mixed> $world
     */
    private function db(array $world): object
    {
        return new class($world) {
            /** @param array<string, mixed> $world */
            public function __construct(private array $world)
            {
            }

            public function fetchRow($sql, $params = [])
            {
                if (str_contains($sql, 'xf_oc_currency')) {
                    return ['decimals' => 2, 'active' => $this->world['active'] ?? 1];
                }
                if (str_contains($sql, 'xf_oc_charge')) {
                    return [
                        'unlocks' => $this->world['count'] ?? 0,
                        'total' => $this->world['total'] ?? null,
                    ];
                }
                return ['user_state' => 'valid', 'is_banned' => $this->world['author_banned'] ?? 0];
            }

            public function fetchOne($sql, array $params = [])
            {
                return !empty($this->world['paid']) ? 1 : null;
            }

            public function fetchAll($sql, array $params = []): array
            {
                return PurchaseDbStub::validUsers();
            }

            public function beginTransaction(): void
            {
            }

            public function commit(): void
            {
            }

            public function rollBack(): void
            {
            }

            public function insert($table, array $data): void
            {
            }
        };
    }

    /**
     * @param array<string, mixed> $world
     */
    private function charge(array $world = [], ?object $db = null, ?LedgerWrite $ledger = null): ContentCharge
    {
        $db ??= $this->db($world);
        $charge = new class(
            $db,
            $ledger ?? new LedgerWriteSpy($db, 'ok'),
            static function (): void {
            },
            static function (): int {
                return 3;
            },
            static function () use ($world): float {
                return $world['balance'] ?? 20.0;
            }
        ) extends ContentCharge {
            /** @var string[] */
            public array $saved = [];

            protected function amountsIn(string $message): array
            {
                return $this->saved;
            }
        };
        $charge->saved = $world['saved'] ?? ['5'];
        return $charge;
    }

    private function post(): object
    {
        return new class {
            public $user_id = 2;
            public $message = 'saved message';

            public function getEntityContentType(): string
            {
                return 'post';
            }

            public function getEntityId(): int
            {
                return 10;
            }
        };
    }

    /**
     * @param array<string, mixed> $with
     */
    private function member(array $with = []): object
    {
        return new class($with + [
            'user_id' => 1,
            'user_state' => 'valid',
            'is_banned' => false,
            'is_staff' => false,
            'perms' => ['ocView'],
        ]) {
            /** @param array<string, mixed> $data */
            public function __construct(private array $data)
            {
            }

            public function __get($name)
            {
                return $this->data[$name] ?? null;
            }

            public function __isset($name)
            {
                return isset($this->data[$name]);
            }

            public function hasPermission($group, $permission): bool
            {
                return in_array($permission, $this->data['perms'], true);
            }
        };
    }
}
