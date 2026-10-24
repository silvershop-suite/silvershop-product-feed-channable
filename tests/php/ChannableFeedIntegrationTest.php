<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Channable\Tests;

use DOMDocument;
use DOMElement;
use SilverShop\Extension\ShopConfigExtension;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverShop\Page\ProductCategory;
use SilverShop\ProductFeed\Channable\ChannableChannelFeed;
use SilverShop\ProductFeed\Service\ProductFeedGenerator;
use SilverShop\ProductFeed\Service\ProductFeedSelector;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Versioned\Versioned;

/**
 * End-to-end: the product-feed core generator + the Channable channel + RawXmlFormat produce a valid, flat,
 * un-namespaced complete feed from real catalogue data — well-formed XML, no nesting/namespace, simple products and
 * variations present, variants grouped by item_group_id, and id == the SKU.
 */
class ChannableFeedIntegrationTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static bool $use_draft_site = true;

    private string $outputDir;

    protected function setUp(): void
    {
        parent::setUp();

        Config::modify()->set(ProductFeedSelector::class, 'reading_stage', Versioned::DRAFT);
        Config::modify()->set(ProductCategory::class, 'must_have_price', false);
        Config::modify()->set(Product::class, 'global_allow_purchase', true);
        Config::modify()->set(ShopConfigExtension::class, 'base_currency', 'EUR');

        $this->outputDir = sys_get_temp_dir() . '/pfc-' . uniqid('', true);
        Config::modify()->set(ProductFeedGenerator::class, 'output_dir', $this->outputDir);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->outputDir)) {
            foreach (glob($this->outputDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->outputDir);
        }
        parent::tearDown();
    }

    public function testGeneratesValidFlatFeedFromCatalogue(): void
    {
        $shop = ProductCategory::create(['Title' => 'Shop']);
        $shop->write();
        $apparel = ProductCategory::create(['Title' => 'Apparel', 'ParentID' => $shop->ID]);
        $apparel->write();

        $simple = Product::create([
            'Title' => 'Hat',
            'BasePrice' => 19.95,
            'InternalItemID' => 'HAT-1',
            'AllowPurchase' => true,
            'ParentID' => $apparel->ID,
            'Weight' => 0.2,
        ]);
        $simple->write();

        $varied = Product::create([
            'Title' => 'Jacket',
            'BasePrice' => 89.95,
            'InternalItemID' => 'JKT-1',
            'AllowPurchase' => true,
            'ParentID' => $apparel->ID,
        ]);
        $varied->write();
        foreach (['JKT-1-S', 'JKT-1-M'] as $sku) {
            $v = Variation::create(['ProductID' => $varied->ID, 'Price' => 89.95, 'InternalItemID' => $sku]);
            $v->write();
        }

        $result = ProductFeedGenerator::create()->generate(ChannableChannelFeed::create());
        $this->assertSame($this->outputDir . '/channable.xml', $result['path']);
        $this->assertSame(3, $result['items']); // Hat + 2 jacket variations

        $xml = (string) file_get_contents($result['path']);

        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $loaded = $dom->loadXML($xml);
        $errors = libxml_get_errors();
        libxml_clear_errors();

        $this->assertTrue($loaded, 'Generated Channable feed must be well-formed XML');
        $this->assertSame([], $errors);

        $root = $dom->documentElement;
        $this->assertInstanceOf(DOMElement::class, $root);
        $this->assertSame('products', $root->nodeName);

        // Flat + un-namespaced.
        $this->assertStringNotContainsString('xmlns', $xml);
        $this->assertStringNotContainsString('g:', $xml);
        $this->assertSame(3, $root->getElementsByTagName('product')->length);

        // Simple product + both variations present; variations share the parent item_group_id.
        $this->assertStringContainsString('<id>HAT-1</id>', $xml);
        $this->assertStringContainsString('<id>JKT-1-S</id>', $xml);
        $this->assertStringContainsString('<id>JKT-1-M</id>', $xml);
        $this->assertSame(2, substr_count($xml, '<item_group_id>JKT-1</item_group_id>'));
        $this->assertStringContainsString('<availability>in_stock</availability>', $xml);
        $this->assertStringContainsString('<weight>0.2</weight>', $xml);

        // product_type is the FULL category path, un-trimmed (Channable remaps itself) — unlike the Google feed,
        // which drops the root. Read via DOM so the "&gt;" escaping is decoded.
        $productTypes = [];
        foreach ($root->getElementsByTagName('product_type') as $node) {
            $productTypes[] = $node->textContent;
        }
        $this->assertContains('Shop > Apparel', $productTypes);

        // Flatness: no <product> child has element children.
        foreach ($root->getElementsByTagName('product') as $product) {
            foreach ($product->childNodes as $child) {
                if (!$child instanceof DOMElement) {
                    continue;
                }
                foreach ($child->childNodes as $grandChild) {
                    $this->assertNotInstanceOf(DOMElement::class, $grandChild, 'Feed must be flat (no nested groups)');
                }
            }
        }
    }
}
