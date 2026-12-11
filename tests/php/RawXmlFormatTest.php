<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Channable\Tests;

use DOMDocument;
use DOMElement;
use SilverShop\ProductFeed\Channable\ChannableChannelFeed;
use SilverShop\ProductFeed\Channable\RawXmlFormat;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * The flat, un-namespaced raw serializer: content type / extension, well-formed XML, the flatness guard (no {@code
 * g:} namespace, no element nesting below the item, no attribute-borne data — the anti-RssGFormat invariant),
 * repeated elements for a list, scalar escaping and empty-value skipping.
 */
class RawXmlFormatTest extends SapphireTest
{
    protected $usesDatabase = true;

    private RawXmlFormat $format;

    protected function setUp(): void
    {
        parent::setUp();
        $this->format = RawXmlFormat::create();
    }

    public function testContentTypeAndExtension(): void
    {
        $this->assertStringContainsString('application/xml', $this->format->getContentType());
        $this->assertSame('xml', $this->format->getFileExtension());
    }

    public function testRendersScalarElements(): void
    {
        $item = $this->format->renderItem(['id' => 'RJ-001', 'title' => 'Rain Jacket']);
        $this->assertStringContainsString('<id>RJ-001</id>', $item);
        $this->assertStringContainsString('<title>Rain Jacket</title>', $item);
        $this->assertStringContainsString('<product>', $item);
        $this->assertStringContainsString('</product>', $item);
    }

    public function testEscapesXmlSpecialCharacters(): void
    {
        $item = $this->format->renderItem(['title' => 'Jack & Jill <b> "quote" \'q\'']);
        $this->assertStringContainsString('Jack &amp; Jill &lt;b&gt;', $item);
        $this->assertStringContainsString('&quot;quote&quot;', $item);
        $this->assertStringNotContainsString('<b>', $item);
    }

    public function testEscapesAmpersandInUrls(): void
    {
        $item = $this->format->renderItem(['link' => 'https://shop.example/p?a=1&b=2']);
        $this->assertStringContainsString('a=1&amp;b=2', $item);
    }

    public function testSkipsEmptyValues(): void
    {
        $item = $this->format->renderItem(['id' => 'X', 'brand' => null, 'mpn' => '', 'extra' => []]);
        $this->assertStringContainsString('<id>X</id>', $item);
        $this->assertStringNotContainsString('brand', $item);
        $this->assertStringNotContainsString('mpn', $item);
        $this->assertStringNotContainsString('extra', $item);
    }

    public function testRepeatedElementForListOfScalars(): void
    {
        $item = $this->format->renderItem(['additional_image_link' => ['https://x/a.jpg', 'https://x/b.jpg']]);
        $this->assertSame(2, substr_count($item, '<additional_image_link>'));
        $this->assertStringContainsString('<additional_image_link>https://x/a.jpg</additional_image_link>', $item);
    }

    public function testAssociativeArrayIsSkippedNotNested(): void
    {
        // The anti-RssGFormat guard: a nested/associative value must never produce a nested group (Channable drops
        // those). It is skipped entirely.
        $item = $this->format->renderItem(['id' => 'X', 'shipping' => ['country' => 'NL', 'price' => '4.95']]);
        $this->assertStringContainsString('<id>X</id>', $item);
        $this->assertStringNotContainsString('shipping', $item);
        $this->assertStringNotContainsString('<country>', $item);
        $this->assertStringNotContainsString('NL', $item);
    }

    public function testFullDocumentIsWellFormedFlatAndUnnamespaced(): void
    {
        $channel = ChannableChannelFeed::create();
        $siteConfig = SiteConfig::current_site_config();

        $xml = $this->format->renderHeader($siteConfig, $channel)
            . $this->format->renderItem([
                'id' => 'RJ-001',
                'title' => 'Rain Jacket & Hood',
                'price' => '89.95 EUR',
                'availability' => 'in_stock',
                'additional_image_link' => ['https://x/a.jpg', 'https://x/b.jpg'],
                'color' => 'Red',
            ])
            . $this->format->renderFooter();

        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $loaded = $dom->loadXML($xml);
        $errors = libxml_get_errors();
        libxml_clear_errors();

        $this->assertTrue($loaded, 'Generated feed must be well-formed XML');
        $this->assertSame([], $errors);

        $root = $dom->documentElement;
        $this->assertInstanceOf(DOMElement::class, $root);
        $this->assertSame('products', $root->nodeName);

        // Flatness invariant 1: no g: (or any) namespace anywhere.
        $this->assertStringNotContainsString('xmlns:g', $xml);
        $this->assertStringNotContainsString('g:', $xml);
        $this->assertSame('', $root->namespaceURI ?? '');

        // Flatness invariant 2+3: every <product> child is a leaf (no element children) and carries no attributes.
        foreach ($root->getElementsByTagName('product') as $product) {
            foreach ($product->childNodes as $child) {
                if (!$child instanceof DOMElement) {
                    continue;
                }
                $this->assertFalse($child->hasAttributes(), "Element <{$child->nodeName}> must not carry attributes");
                foreach ($child->childNodes as $grandChild) {
                    $this->assertNotInstanceOf(
                        DOMElement::class,
                        $grandChild,
                        "Element <{$child->nodeName}> must have no element children (flat only)"
                    );
                }
            }
        }
    }

    public function testOneOddCharacterDoesNotBreakTheFile(): void
    {
        $item = $this->format->renderItem([
            'id' => 'MUG-1',
            'title' => "Mug\x0Bblue\x00",
            'description' => "Caf\xE9 mug, \u{00E9}t\u{00E9} \u{1F600}",
        ]);
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<products>' . $item . '</products>';

        $dom = new DOMDocument();
        $this->assertTrue(@$dom->loadXML($xml), 'The channel can read the whole file.');
        $this->assertSame('Mugblue', $dom->getElementsByTagName('title')->item(0)?->textContent);
        $this->assertSame("Caf? mug, \u{00E9}t\u{00E9} \u{1F600}", $dom->getElementsByTagName('description')->item(0)?->textContent);
    }
}
