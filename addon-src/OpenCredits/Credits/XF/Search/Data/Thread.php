<?php

declare(strict_types=1);

namespace OpenCredits\Credits\XF\Search\Data;

use OpenCredits\Credits\Service\ChargeRedactor;
use XF\Mvc\Entity\Entity;

class Thread extends XFCP_Thread
{
    /** Charged text is never indexed, so it cannot be searched for. */
    public function getIndexData(Entity $entity)
    {
        $record = parent::getIndexData($entity);
        if ($record) {
            $record->message = ChargeRedactor::redact($record->message);
        }
        return $record;
    }
}
