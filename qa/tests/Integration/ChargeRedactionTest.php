<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Integration;

use OpenCredits\Credits\Service\ChargeRedactor;

/**
 * Every path that shows a post outside the gated [charge] renderer must drop
 * the charged text. Uses unsaved Post entities over an existing thread, so it
 * writes nothing. Dev-only; skips without OC_XF_ROOT.
 */
class ChargeRedactionTest extends IntegrationTestCase
{
    protected const MESSAGE = 'Intro [charge=5]ZXQHIDDEN[/charge] outro';

    protected \XF\Entity\Thread $thread;
    protected \XF\Entity\User $author;
    protected \XF\Entity\User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists('XF', false) || !\XF::app()) {
            $this->markTestSkipped('Set OC_XF_ROOT to a licensed XenForo install to run integration tests.');
        }
        $thread = \XF::finder('XF:Thread')->where('discussion_state', 'visible')
            ->with(['Forum', 'FirstPost'])->order('thread_id')->fetchOne();
        $reader = \XF::finder('XF:User')->where([
            'is_staff' => false, 'is_admin' => false, 'is_moderator' => false, 'user_state' => 'valid',
        ])->where('user_id', '<>', $thread ? $thread->user_id : 0)->order('user_id')->fetchOne();
        if (!$thread || !$thread->FirstPost || !$thread->User || !$reader) {
            $this->markTestSkipped('No seeded thread and second member. Run ./scripts/dev.sh test seed.');
        }
        $this->thread = $thread;
        $this->author = $thread->User;
        $this->reader = $reader;
    }

    /** A copy of the thread's first post carrying a charged message, never saved. */
    protected function chargedPost(): \XF\Entity\Post
    {
        $post = $this->thread->FirstPost;
        $post->setAsSaved('message', self::MESSAGE);
        return $post;
    }

    protected function tearDown(): void
    {
        if (isset($this->thread) && $this->thread->FirstPost) {
            \XF::em()->detachEntity($this->thread->FirstPost);
            \XF::em()->detachEntity($this->thread);
        }
        parent::tearDown();
    }

    public function testRealParserKeepsLiteralTagsAndReplacesBlocks(): void
    {
        $this->assertSame('a - b', ChargeRedactor::redact('a [charge=5]X[/charge] b', '-'));
        $this->assertSame('a -', ChargeRedactor::redact('a [charge=5]unclosed X', '-'));
        $literal = '[code][charge=5]X[/charge][/code] [plain][charge=5]Y[/charge][/plain]';
        $this->assertSame($literal, ChargeRedactor::redact($literal, '-'));
    }

    public function testQuoteCarriesThePlaceholderInsteadOfTheText(): void
    {
        $quote = \XF::app()->stringFormatter()->getBbCodeForQuote(self::MESSAGE, 'post');

        $this->assertStringNotContainsString('ZXQHIDDEN', $quote);
        $this->assertStringContainsString(\XF::phrase('oc_charge_redacted')->render(), $quote);
        $this->assertStringContainsString('outro', $quote);
    }

    public function testSnippetsAndStructuredDataDropTheText(): void
    {
        $formatter = \XF::app()->stringFormatter();
        $outputs = [
            $formatter->stripBbCode(self::MESSAGE),
            $formatter->snippetString(self::MESSAGE, 0, ['stripBbCode' => true]),
            $formatter->snippetString(self::MESSAGE, 300, ['stripQuote' => true, 'term' => 'ZXQHIDDEN']),
        ];
        foreach ($outputs AS $output) {
            $this->assertStringContainsString('outro', $output);
            $this->assertStringNotContainsString('ZXQHIDDEN', $output);
        }
    }

    public function testEmailRenderHidesTheTextFromEveryViewer(): void
    {
        $post = $this->chargedPost();
        $admin = \XF::em()->find('XF:User', 1);
        foreach ([$this->author, $admin, $this->reader] AS $viewer) {
            $html = \XF::asVisitor($viewer, static function () use ($post): string {
                return \XF::app()->bbCode()->render($post->message, 'emailHtml', 'post', $post);
            });
            $this->assertStringNotContainsString('ZXQHIDDEN', $html);
            $this->assertStringContainsString(\XF::phrase('oc_charge_email_notice')->render(), $html);
        }
    }

    public function testApiMessageFollowsTheViewerAccess(): void
    {
        $this->assertStringNotContainsString('ZXQHIDDEN', $this->apiMessage($this->reader));
        $this->assertSame(self::MESSAGE, $this->apiMessage($this->author));
        $this->assertSame(self::MESSAGE, $this->apiMessage($this->reader, true));
    }

    public function testSuperUserKeyBypassingPermissionsGetsTheRawMessage(): void
    {
        $previous = \XF::apiKey();
        $key = \XF::em()->create('XF:ApiKey');
        $key->setTrusted('is_super_user', true);
        \XF::setApiKey($key);
        \XF::setApiBypassPermissions(true);
        try {
            $this->assertSame(self::MESSAGE, $this->apiMessage($this->reader));
        } finally {
            \XF::setApiBypassPermissions(false);
            \XF::setApiKey($previous);
        }
    }

    public function testSearchIndexRecordsDoNotContainTheText(): void
    {
        $post = $this->chargedPost();
        $search = \XF::app()->search();

        $record = $search->handler('thread')->getIndexData($this->thread);
        $this->assertStringNotContainsString('ZXQHIDDEN', $record->message);
        $this->assertStringContainsString('outro', $record->message);

        $post->setAsSaved('position', 1);
        $record = $search->handler('post')->getIndexData($post);
        $this->assertStringNotContainsString('ZXQHIDDEN', $record->message);
        $this->assertStringContainsString('outro', $record->message);
    }

    protected function apiMessage(\XF\Entity\User $viewer, bool $webhook = false): string
    {
        $post = $this->chargedPost();
        return \XF::asVisitor($viewer, static function () use ($post, $webhook): string {
            $result = $webhook ? $post->toWebhookResult() : $post->toApiResult();
            return (string)json_decode((string)json_encode($result->render()), true)['message'];
        });
    }
}
