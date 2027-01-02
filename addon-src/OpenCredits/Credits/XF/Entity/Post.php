<?php

declare(strict_types=1);

namespace OpenCredits\Credits\XF\Entity;

use OpenCredits\Credits\Service\ChargeAccess;
use OpenCredits\Credits\Service\ChargeRedactor;
use OpenCredits\Credits\Service\Transact;
use XF\Api\Result\EntityResult;
use XF\Api\Result\EntityResultInterface;

class Post extends XFCP_Post
{
    /**
     * The API's raw `message` follows the same access verdict as the rendered
     * post. Webhooks keep the raw text: they go to admin-configured
     * destinations, whoever happens to be the visitor when they fire.
     */
    protected function setupApiResultData(
        EntityResult $result,
        $verbosity = self::VERBOSITY_NORMAL,
        array $options = []
    ) {
        parent::setupApiResultData($result, $verbosity, $options);

        if ($result->getResultType() !== EntityResultInterface::TYPE_API
            || \XF::isApiBypassingPermissions()
        ) {
            return;
        }

        $message = (string)$this->message;
        $redacted = ChargeRedactor::redact($message, \XF::phrase('oc_charge_redacted')->render('raw'));
        if ($redacted !== $message && !$this->ocCanReadCharge()) {
            $result->message = $redacted;
        }
    }

    protected function ocCanReadCharge(): bool
    {
        try {
            /** @var Transact $transact */
            $transact = \XF::app()->service('OpenCredits\Credits:Transact');
            return ChargeAccess::allows($transact->contentCharge()->access($this, \XF::visitor()));
        } catch (\Throwable $e) {
            \XF::logException($e, false, 'OpenCredits charge API check failed: ');
            return false;
        }
    }
}
