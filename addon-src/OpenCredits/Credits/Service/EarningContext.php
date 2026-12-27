<?php

namespace OpenCredits\Credits\Service;

/**
 * Immutable facts for one award attempt. Callers supply the raw event facts
 * (visibility, first-post) and scope inputs; the Earning module owns every
 * eligibility and limit decision. Defaults match a direct integrator award:
 * visible content that is not a first post.
 */
final class EarningContext
{
    /**
     * @param int[] $userGroupIds
     */
    public function __construct(
        public readonly string $trigger,
        public readonly int $userId,
        public readonly int $contentId = 0,
        public readonly string $contentType = '',
        public readonly int $nodeId = 0,
        public readonly array $userGroupIds = [],
        public readonly ?string $dedupeKey = null,
        public readonly bool $isVisible = true,
        public readonly bool $isFirstPost = false,
        public readonly bool $isInsert = true,
        public readonly bool $wasVisible = false,
        public readonly bool $isCounted = true,
        public readonly bool $isSelfReaction = false
    ) {
    }
}
