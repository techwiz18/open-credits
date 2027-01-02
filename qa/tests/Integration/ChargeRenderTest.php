<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Integration;

use OpenCredits\Credits\Service\RequestCache;
use OpenCredits\Credits\Service\Transact;

/**
 * Renderer checks for the [charge] soft gate: guest/member/paid/author/admin
 * gates plus the fail-closed states (inactive currency, invalid price).
 *
 * Uses one existing charge-free post and real members, seeds only its own
 * xf_oc_charge rows, and restores currency flags in tearDown(). Dev-only;
 * skips without OC_XF_ROOT.
 */
class ChargeRenderTest extends IntegrationTestCase
{
    protected const MESSAGE = '[charge=5]RENDER_SECRET[/charge]';

    /** @var \XF\Db\AbstractAdapter */
    protected $db;

    /** @var Transact */
    protected $transact;

    protected int $postId = 0;
    protected int $authorId = 0;
    protected int $memberId = 0;
    protected int $member2Id = 0;
    protected int $adminId = 0;
    protected int $currencyId = 0;

    /** @var array<int, array{is_primary: int, active: int, visible: int}> */
    protected array $originalCurrencies = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists('XF', false) || !\XF::app()) {
            $this->markTestSkipped('Set OC_XF_ROOT to a licensed XenForo install to run integration tests.');
        }
        if (!\XF::$time) {
            \XF::$time = time();
        }
        $this->db = \XF::db();
        $this->transact = \XF::app()->service('OpenCredits\Credits:Transact');
        $this->currencyId = $this->transact->primaryCurrencyId();

        $rows = $this->db->fetchAll('SELECT currency_id, is_primary, active, visible FROM xf_oc_currency');
        foreach ($rows AS $row) {
            $this->originalCurrencies[(int)$row['currency_id']] = [
                'is_primary' => (int)$row['is_primary'],
                'active' => (int)$row['active'],
                'visible' => (int)$row['visible'],
            ];
        }

        $this->postId = (int)$this->db->fetchOne(
            "SELECT p.post_id FROM xf_post AS p"
            . " LEFT JOIN xf_oc_charge AS c ON c.content_type = 'post' AND c.content_id = p.post_id"
            . " WHERE p.message_state = 'visible'"
            . " GROUP BY p.post_id HAVING COUNT(c.charge_id) = 0"
            . " ORDER BY p.post_id LIMIT 1"
        );
        if ($this->postId <= 0) {
            $this->markTestSkipped('No charge-free visible post available for the render test. Run ./scripts/dev.sh test seed.');
        }
        $this->authorId = (int)$this->db->fetchOne(
            'SELECT user_id FROM xf_post WHERE post_id = ?',
            [$this->postId]
        );

        $this->memberId = $this->findUser(
            'user_id <> ? AND is_staff = 0 AND is_admin = 0 AND is_moderator = 0',
            [$this->authorId]
        );
        $this->member2Id = $this->findUser(
            'user_id <> ? AND user_id <> ? AND is_staff = 0 AND is_admin = 0 AND is_moderator = 0',
            [$this->authorId, $this->memberId]
        );
        $this->adminId = $this->findUser('user_id <> ? AND (is_admin = 1 OR is_staff = 1)', [$this->authorId]);

        if ($this->authorId <= 0) {
            $this->markTestSkipped('No post author available for the render test. Run ./scripts/dev.sh test seed.');
        }
        if ($this->memberId <= 0) {
            $this->markTestSkipped('No non-staff reader available for the render test. Run ./scripts/dev.sh test seed.');
        }
        if ($this->adminId <= 0) {
            $this->markTestSkipped('No admin/staff user available for the render test. Run ./scripts/dev.sh test seed.');
        }

        $this->db->delete(
            'xf_oc_charge',
            "content_type = 'post' AND content_id = ?",
            [$this->postId]
        );
    }

    protected function tearDown(): void
    {
        if ($this->postId) {
            $this->db->delete(
                'xf_oc_charge',
                "content_type = 'post' AND content_id = ?",
                [$this->postId]
            );
        }
        foreach ($this->originalCurrencies AS $currencyId => $flags) {
            $this->db->update(
                'xf_oc_currency',
                [
                    'is_primary' => $flags['is_primary'],
                    'active' => $flags['active'],
                    'visible' => $flags['visible'],
                ],
                'currency_id = ?',
                [$currencyId]
            );
        }
        \XF::em()->clearEntityCache();
        \XF::setVisitor(null);
        RequestCache::reset();
    }

    public function testGuestSeesLockedBoxWithoutBody(): void
    {
        $this->assertGuestLockedBox($this->render(null));
    }

    public function testGuestWithBypassPermissionStillSeesLockedBox(): void
    {
        \XF::setVisitor(null);
        $html = $this->withPermission(null, 'ocChargeFree', true, function (): string {
            return $this->render(null);
        });
        $this->assertGuestLockedBox($html);
    }

    public function testNonPaidMemberSeesLockedBoxWithoutBody(): void
    {
        $html = $this->render($this->memberId);
        $this->assertStringNotContainsString('RENDER_SECRET', $html);
        $this->assertStringContainsString('Premium content', $html);
    }

    public function testPaidMemberSeesBody(): void
    {
        $this->seedCharge($this->memberId, 5.00);
        $html = $this->render($this->memberId);
        $this->assertStringContainsString('RENDER_SECRET', $html);
    }

    public function testPurchaseThroughServiceIsVisibleToTheNextRender(): void
    {
        $txnBefore = (int)$this->db->fetchOne(
            'SELECT COALESCE(MAX(transaction_id), 0) FROM xf_oc_transaction'
        );
        try {
            // Render while locked first: a cached paid answer would already be
            // false for this member.
            $before = $this->render($this->memberId);
            $this->assertStringNotContainsString('RENDER_SECRET', $before);

            $this->transact->adjust(
                $this->memberId,
                $this->currencyId,
                100.00,
                'octest_render_seed',
                0,
                'test'
            );
            $result = $this->transact->chargeForContent(
                $this->memberId,
                $this->authorId,
                $this->currencyId,
                5.00,
                'post',
                $this->postId
            );
            $this->assertSame('ok', $result);

            $after = $this->render($this->memberId);
            $this->assertStringContainsString('RENDER_SECRET', $after);

            // A fresh request drops the memo and still reads the purchase.
            RequestCache::reset();
            $fresh = $this->render($this->memberId);
            $this->assertStringContainsString('RENDER_SECRET', $fresh);
        } finally {
            $this->db->delete('xf_oc_transaction', 'transaction_id > ?', [$txnBefore]);
            $this->transact->rebuildAllBalancesFully();
        }
    }

    public function testAuthorSeesBodyAndStats(): void
    {
        $this->seedCharge($this->memberId, 5.00);
        $html = $this->render($this->authorId);
        $this->assertStringContainsString('RENDER_SECRET', $html);
        $this->assertStringContainsString('member unlocked this content', $html);
    }

    public function testAuthorStatsSumWhatEachBuyerPaidAtAnyPrice(): void
    {
        if ($this->member2Id <= 0) {
            $this->markTestSkipped('Need a second regular member. Run ./scripts/dev.sh test seed.');
        }
        $this->seedCharge($this->memberId, 3.00);
        $this->seedCharge($this->member2Id, 5.00);
        // A sale in another currency is neither counted nor summed.
        $this->seedCharge($this->adminId, 100.00, $this->currencyId + 1000);

        $html = $this->render($this->authorId);

        $this->assertStringContainsString('2 members unlocked this content', $html);
        $this->assertStringContainsString($this->earnedLine(8.00), $html);
    }

    public function testAuthorStatsSurviveAPriceChangeWithNoNewSales(): void
    {
        $this->seedCharge($this->memberId, 3.00);

        $html = $this->render($this->authorId, '[charge=9]RENDER_SECRET[/charge]');

        $this->assertStringContainsString('1 member unlocked this content', $html);
        $this->assertStringContainsString($this->earnedLine(3.00), $html);
    }

    public function testAuthorWithNoUnlocksSeesNoStatsLine(): void
    {
        $html = $this->render($this->authorId);

        $this->assertStringContainsString('RENDER_SECRET', $html);
        $this->assertStringNotContainsString('unlocked this content', $html);
    }

    public function testAdminBypassesWithoutPaying(): void
    {
        $html = $this->render($this->adminId);
        $this->assertStringContainsString('RENDER_SECRET', $html);
    }

    public function testMemberWithoutViewPermissionSeesNothing(): void
    {
        $html = $this->withPermission($this->memberId, 'ocView', false, function (): string {
            return $this->render($this->memberId);
        });
        $this->assertStringNotContainsString('RENDER_SECRET', $html);
        $this->assertStringNotContainsString('Premium content', $html);
        $this->assertStringNotContainsString('temporarily unavailable', $html);
    }

    public function testInactiveCurrencyFailsClosedButPaidKeepAccess(): void
    {
        if ($this->member2Id <= 0) {
            $this->markTestSkipped('Need a second regular member. Run ./scripts/dev.sh test seed.');
        }
        $this->seedCharge($this->memberId, 5.00);
        $this->db->update('xf_oc_currency', ['active' => 0], 'currency_id = ?', [$this->currencyId]);
        \XF::em()->clearEntityCache();

        $paidHtml = $this->render($this->memberId);
        $this->assertStringContainsString('RENDER_SECRET', $paidHtml, 'Paid buyers keep access');

        $freeHtml = $this->render($this->member2Id);
        $this->assertStringNotContainsString('RENDER_SECRET', $freeHtml);
        $this->assertStringContainsString('temporarily unavailable', $freeHtml);
    }

    public function testInvalidPriceFailsClosedForNonPaid(): void
    {
        $zeroDecimal = (int)$this->db->fetchOne(
            'SELECT currency_id FROM xf_oc_currency WHERE decimals = 0 AND currency_id <> ? ORDER BY currency_id LIMIT 1',
            [$this->currencyId]
        );
        if ($zeroDecimal <= 0) {
            $this->markTestSkipped('No 0-decimal currency available. Run ./scripts/dev.sh test seed.');
        }

        // [charge=1.5] is a valid tag but invalid for a 0-decimal currency.
        $this->db->update('xf_oc_currency', ['active' => 1, 'visible' => 1], 'currency_id = ?', [$zeroDecimal]);
        $this->db->update('xf_oc_currency', ['is_primary' => 0], 'currency_id = ?', [$this->currencyId]);
        $this->db->update('xf_oc_currency', ['is_primary' => 1], 'currency_id = ?', [$zeroDecimal]);
        RequestCache::reset();
        \XF::em()->clearEntityCache();

        $message = '[charge=1.5]RENDER_SECRET[/charge]';
        $memberHtml = $this->render($this->memberId, $message);
        $this->assertStringNotContainsString('RENDER_SECRET', $memberHtml);
        $this->assertStringContainsString('invalid price', $memberHtml);

        $authorHtml = $this->render($this->authorId, $message);
        $this->assertStringContainsString('RENDER_SECRET', $authorHtml);
    }

    public function testUnlockPostByADeniedMemberIsForbidden(): void
    {
        $reply = $this->withPermission($this->memberId, 'ocView', false, function () {
            return $this->unlockReply($this->memberId);
        });

        $this->assertInstanceOf(\XF\Mvc\Reply\Error::class, $reply);
        $this->assertSame(403, $reply->getResponseCode());
    }

    public function testExemptUnlockPostWritesNoRowsAndMovesNoCredits(): void
    {
        $cases = [
            'author' => $this->authorId,
            'staff' => $this->adminId,
            'bypass' => $this->memberId,
        ];

        $chargeCount = function (): int {
            return (int)$this->db->fetchOne(
                "SELECT COUNT(*) FROM xf_oc_charge WHERE content_type = 'post' AND content_id = ?",
                [$this->postId]
            );
        };

        foreach ($cases AS $name => $userId) {
            $txnBefore = (int)$this->db->fetchOne(
                'SELECT COALESCE(MAX(transaction_id), 0) FROM xf_oc_transaction'
            );
            $chargesBefore = $chargeCount();
            $balanceBefore = $this->transact->getBalance($userId, $this->currencyId);

            $reply = $this->withPermission($userId, 'ocView', false, function () use ($userId, $name) {
                if ($name !== 'bypass') {
                    return $this->unlockReply($userId);
                }
                return $this->withPermission($userId, 'ocChargeFree', true, function () use ($userId) {
                    return $this->unlockReply($userId);
                });
            });

            $this->assertInstanceOf(\XF\Mvc\Reply\Redirect::class, $reply, "{$name} should redirect");
            $this->assertSame($chargesBefore, $chargeCount(), "{$name} should write no charge row");
            $this->assertSame(
                $txnBefore,
                (int)$this->db->fetchOne(
                    'SELECT COALESCE(MAX(transaction_id), 0) FROM xf_oc_transaction'
                ),
                "{$name} should write no ledger row"
            );
            $this->assertEqualsWithDelta(
                $balanceBefore,
                $this->transact->getBalance($userId, $this->currencyId),
                0.0001,
                "{$name} should move no credits"
            );
        }
    }

    public function testBlockedMemberCannotUnlock(): void
    {
        $user = \XF::em()->find('XF:User', $this->memberId);
        $this->assertNotNull($user);
        $user->user_state = 'email_confirm';

        $reply = $this->unlockReply($this->memberId);

        $this->assertInstanceOf(\XF\Mvc\Reply\Error::class, $reply);
        $this->assertSame(403, $reply->getResponseCode());
    }

    public function testMemberWhoCanBuyGetsAFormCarryingThePriceSeen(): void
    {
        $this->withBalance(20.00, function (): void {
            $html = $this->render($this->memberId);

            $this->assertStringContainsString('credits/unlock', $html);
            $this->assertStringContainsString('name="price" value="5"', $html);
        });
    }

    public function testShortMemberSeesThePriceAndWhyWithoutAButton(): void
    {
        $this->withBalance(1.00, function (): void {
            $this->assertCannotBuy($this->render($this->memberId), 'This content costs');
        });
    }

    public function testBlockedMemberSeesThePriceAndWhyWithoutAButton(): void
    {
        $this->withBalance(20.00, function (): void {
            $user = \XF::em()->find('XF:User', $this->memberId);
            $user->user_state = 'email_confirm';

            // XenForo may drop ocView for unconfirmed accounts; keep it so
            // the box, not a denial, is what renders.
            $html = $this->withPermission($this->memberId, 'ocView', true, function (): string {
                return $this->render($this->memberId);
            });

            $this->assertCannotBuy($html, 'Your account cannot unlock content');
        });
    }

    public function testAuthorWhoCannotReceiveOnlyShowsThatItCannotBeUnlocked(): void
    {
        $this->withBalance(20.00, function (): void {
            $banned = (int)$this->db->fetchOne('SELECT is_banned FROM xf_user WHERE user_id = ?', $this->authorId);
            $this->db->update('xf_user', ['is_banned' => 1], 'user_id = ?', $this->authorId);
            try {
                $html = $this->render($this->memberId);
            } finally {
                $this->db->update('xf_user', ['is_banned' => $banned], 'user_id = ?', $this->authorId);
            }

            $this->assertCannotBuy($html, 'This content cannot be unlocked.');
            $this->assertStringNotContainsString('banned', $html);
        });
    }

    public function testUnsavedPriceShowsTheBlockPriceWithoutAButton(): void
    {
        $this->withBalance(20.00, function (): void {
            \XF::setVisitor(\XF::em()->find('XF:User', $this->memberId));
            $post = \XF::em()->find('XF:Post', $this->postId);
            $html = (string)\XF::app()->bbCode()->render(self::MESSAGE, 'html', 'post:post', $post);

            $this->assertStringContainsString('5.00', $html);
            $this->assertCannotBuy($html, 'cannot be unlocked');
        });
    }

    public function testAuthorStatsAppearOncePerPost(): void
    {
        $this->seedCharge($this->memberId, 50.00);

        $html = $this->render($this->authorId, '[charge=5]ONE[/charge][charge=50]TWO[/charge]');

        $this->assertStringContainsString('ONE', $html);
        $this->assertStringContainsString('TWO', $html);
        $this->assertSame(1, substr_count($html, 'member unlocked this content'));
    }

    protected function assertCannotBuy(string $html, string $why): void
    {
        $this->assertStringNotContainsString('RENDER_SECRET', $html);
        $this->assertStringContainsString($why, $html);
        $this->assertStringNotContainsString('credits/unlock', $html);
    }

    protected function withBalance(float $balance, callable $run): void
    {
        $txnBefore = (int)$this->db->fetchOne('SELECT COALESCE(MAX(transaction_id), 0) FROM xf_oc_transaction');
        try {
            $delta = $balance - $this->transact->getBalance($this->memberId, $this->currencyId);
            if (abs($delta) > 0.001) {
                $this->transact->adjust($this->memberId, $this->currencyId, $delta, 'octest_render_seed', 0, 'test');
            }
            $run();
        } finally {
            $this->db->delete('xf_oc_transaction', 'transaction_id > ?', [$txnBefore]);
            $this->transact->rebuildAllBalancesFully();
        }
    }

    protected function assertGuestLockedBox(string $html): void
    {
        $this->assertStringNotContainsString('RENDER_SECRET', $html);
        $this->assertTrue(
            strpos($html, 'Log in') !== false || strpos($html, 'credits/unlock') !== false,
            'Guest should see a login/unlock prompt'
        );
    }

    protected function render(?int $userId, string $message = self::MESSAGE): string
    {
        \XF::setVisitor($userId ? \XF::em()->find('XF:User', $userId) : null);

        $post = \XF::em()->find('XF:Post', $this->postId);
        $originalMessage = $post->message;
        $post->message = $message;
        try {
            return (string)\XF::app()->bbCode()->render($message, 'html', 'post:post', $post);
        } finally {
            $post->message = $originalMessage;
        }
    }

    /**
     * Override one global permission for a member (or the guest when $userId
     * is null), then restore the shared permission combination so random
     * order stays clean.
     */
    protected function withPermission(?int $userId, string $permission, bool $value, callable $run)
    {
        $user = $userId ? \XF::em()->find('XF:User', $userId) : \XF::visitor();
        $combinationId = (int)$user->permission_combination_id;
        $cache = \XF::permissionCache();
        $original = $cache->getGlobalPerms($combinationId) ?: [];
        $modified = $original;
        $modified['general'][$permission] = $value;
        $cache->setGlobalPerms($combinationId, $modified);
        try {
            return $run();
        } finally {
            $cache->setGlobalPerms($combinationId, $original);
        }
    }

    /**
     * Runs the unlock POST as $userId and returns the reply.
     */
    protected function unlockReply(int $userId): \XF\Mvc\Reply\AbstractReply
    {
        \XF::setVisitor(\XF::em()->find('XF:User', $userId));

        $request = new \XF\Http\Request(
            \XF::app()->inputFilterer(),
            ['content_type' => 'post', 'content_id' => $this->postId, 'amount' => 5],
            [],
            [],
            ['REQUEST_METHOD' => 'POST']
        );
        $controller = \XF::app()->controller(\OpenCredits\Credits\Pub\Controller\Credits::class, $request);
        return $controller->actionUnlock(new \XF\Mvc\ParameterBag([]));
    }

    protected function earnedLine(float $total): string
    {
        $currency = \XF::app()->em()->find('OpenCredits\Credits:Currency', $this->currencyId);
        return $currency->format($total) . ' earned';
    }

    protected function seedCharge(int $userId, float $amount, ?int $currencyId = null): void
    {
        $this->db->insert('xf_oc_charge', [
            'content_type' => 'post',
            'content_id' => $this->postId,
            'user_id' => $userId,
            'author_user_id' => $this->authorId,
            'currency_id' => $currencyId ?? $this->currencyId,
            'amount' => number_format($amount, 2, '.', ''),
            'charge_date' => \XF::$time,
        ]);
    }

    protected function findUser(string $where, array $params): int
    {
        return (int)$this->db->fetchOne(
            "SELECT user_id FROM xf_user WHERE user_state = 'valid' AND is_banned = 0 AND {$where}"
            . ' ORDER BY user_id LIMIT 1',
            $params
        );
    }
}
