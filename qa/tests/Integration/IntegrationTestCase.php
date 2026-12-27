<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Integration;

use OpenCredits\Credits\Service\RequestCache;
use PHPUnit\Framework\TestCase;

/**
 * Request-isolation base: every case starts from an empty RequestCache, the
 * same seam Listener::visitorSetup() uses at the request boundary. Shared
 * earning-test fixtures live here so the suites stay consistent.
 */
abstract class IntegrationTestCase extends TestCase
{
    /** @var array<string, mixed> */
    protected array $earningOptionSnapshot = [];

    protected function setUp(): void
    {
        parent::setUp();
        RequestCache::reset();
    }

    /**
     * Snapshot the earning-affecting options and pin deterministic defaults.
     */
    protected function snapshotEarningOptions(): void
    {
        $options = \XF::app()->options();
        foreach ([
            'ocInflationEnabled',
            'ocInflationBalanceCap',
            'ocInflationFaucetDaily',
            'ocInflationDemurrageRate',
            'ocInflationDemurrageDays',
            'ocSendEarnAlerts',
        ] as $key) {
            $this->earningOptionSnapshot[$key] = $options->{$key} ?? null;
        }
        $options->ocInflationEnabled = true;
        $options->ocInflationBalanceCap = 0;
        $options->ocInflationFaucetDaily = 0;
        $options->ocInflationDemurrageRate = 0;
        $options->ocInflationDemurrageDays = 7;
        $options->ocSendEarnAlerts = 0;
    }

    protected function restoreEarningOptions(): void
    {
        if ($this->earningOptionSnapshot && \XF::app()) {
            $options = \XF::app()->options();
            foreach ($this->earningOptionSnapshot as $key => $value) {
                $options->{$key} = $value;
            }
            $this->earningOptionSnapshot = [];
        }
    }

    /**
     * Drop a member's award rows (ledger, balances, faucet, claims, alerts).
     */
    protected function clearAwardRows(int $userId): void
    {
        $db = \XF::db();
        foreach ([
            'xf_oc_transaction',
            'xf_oc_balance',
            'xf_oc_faucet',
            'xf_oc_daily_claim',
            'xf_oc_snapshot',
        ] as $table) {
            $db->delete($table, 'user_id = ?', [$userId]);
        }
        $db->delete('xf_user_alert', 'alerted_user_id = ?', [$userId]);
        $db->delete('xf_user_alert', "content_type = 'user' AND content_id = ?", [$userId]);
        RequestCache::reset();
    }

    /**
     * Create a throwaway member, removing any previous one with that username.
     *
     * @param array<string, mixed> $fields
     */
    protected function createThrowawayUser(string $username, array $fields = []): \XF\Entity\User
    {
        $this->removeThrowawayUserByName($username);
        $user = \XF::repository('XF:User')->setupBaseUser();
        $user->username = $username;
        $user->email = $username . '-' . bin2hex(random_bytes(4)) . '@example.invalid';
        $user->user_group_id = 2;
        $user->Auth->setPassword(bin2hex(random_bytes(16)));
        foreach ($fields as $field => $value) {
            $user->set($field, $value);
        }
        $user->save();
        return $user;
    }

    protected function removeThrowawayUserByName(string $username): void
    {
        $existing = \XF::em()->findOne('XF:User', ['username' => $username]);
        if ($existing) {
            $this->deleteMemberUser((int)$existing->user_id);
        }
    }

    /**
     * Delete a member and the rows that reference them in the test fixtures.
     */
    protected function deleteMemberUser(int $userId): void
    {
        $db = \XF::db();
        $this->clearAwardRows($userId);
        $db->delete('xf_approval_queue', "content_type = 'user' AND content_id = ?", [$userId]);
        $db->delete('xf_user_reject', 'user_id = ?', [$userId]);
        $db->delete('xf_oc_charge', 'user_id = ? OR author_user_id = ?', [$userId, $userId]);

        $user = \XF::em()->find('XF:User', $userId);
        if ($user && $user->exists()) {
            try {
                $user->delete();
            } catch (\Throwable $e) {
                $db->delete('xf_user', 'user_id = ?', [$userId]);
            }
        }
    }
}
