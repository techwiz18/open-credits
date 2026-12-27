<?php

// Analysis-only doubles for phpstan. Never loaded by PHPUnit: the unit
// bootstrap owns the shared XF stubs (facade, entity parents) so calls on
// $this->db() / $this->app / \XF resolve. All returns are mixed, so only
// real defects report (unknown symbols, undefined variables, bad calls on
// known signatures) — never XF's untyped surface or the missing runtime.

namespace XF\Entity {
    if (!class_exists('XF\Entity\User', false)) {
        class User
        {
            /** @var mixed */
            public $__props;
            /** @return mixed */
            public function __get($name)
            {
                return null;
            }
        }
    }
}

namespace {
    require __DIR__ . '/bootstrap.php';
}
