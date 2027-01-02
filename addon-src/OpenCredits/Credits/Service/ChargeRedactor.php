<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Service;

/**
 * Removes [charge] blocks from a post message wherever the message leaves the
 * gated renderer: quotes, plain-text snippets, the search index and the API.
 *
 * It walks XenForo's parser AST, so it agrees with what renders: [code] and
 * [plain] literals are kept and an unclosed block is removed to the end.
 */
final class ChargeRedactor
{
    public static function redact(string $message, string $replacement = ''): string
    {
        if (stripos($message, '[charge') === false) {
            return $message;
        }
        try {
            $bbCode = \XF::app()->bbCode();
            $tree = $bbCode->parser()->parse($message, $bbCode->rules('post'));
        } catch (\Throwable $e) {
            // Fail closed: without a tree we cannot tell which part is charged.
            return $replacement;
        }
        return self::redactTree($tree, $replacement);
    }

    /**
     * Rebuilds the source text from a parser tree, minus the charge blocks.
     *
     * @param array<int, string|array<string, mixed>> $tree
     */
    public static function redactTree(array $tree, string $replacement): string
    {
        $out = '';
        foreach ($tree AS $node) {
            if (!is_array($node)) {
                $out .= $node;
            } elseif ($node['tag'] === 'charge') {
                $out .= $replacement;
            } else {
                $out .= $node['original'][0]
                    . self::redactTree($node['children'], $replacement)
                    . $node['original'][1];
            }
        }
        return $out;
    }
}
