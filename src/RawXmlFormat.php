<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Channable;

use SilverShop\ProductFeed\Format\ChannelFeed;
use SilverShop\ProductFeed\Format\FeedFormat;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * A vendor-neutral "complete feed" serializer: a flat, un-namespaced XML document — {@code <products>} wrapping one
 * {@code <product>} per item, with only scalar child elements (a list value becomes a repeated sibling element). It
 * is the syntax half of the {@link ChannableChannelFeed}, but carries nothing Channable-specific: any pull-based feed
 * tool that wants "every field, flat" can reuse it under its own channel key.
 *
 * This is deliberately NOT {@code silvershop-suite/product-feed-google}'s {@code RssGFormat}: Channable's import only
 * supports flat XML/JSON and ignores values held in XML attributes, so this format never nests elements and never
 * emits attribute-borne data. Where {@code RssGFormat::renderTags()} recurses into associative arrays to build
 * nested groups (e.g. {@code g:shipping}), this handles ONLY scalars and lists of scalars; a non-list (associative)
 * array value is skipped rather than nested, so the flatness invariant can never be violated by a mapping mistake.
 */
class RawXmlFormat implements FeedFormat
{
    use Injectable;

    private const INDENT = '    ';

    public function getContentType(): string
    {
        return 'application/xml; charset=utf-8';
    }

    public function getFileExtension(): string
    {
        return 'xml';
    }

    public function renderHeader(SiteConfig $siteConfig, ChannelFeed $channel): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<products>' . "\n";
    }

    public function renderItem(array $mapped): string
    {
        $out = self::INDENT . '<product>' . "\n";
        foreach ($mapped as $name => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if (is_array($value)) {
                // Flat-only: a list of scalars becomes repeated sibling elements. A non-list (associative) array —
                // or a non-scalar element inside a list — would be a nested group, which Channable drops, so it is
                // skipped rather than nested. The ChannableChannelFeed map never emits one; this is the backstop
                // that keeps the flatness invariant impossible to violate by a mapping mistake.
                if (array_is_list($value)) {
                    foreach ($value as $element) {
                        if (is_scalar($element) && (string) $element !== '') {
                            $out .= $this->tag((string) $name, (string) $element);
                        }
                    }
                }
                continue;
            }

            if (is_scalar($value)) {
                $out .= $this->tag((string) $name, (string) $value);
            }
        }
        $out .= self::INDENT . '</product>' . "\n";

        return $out;
    }

    public function renderFooter(): string
    {
        return '</products>' . "\n";
    }

    private function tag(string $name, string $value): string
    {
        return self::INDENT . self::INDENT . '<' . $name . '>' . $this->escape($value) . '</' . $name . '>' . "\n";
    }

    /**
     * XML-escaped text. XML can't hold every character a product text can have: a control character (a vertical tab
     * or form feed pasted from a word processor) makes the whole file unreadable for the channel, so it is left out,
     * and a broken (non UTF-8) character becomes a question mark instead of emptying the whole value.
     */
    private function escape(string $value): string
    {
        $value = (string) preg_replace(
            '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
            '',
            mb_scrub($value, 'UTF-8')
        );

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
