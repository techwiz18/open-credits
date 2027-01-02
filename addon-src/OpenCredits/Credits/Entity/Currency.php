<?php

namespace OpenCredits\Credits\Entity;

use OpenCredits\Credits\Service\Transact;
use XF\Mvc\Entity\Entity;
use XF\Mvc\Entity\Structure;

/**
 * Owns the currency lifecycle rules, so every save and delete obeys them:
 * the precision guard, exactly one primary which is active and visible, the
 * deletion checks and the follow-up work of a primary switch.
 *
 * @property int $currency_id
 * @property string $title
 * @property string $prefix
 * @property string $suffix
 * @property int $decimals
 * @property bool $allow_negative
 * @property bool $active
 * @property bool $is_primary
 * @property bool $visible
 */
class Currency extends Entity
{
    public static function getStructure(Structure $structure): Structure
    {
        $structure->table = 'xf_oc_currency';
        $structure->shortName = 'OpenCredits\Credits:Currency';
        $structure->primaryKey = 'currency_id';
        $structure->columns = [
            'currency_id' => ['type' => self::UINT, 'autoIncrement' => true, 'nullable' => false],
            'title' => ['type' => self::STR, 'maxLength' => 100, 'required' => true],
            'prefix' => ['type' => self::STR, 'maxLength' => 25, 'default' => '$'],
            'suffix' => ['type' => self::STR, 'maxLength' => 25, 'default' => ''],
            // Balance columns are DECIMAL(10,2).
            'decimals' => ['type' => self::UINT, 'default' => 2, 'max' => 2],
            'allow_negative' => ['type' => self::BOOL, 'default' => true],
            'active' => ['type' => self::BOOL, 'default' => true],
            'is_primary' => ['type' => self::BOOL, 'default' => false],
            'visible' => ['type' => self::BOOL, 'default' => true],
        ];
        $structure->getters = [];
        $structure->relations = [];
        return $structure;
    }

    public function format(float $amount): string
    {
        return $this->prefix . number_format($amount, $this->decimals) . $this->suffix;
    }

    protected function _preSave()
    {
        if ($this->isUpdate() && $this->decimals < (int)$this->getExistingValue('decimals')) {
            $rounded = $this->transact()->ledgerWrite()
                ->countUnrepresentableBalances($this->currency_id, $this->decimals);
            if ($rounded) {
                $this->error(\XF::phrase('ocadm_currency_precision_x', [
                    'count' => $rounded,
                    'decimals' => $this->decimals,
                ]), 'decimals');
            }
        }

        if ($this->is_primary) {
            if (!$this->active || !$this->visible) {
                $this->error(\XF::phrase('ocadm_currency_primary_state'), 'is_primary');
            }
        } elseif ($this->isUpdate() && $this->getExistingValue('is_primary')) {
            $otherPrimary = $this->db()->fetchOne(
                'SELECT currency_id FROM xf_oc_currency WHERE is_primary = 1 AND currency_id <> ?',
                $this->currency_id
            );
            if (!$otherPrimary) {
                $this->error(\XF::phrase('ocadm_currency_primary_required'), 'is_primary');
            }
        }
    }

    protected function _postSave()
    {
        if ($this->is_primary && $this->isChanged('is_primary')) {
            $this->db()->query(
                'UPDATE xf_oc_currency SET is_primary = 0 WHERE currency_id <> ?',
                $this->currency_id
            );
            $transact = $this->transact();
            $transact->requestCache()->invalidate();
            // A new primary has never been burned: mark the last run now so
            // the next cron does not fire an immediate surprise pass.
            $transact->demurrageRunner()->seedLastRun(\XF::$time, $this->decimals);
            $transact->ledgerWrite()->recopyPrimaryMirror();
        }
    }

    protected function _preDelete()
    {
        if ($this->is_primary) {
            $this->error(\XF::phrase('ocadm_currency_delete_primary'));
        } elseif ($this->hasRowsIn('xf_oc_event')) {
            $this->error(\XF::phrase('ocadm_currency_delete_events'));
        } elseif ($this->hasRowsIn('xf_oc_transaction')) {
            $this->error(\XF::phrase('ocadm_currency_delete_history'));
        } elseif ($this->hasRowsIn('xf_oc_code')) {
            $this->error(\XF::phrase('ocadm_currency_delete_codes'));
        } elseif (
            // Pruning can leave a currency with no transaction rows but live
            // balance/snapshot rows. Block deletion rather than orphan them.
            $this->hasRowsIn('xf_oc_balance')
            || $this->hasRowsIn('xf_oc_snapshot')
            || $this->hasRowsIn('xf_oc_charge')
        ) {
            $this->error(\XF::phrase('ocadm_currency_delete_in_use'));
        }
    }

    protected function hasRowsIn(string $table): bool
    {
        return (bool)$this->db()->fetchOne(
            "SELECT 1 FROM {$table} WHERE currency_id = ? LIMIT 1",
            $this->currency_id
        );
    }

    protected function transact(): Transact
    {
        /** @var Transact $transact */
        $transact = $this->app()->service('OpenCredits\Credits:Transact');
        return $transact;
    }
}
