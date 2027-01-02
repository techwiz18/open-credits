<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Integration;

use OpenCredits\Credits\Admin\Controller\Tools;
use OpenCredits\Credits\Job\Backfill;
use OpenCredits\Credits\Service\BackfillRunner;
use PHPUnit\Framework\TestCase;

/**
 * #24: the admin backfill action is a thin adapter around BackfillRunner.
 * These tests pin the only things the adapter owns: the parsed input it
 * passes, how each runner verdict maps to a job or a policy error, the
 * one-unfinished-run rule, and the result page.
 */
class BackfillAdaptersTest extends TestCase
{
    /** Whether this test registered the Tools class extension. */
    protected bool $toolsExtensionAdded = false;

    protected function setUp(): void
    {
        if (!class_exists('XF', false) || !\XF::app()) {
            $this->markTestSkipped('Set OC_XF_ROOT to a licensed XenForo install to run integration tests.');
        }
        $this->dropRun();
    }

    protected function tearDown(): void
    {
        if (class_exists('XF', false) && \XF::app()) {
            $this->dropRun();
        }
        if ($this->toolsExtensionAdded && class_exists('XF', false) && \XF::app()) {
            \XF::app()->extension()->removeClassExtensions(\XF::getClassForAlias(Tools::class));
        }
        $this->toolsExtensionAdded = false;
    }

    public function testAdminPassesParsedInputAndQueuesTheRun(): void
    {
        $runner = new BackfillRunnerStub();

        $reply = $this->adminController($runner, [
            'event_ids' => [4, '7'],
            'username' => '',
            'force' => 0,
        ])->actionBackfillSave();

        $this->assertSame(
            [[[4, 7], 0, false]],
            $runner->calls,
            'The action passes uint event ids, an unscoped run and no force.'
        );
        $this->assertInstanceOf(\XF\Mvc\Reply\Redirect::class, $reply);
        $this->assertStringContainsString('run-job', $reply->getUrl(), 'The admin is sent to the progress page.');

        $job = \XF::app()->jobManager()->getUniqueJob(Backfill::KEY);
        $this->assertNotEmpty($job, 'The run is queued.');
        $this->assertSame(1, (int)$job['manual_execute'], 'Closing the page leaves it for an admin to resume.');
        $this->assertSame($runner->state, unserialize($job['execute_data'])['state']);
    }

    public function testASecondRunIsRefusedUntilTheFirstIsCancelled(): void
    {
        $runner = new BackfillRunnerStub();
        $input = ['event_ids' => [2], 'force' => 1];
        $this->adminController($runner, $input)->actionBackfillSave();
        $queued = \XF::app()->jobManager()->getUniqueJob(Backfill::KEY);

        $reply = $this->adminController($runner, $input)->actionBackfillSave();

        $this->assertCount(1, $runner->calls, 'A refused run never resets the first run\'s markers.');
        $this->assertSame($queued, \XF::app()->jobManager()->getUniqueJob(Backfill::KEY));
        $this->assertSame('oc_tools_pending', $reply->getTemplateName());
        $output = $this->render('oc_tools_pending', $reply->getParams());
        $this->assertStringContainsString($this->renderedPhrase('ocadm_run_resume'), $output);
        $this->assertStringContainsString($this->renderedPhrase('ocadm_run_cancel'), $output);

        $this->adminController($runner, ['tool' => 'backfill'])->actionCancelRun();

        $this->assertEmpty(\XF::app()->jobManager()->getUniqueJob(Backfill::KEY));
    }

    public function testTheResultPageShowsTheSavedCounts(): void
    {
        \XF::app()->simpleCache()->setValue('OpenCredits/Credits', Backfill::KEY, ['awarded' => 4321, 'skipped' => [9]]);

        $params = $this->adminController(new BackfillRunnerStub(), ['finished' => 1])->actionBackfill()->getParams();

        $this->assertTrue($params['ran']);
        $output = $this->render('oc_tools_backfill', $params);
        $this->assertStringContainsString('4,321', $output);
        $this->assertStringContainsString($this->renderedPhrase('ocadm_back_to_tools'), $output);
    }

    public function testAdminResolvesTheMemberScope(): void
    {
        $user = \XF::finder('XF:User')->order('user_id')->fetchOne();
        if (!$user) {
            $this->markTestSkipped('No member to scope a backfill to.');
        }

        $runner = new BackfillRunnerStub();

        $this->adminController($runner, [
            'event_ids' => [2],
            'username' => $user->username,
            'force' => 1,
        ])->actionBackfillSave();

        $this->assertSame(
            [[[2], (int)$user->user_id, true]],
            $runner->calls,
            'A username resolves to a member scope and the force box is passed through.'
        );
    }

