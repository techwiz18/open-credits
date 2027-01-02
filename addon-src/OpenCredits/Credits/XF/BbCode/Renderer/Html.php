<?php

declare(strict_types=1);

namespace OpenCredits\Credits\XF\BbCode\Renderer;

use OpenCredits\Credits\BbCode\Charge;

class Html extends XFCP_Html
{
    /**
     * XenForo reuses one renderer for many messages, so per-message [charge]
     * state is dropped as each render starts.
     */
    protected function setupRender(array $ast, array $options)
    {
        parent::setupRender($ast, $options);
        Charge::startRender($this);
    }
}
