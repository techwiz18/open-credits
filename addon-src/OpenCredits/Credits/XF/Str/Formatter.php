<?php

declare(strict_types=1);

namespace OpenCredits\Credits\XF\Str;

use OpenCredits\Credits\Service\ChargeRedactor;

class Formatter extends XFCP_Formatter
{
    /**
     * Every plain-text use of a message (meta description, structured data,
     * snippets) passes through here. Charged text is dropped, as XenForo does
     * for spoilers.
     */
    public function stripBbCode($string, array $options = [])
    {
        if (is_string($string)) {
            $string = ChargeRedactor::redact($string);
        }
        return parent::stripBbCode($string, $options);
    }

    /**
     * A quote republishes the text under another post, so charged blocks are
     * replaced for every quoter, the author and buyers included.
     */
    public function getBbCodeForQuote($bbCode, $context)
    {
        if ($context === 'post') {
            $bbCode = ChargeRedactor::redact((string)$bbCode, \XF::phrase('oc_charge_redacted')->render('raw'));
        }
        return parent::getBbCodeForQuote($bbCode, $context);
    }
}