    public function testAdminMapsEveryRefusal(): void
    {
        $cases = [
            'no_events' => 'Select at least one event to backfill.',
            'no_eligible_events' => 'No eligible events selected. Only active post/thread events can be backfilled.',
            'inactive_currencies' => 'No eligible events selected. The chosen events use inactive currencies.',
        ];

        foreach ($cases as $verdict => $message) {
            $runner = new BackfillRunnerStub();
            $runner->verdict = $verdict;

            $reply = $this->adminController($runner, ['event_ids' => [2]])->actionBackfillSave();

            $this->assertInstanceOf(
                \XF\Mvc\Reply\Error::class,
                $reply,
                "The $verdict verdict is reported as an error."
            );
            $this->assertStringContainsString(
                $message,
                (string)$reply->getErrors()[0],
                "The $verdict verdict keeps its operator-facing message."
            );
            $this->assertEmpty(\XF::app()->jobManager()->getUniqueJob(Backfill::KEY), 'Nothing is queued.');
        }
    }

    public function testKnownMemberIsRequired(): void
    {
        $runner = new BackfillRunnerStub();

        $reply = $this->adminController($runner, [
            'event_ids' => [2],
            'username' => 'no_such_member_here',
        ])->actionBackfillSave();

        $this->assertInstanceOf(\XF\Mvc\Reply\Error::class, $reply);
        $this->assertStringContainsString('User not found', (string)$reply->getErrors()[0]);
        $this->assertSame([], $runner->calls, 'An unresolvable member never reaches the runner.');
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function adminController(BackfillRunnerStub $runner, array $input = []): BackfillToolsAdapterSpy
    {
        $request = new \XF\Http\Request(
            \XF::app()->inputFilterer(),
            $input,
            [],
            [],
            ['REQUEST_METHOD' => 'POST']
        );

        // The controller constructor resolves its root class through the
        // extension map, so register the spy before constructing it.
        if (!$this->toolsExtensionAdded) {
            \XF::app()->extension()->addClassExtension(Tools::class, BackfillToolsAdapterSpy::class);
            $this->toolsExtensionAdded = true;
        }

        return new BackfillToolsAdapterSpy(\XF::app(), $request, $runner);
    }

    protected function dropRun(): void
    {
        $jobs = \XF::app()->jobManager();
        $job = $jobs->getUniqueJob(Backfill::KEY);
        if ($job) {
            $jobs->cancelAndDequeueJob($job);
        }
        \XF::app()->simpleCache()->deleteValue('OpenCredits/Credits', Backfill::KEY);
    }

    /**
     * Renders the tracked admin template source directly, so a stale
     * compiled template cannot hide a template regression.
     *
     * @param array<string, mixed> $params
     */
    protected function render(string $name, array $params): string
    {
        $addonRoot = getenv('OC_ADDON_SRC') ?: __DIR__ . '/../../../addon-src/OpenCredits/Credits';
        $template = $addonRoot . '/_output/templates/admin/' . $name . '.html';
        if (!is_file($template)) {
            $template = \XF::getAddOnDirectory() . '/OpenCredits/Credits/_output/templates/admin/' . $name . '.html';
        }

        $source = file_get_contents($template);
        if ($source === false) {
            $this->fail("Could not read the tracked $name template source.");
        }

        $compiled = \XF::app()->templateCompiler()->compile($source, \XF::app()->language());
        /** @var array{code: callable} $data */
        $data = eval($compiled);

        return $data['code'](\XF::app()->templater(), $params);
    }

    /** Renders a phrase, failing if it is missing (XF would render its name). */
    protected function renderedPhrase(string $name): string
    {
        $phrase = (string)\XF::phrase($name);

        $this->assertNotSame(
            $name,
            $phrase,
            "The $name phrase is missing, so the template branch is not really rendered."
        );

        return $phrase;
    }
}

/**
 * Records the adapter's call and returns a canned verdict. Never touches a DB.
 */
class BackfillRunnerStub extends BackfillRunner
{
    /** @var array<int, array{0: int[], 1: int, 2: bool}> */
    public array $calls = [];

    public string $verdict = 'ok';

    /** @var array<string, mixed> */
    public array $state = ['events' => [], 'awarded' => 0, 'skipped' => []];

    public function __construct()
    {
    }

    public function start(array $eventIds, int $scopeUserId, bool $force): array
    {
        $this->calls[] = [$eventIds, $scopeUserId, $force];

        return ['verdict' => $this->verdict, 'state' => $this->verdict === 'ok' ? $this->state : []];
    }

    public function preview(): array
    {
        return [];
    }
}

/** Admin Tools controller bound to a stub runner. */
class BackfillToolsAdapterSpy extends Tools
{
    protected BackfillRunner $stub;

    public function __construct(\XF\App $app, \XF\Http\Request $request, BackfillRunner $stub)
    {
        $this->stub = $stub;
        parent::__construct($app, $request);
    }

    protected function backfillRunner(): BackfillRunner
    {
        return $this->stub;
    }
}
