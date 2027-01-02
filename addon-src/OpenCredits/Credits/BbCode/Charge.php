<?php

declare(strict_types=1);

namespace OpenCredits\Credits\BbCode;

use OpenCredits\Credits\Service\ChargeAccess;
use OpenCredits\Credits\Service\ContentCharge;
use XF\BbCode\Renderer\EmailHtml;
use XF\BbCode\Renderer\Html;

/**
 * [charge=AMOUNT]…[/charge] shows its contents to members who have paid, the
 * author, staff, and exempt members, and shows a locked box to everyone else.
 *
 * This is a credits-gated display ("premium content"), not content protection:
 * the text remains in the post message. Quotes, snippets, search and the API
 * drop it through Service\ChargeRedactor, and emails never carry it.
 *
 * v1 scope: forum posts, primary currency, one purchase per (post, member).
 */
class Charge
{
    /** @var \WeakMap<Html, array<int, true>>|null Posts whose unlock count a renderer has shown. */
    protected static ?\WeakMap $statsShown = null;

    /**
     * Charge prices found in a message, using XenForo's own parser/AST so the
     * result matches what actually renders: `[code]`/`[plain]` contents are
     * skipped and malformed tags (e.g. spaces around `=`) are ignored.
     *
     * @return string[]
     */
    public static function amountsInMessage(string $message): array
    {
        return ContentCharge::amountsInMessage($message);
    }

    /**
     * The highest valid charge price in a message. Because one purchase
     * unlocks the whole post, the post's price is the most expensive block —
     * otherwise a reader could pay the cheapest block and read the rest.
     */
    public static function maxAmount(string $message, int $decimals): ?float
    {
        return ContentCharge::priceForMessage($message, $decimals);
    }

    public static function render(array $children, $option, array $tag, array $options, Html $renderer)
    {
        $visitor = \XF::visitor();
        $entity = $options['entity'] ?? null;

        // Mail is rendered under whoever triggered it, not the recipient, so
        // the viewer's access says nothing about who will read it.
        if ($entity instanceof \XF\Entity\Post && $renderer instanceof EmailHtml) {
            return self::emailNotice();
        }

        try {
            $quote = self::charge()->quote($entity, $visitor, (string)$option);
            $verdict = $quote['verdict'];
            if ($verdict === ChargeAccess::DENIED) {
                return '';
            }
            $currency = $quote['currency_id']
                ? \XF::app()->em()->find('OpenCredits\Credits:Currency', $quote['currency_id'])
                : null;

            if (!ChargeAccess::allows($verdict)) {
                if (!$currency) {
                    return self::unavailable('oc_charge_unavailable');
                }
                if ($quote['price'] === null) {
                    return self::unavailable('oc_charge_invalid_price');
                }
                return self::lockedBox($entity, $visitor, $currency, $quote);
            }

            // One count per post, under its first block. Claimed before the
            // children render so a nested block cannot take it.
            $stats = ChargeAccess::isAuthor($verdict) && $quote['unlocks'] > 0 && $currency
                && self::claimStats($renderer, (int)$entity->getEntityId())
                ? self::authorStats($quote['unlocks'], $quote['price'], $currency)
                : '';

            return self::renderChildren($children, $options, $renderer) . $stats;
        } catch (\Throwable $e) {
            \XF::logException($e, false, 'OpenCredits charge render failed: ');
            return self::unavailable('oc_charge_unavailable');
        }
    }

    /** @param array<string, mixed> $quote A locked charge quote with a price. */
    protected static function lockedBox(\XF\Entity\Post $entity, $visitor, $currency, array $quote): string
    {
        $price = (float)$quote['price'];
        $balance = (float)($quote['balance'] ?? 0.0);
        $reason = $quote['reason'];

        return \XF::app()->templater()->renderTemplate('public:oc_charge_locked', [
            'price' => $currency->format($price),
            'priceValue' => (string)$price,
            'currency' => $currency,
            'contentType' => (string)$entity->getEntityContentType(),
            'contentId' => (int)$entity->getEntityId(),
            'currencyId' => $quote['currency_id'],
            'isGuest' => !$visitor->user_id,
            'canBuy' => $reason === null,
            'reason' => $reason === null ? '' : self::reasonText($reason, $currency, $price, $balance),
            // Still passed for customised copies of the template.
            'canAfford' => $balance >= $price,
            'balance' => $balance,
            'balanceFormatted' => $currency->format($balance),
        ]);
    }

    protected static function reasonText(string $reason, $currency, float $price, float $balance): string
    {
        switch ($reason) {
            case ContentCharge::NO_FUNDS:
                return \XF::phrase('oc_charge_insufficient', [
                    'balance' => $currency->format($balance),
                    'price' => $currency->format($price),
                ])->render('raw');
            case ContentCharge::STANDING:
                return \XF::phrase('oc_charge_blocked_standing')->render('raw');
            default:
                // An author who cannot receive is not explained further.
                return \XF::phrase('oc_charge_blocked_unavailable')->render('raw');
        }
    }

    /**
     * Forgets the unlock counts shown by this renderer's previous render.
     * Called by the XF\BbCode\Renderer\Html extension.
     */
    public static function startRender(Html $renderer): void
    {
        if (self::$statsShown) {
            unset(self::$statsShown[$renderer]);
        }
    }

    /** True for the first block of a post in one render. */
    protected static function claimStats(Html $renderer, int $postId): bool
    {
        self::$statsShown ??= new \WeakMap();
        $shown = self::$statsShown[$renderer] ?? [];
        if (isset($shown[$postId])) {
            return false;
        }
        $shown[$postId] = true;
        self::$statsShown[$renderer] = $shown;
        return true;
    }

    protected static function renderChildren(array $children, array $options, Html $renderer): string
    {
        return $renderer->renderSubTree($children, $options);
    }

    protected static function emailNotice(): string
    {
        return '<div><i>' . \XF::escapeString(\XF::phrase('oc_charge_email_notice')->render('raw')) . '</i></div>';
    }

    protected static function unavailable(string $phrase): string
    {
        try {
            return \XF::app()->templater()->renderTemplate('public:oc_charge_unavailable', [
                'message' => \XF::phrase($phrase)->render(),
            ]);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Author-only line showing how many members paid and how much that earned.
     */
    protected static function authorStats(int $count, float $price, $currency): string
    {
        return \XF::app()->templater()->renderTemplate('public:oc_charge_author_stats', [
            'count' => $count,
            'total' => $currency->format($count * $price),
        ]);
    }

    protected static function charge(): ContentCharge
    {
        return \XF::app()->service('OpenCredits\Credits:Transact')->contentCharge();
    }
}
