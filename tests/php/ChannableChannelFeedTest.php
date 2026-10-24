<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Channable\Tests;

use ReflectionClass;
use ReflectionMethod;
use SilverShop\CatalogData\Availability;
use SilverShop\CatalogData\CatalogProductData;
use SilverShop\CatalogData\CatalogProductDataFactory;
use SilverShop\CatalogData\Condition;
use SilverShop\Extension\ShopConfigExtension;
use SilverShop\Model\Variation\AttributeType;
use SilverShop\Model\Variation\AttributeValue;
use SilverShop\Model\Variation\Variation;
use SilverShop\Page\Product;
use SilverShop\Page\ProductCategory;
use SilverShop\ProductFeed\Channable\ChannableChannelFeed;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

/**
 * The Channable complete flat map: channel identity, id == feedId() parity, every VO accessor represented (the
 * completeness regression net), the new marketplace fields (quantity, weight/dimensions, secondary categories,
 * last_modified), attribute flattening, identifier_exists, item_group_id, sale_price and the price_as toggle.
 */
class ChannableChannelFeedTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static bool $use_draft_site = true;

    private ChannableChannelFeed $channel;
    private CatalogProductDataFactory $factory;
    private ProductCategory $shop;
    private ProductCategory $apparel;

    protected function setUp(): void
    {
        parent::setUp();

        Config::modify()->set(ProductCategory::class, 'must_have_price', false);
        Config::modify()->set(Product::class, 'global_allow_purchase', true);
        Config::modify()->set(ShopConfigExtension::class, 'base_currency', 'EUR');

        $this->channel = ChannableChannelFeed::create();
        $this->factory = CatalogProductDataFactory::create();

        $this->shop = ProductCategory::create(['Title' => 'Shop']);
        $this->shop->write();
        $this->apparel = ProductCategory::create(['Title' => 'Apparel', 'ParentID' => $this->shop->ID]);
        $this->apparel->write();
    }

    private function newProduct(array $data = []): Product
    {
        $product = Product::create(array_merge([
            'Title' => 'Rain Jacket',
            'BasePrice' => 89.95,
            'InternalItemID' => 'RJ-001',
            'AllowPurchase' => true,
            'ParentID' => $this->apparel->ID,
        ], $data));
        $product->write();

        return $product;
    }

    private function map(Product|Variation $buyable): array
    {
        return $this->channel->mapItem($this->factory->forBuyable($buyable), $buyable);
    }

    private function craftedVo(): CatalogProductData
    {
        return new CatalogProductData(
            feedId: 'RJ-001-RED',
            itemGroupId: 'RJ-001',
            title: 'Rain Jacket - Red',
            description: 'Waterproof.',
            link: 'https://shop.example/p',
            imageLink: 'https://shop.example/i.jpg',
            additionalImageLinks: ['https://shop.example/a.jpg', 'https://shop.example/b.jpg'],
            availability: Availability::InStock,
            price: 100.0,
            salePrice: 75.0,
            currency: 'EUR',
            brand: 'Acme',
            gtin: '4006381333931',
            mpn: 'MPN1',
            identifierExists: null,
            condition: Condition::New_,
            productType: 'Shop > Apparel',
            attributes: ['Colour' => 'Red', 'Size' => 'L', 'Shoe Width' => 'Wide'],
            quantity: 7,
            weight: 1.25,
            height: 10.0,
            width: 20.0,
            depth: 5.0,
            secondaryCategories: ['Shop > Sale', 'Shop > New in'],
            lastModified: '2026-10-24T12:00:00+00:00',
        );
    }

    public function testChannelIdentity(): void
    {
        $this->assertSame('channable', $this->channel->getChannelKey());
        $this->assertSame('channable.xml', $this->channel->getFileName());
        $this->assertSame('Channable (complete feed)', $this->channel->getTitle());
    }

    public function testCoreFieldMapFromRealProduct(): void
    {
        $mapped = $this->map($this->newProduct());

        $this->assertSame('RJ-001', $mapped['id']);
        $this->assertSame('Rain Jacket', $mapped['title']);
        $this->assertSame('89.95 EUR', $mapped['price']);
        $this->assertSame('EUR', $mapped['currency']);
        $this->assertSame('in_stock', $mapped['availability']);
        $this->assertSame('new', $mapped['condition']);
        $this->assertStringStartsWith('http', $mapped['link']);
    }

    public function testIdEqualsFeedIdForParity(): void
    {
        // id MUST be feedId() verbatim so feed id == conversion-tracking content_ids by construction.
        $product = $this->newProduct(['InternalItemID' => 'RJ-ABC']);
        $data = $this->factory->forProduct($product);
        $mapped = $this->channel->mapItem($data, $product);

        $this->assertSame($data->feedId(), $mapped['id']);
        $this->assertSame('RJ-ABC', $mapped['id']);
    }

    public function testCraftedVoMapsEveryField(): void
    {
        $mapped = $this->channel->mapItem($this->craftedVo(), null);

        $this->assertSame('RJ-001-RED', $mapped['id']);
        $this->assertSame('RJ-001', $mapped['item_group_id']);
        $this->assertSame('Rain Jacket - Red', $mapped['title']);
        $this->assertSame('Waterproof.', $mapped['description']);
        $this->assertSame('https://shop.example/p', $mapped['link']);
        $this->assertSame('https://shop.example/i.jpg', $mapped['image_link']);
        $this->assertSame(
            ['https://shop.example/a.jpg', 'https://shop.example/b.jpg'],
            $mapped['additional_image_link']
        );
        $this->assertSame('in_stock', $mapped['availability']);
        $this->assertSame('100.00 EUR', $mapped['price']);
        $this->assertSame('75.00 EUR', $mapped['sale_price']);
        $this->assertSame('EUR', $mapped['currency']);
        $this->assertSame('Acme', $mapped['brand']);
        $this->assertSame('4006381333931', $mapped['gtin']);
        $this->assertSame('MPN1', $mapped['mpn']);
        $this->assertSame('new', $mapped['condition']);
        $this->assertSame('Shop > Apparel', $mapped['product_type']);
        // New marketplace fields.
        $this->assertSame(['Shop > Sale', 'Shop > New in'], $mapped['secondary_product_type']);
        $this->assertSame(7, $mapped['quantity']);
        $this->assertSame('1.25', $mapped['weight']);
        $this->assertSame('10', $mapped['height']);
        $this->assertSame('20', $mapped['width']);
        $this->assertSame('5', $mapped['depth']);
        $this->assertSame('2026-10-24T12:00:00+00:00', $mapped['last_modified']);
        // Flattened attributes (slugified labels; colour/size surface named).
        $this->assertSame('Red', $mapped['colour']);
        $this->assertSame('L', $mapped['size']);
        $this->assertSame('Wide', $mapped['shoe_width']);
    }

    public function testEveryVoAccessorIsRepresentedInTheMap(): void
    {
        // Regression net: a new no-arg accessor on CatalogProductData that is not represented here fails this test,
        // so the "complete" feed stays complete as the VO grows.
        $representation = [
            'feedId' => 'id',
            'itemGroupId' => 'item_group_id',
            'title' => 'title',
            'description' => 'description',
            'link' => 'link',
            'imageLink' => 'image_link',
            'additionalImageLinks' => 'additional_image_link',
            'availability' => 'availability',
            'price' => 'price',
            'salePrice' => 'sale_price',
            'formattedPrice' => 'price',
            'formattedSalePrice' => 'sale_price',
            'currency' => 'currency',
            'brand' => 'brand',
            'gtin' => 'gtin',
            'mpn' => 'mpn',
            'identifierExists' => 'identifier_exists',
            'condition' => 'condition',
            'productType' => 'product_type',
            'secondaryCategories' => 'secondary_product_type',
            'quantity' => 'quantity',
            'weight' => 'weight',
            'height' => 'height',
            'width' => 'width',
            'depth' => 'depth',
            'lastModified' => 'last_modified',
            'attributes' => '__flattened__',
        ];

        foreach ((new ReflectionClass(CatalogProductData::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->getNumberOfParameters() > 0) {
                continue;
            }
            $this->assertArrayHasKey(
                $method->getName(),
                $representation,
                sprintf(
                    'VO accessor %s() is not represented in ChannableChannelFeed::mapItem(); the complete feed must '
                    . 'emit every field — add it to the map (and to this guard).',
                    $method->getName()
                )
            );
        }
    }

    public function testIdentifierExistsNoWhenNoIdentifiers(): void
    {
        // No GTIN, MPN or brand → identifier_exists: no.
        $mapped = $this->map($this->newProduct());
        $this->assertSame('no', $mapped['identifier_exists']);
    }

    public function testIdentifierExistsOmittedWhenPresent(): void
    {
        $vo = $this->craftedVo(); // has gtin/mpn/brand, identifierExists null
        $mapped = $this->channel->mapItem($vo, null);
        $this->assertNull($mapped['identifier_exists']);
    }

    public function testItemGroupIdForVariationAndAbsentForSimple(): void
    {
        $this->assertNull($this->map($this->newProduct())['item_group_id']);

        $product = $this->newProduct(['InternalItemID' => 'RJ-001']);
        $variation = Variation::create([
            'ProductID' => $product->ID,
            'Price' => 89.95,
            'InternalItemID' => 'RJ-001-RED',
        ]);
        $variation->write();

        $mapped = $this->map($variation);
        $this->assertSame('RJ-001-RED', $mapped['id']);
        $this->assertSame('RJ-001', $mapped['item_group_id']);
    }

    public function testSalePriceOnlyWhenReduced(): void
    {
        // No reduction on a plain product → no sale_price element.
        $mapped = $this->map($this->newProduct());
        $this->assertNull($mapped['sale_price']);
    }

    public function testAttributeFlatteningFromRealVariation(): void
    {
        $product = $this->newProduct();
        $colourType = AttributeType::create(['Name' => 'Colour', 'Label' => 'Colour']);
        $colourType->write();
        $colour = AttributeValue::create(['Value' => 'Red', 'TypeID' => $colourType->ID]);
        $colour->write();

        $variation = Variation::create(['ProductID' => $product->ID, 'Price' => 89.95]);
        $variation->write();
        $variation->AttributeValues()->add($colour);

        $mapped = $this->map($variation);
        $this->assertSame('Red', $mapped['colour']);
    }

    public function testAttributesSuppressedWhenDisabled(): void
    {
        Config::modify()->set(ChannableChannelFeed::class, 'include_attributes', false);
        $mapped = $this->channel->mapItem($this->craftedVo(), null);

        $this->assertArrayNotHasKey('colour', $mapped);
        $this->assertArrayNotHasKey('size', $mapped);
        $this->assertArrayNotHasKey('shoe_width', $mapped);
        // Fixed columns are unaffected.
        $this->assertSame('RJ-001-RED', $mapped['id']);
    }

    public function testPriceAsSplitEmitsBareNumericPrice(): void
    {
        Config::modify()->set(ChannableChannelFeed::class, 'price_as', 'split');
        $mapped = $this->channel->mapItem($this->craftedVo(), null);

        $this->assertSame('100.00', $mapped['price']);
        $this->assertSame('75.00', $mapped['sale_price']);
        $this->assertSame('EUR', $mapped['currency']);
    }
}
