<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Admin\Controller;

use OpenCredits\Credits\Entity\Currency as CurrencyEntity;
use XF\Admin\Controller\AbstractController;
use XF\ControllerPlugin\DeletePlugin;
use XF\Mvc\ParameterBag;

class Currency extends AbstractController
{
    protected function preDispatchController($action, ParameterBag $params)
    {
        $this->assertAdminPermission('ocCredits');
        $this->setSectionContext('ocCurrencies');
    }

    public function actionIndex(): \XF\Mvc\Reply\AbstractReply
    {
        $viewParams = [
            'currencies' => $this->finder('OpenCredits\Credits:Currency')
                ->order('currency_id')
                ->fetch(),
            'currencyCount' => $this->finder('OpenCredits\Credits:Currency')->total(),
            'eventCount' => $this->finder('OpenCredits\Credits:CreditEvent')->total(),
            'memberCount' => (int)$this->app->db()->fetchOne('SELECT COUNT(DISTINCT user_id) FROM xf_oc_balance'),
            'transactionCount' => (int)$this->app->db()->fetchOne('SELECT COUNT(*) FROM xf_oc_transaction'),
        ];
        return $this->view('OpenCredits\Credits:Currency\Listing', 'oc_currency_list', $viewParams);
    }

    protected function currencyAddEdit(CurrencyEntity $currency): \XF\Mvc\Reply\AbstractReply
    {
        $viewParams = ['currency' => $currency];
        return $this->view('OpenCredits\Credits:Currency\Edit', 'oc_currency_edit', $viewParams);
    }

    public function actionAdd(): \XF\Mvc\Reply\AbstractReply
    {
        $currency = $this->em()->create('OpenCredits\Credits:Currency');
        return $this->currencyAddEdit($currency);
    }

    public function actionEdit(ParameterBag $params): \XF\Mvc\Reply\AbstractReply
    {
        $currency = $this->assertCurrencyExists($params->currency_id);
        return $this->currencyAddEdit($currency);
    }

    public function actionSave(ParameterBag $params): \XF\Mvc\Reply\AbstractReply
    {
        $this->assertPostOnly();

        if ($params->currency_id) {
            $currency = $this->assertCurrencyExists($params->currency_id);
        } else {
            $currency = $this->em()->create('OpenCredits\Credits:Currency');
        }

        $input = $this->filter([
            'title' => 'str',
            'prefix' => 'str',
            'suffix' => 'str',
            'decimals' => 'uint',
            'allow_negative' => 'bool',
            'active' => 'bool',
            'is_primary' => 'bool',
            'visible' => 'bool',
        ]);
        $input['decimals'] = max(0, min(2, $input['decimals']));

        $this->formAction()->basicEntitySave($currency, $input)->run();

        return $this->redirect($this->buildLink('oc-currencies'));
    }

    public function actionDelete(ParameterBag $params): \XF\Mvc\Reply\AbstractReply
    {
        $currency = $this->assertCurrencyExists($params->currency_id);

        /** @var DeletePlugin $plugin */
        $plugin = $this->plugin(DeletePlugin::class);
        return $plugin->actionDelete(
            $currency,
            $this->buildLink('oc-currencies/delete', $currency),
            $this->buildLink('oc-currencies/edit', $currency),
            $this->buildLink('oc-currencies'),
            $currency->title
        );
    }

    protected function assertCurrencyExists($id, $with = null, $phraseKey = null): CurrencyEntity
    {
        return $this->assertRecordExists('OpenCredits\Credits:Currency', $id, $with, $phraseKey);
    }
}
