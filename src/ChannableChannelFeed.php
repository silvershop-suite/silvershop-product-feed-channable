<?php

declare(strict_types=1);

namespace SilverShop\ProductFeed\Channable;

use SilverShop\CatalogData\CatalogProductData;
use SilverShop\Model\Buyable;
use SilverShop\ProductFeed\Format\AbstractChannelFeed;
use SilverShop\ProductFeed\Format\FeedFormat;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injector;

/**
 * The Channable channel (key {@code channable}): maps the shared {@link CatalogProductData} onto a flat,
 * neutrally-named attribute array, paired with {@link RawXmlFormat}. Registered into the product-feed core's channel
 * registry via config — the core stays Channable-agnostic, and the merchant points Channable's URL import at
 * {@code /feed/channable}.
 *
 * Channable is a feed aggregator: it imports one rich source feed and then remaps/optimises it per output channel
 * (Google, bol.com, Amazon, …) with its own rule engine. So this connector carries NO Channable-specific field logic
 * — its whole value is completeness and flatness. It emits EVERY {@link CatalogProductData} accessor as a flat,
 * lower_snake_case element (no {@code g:} prefix, no nesting, no XML attributes), so Channable's rules have the
 * maximal source to map from.
 *
 * {@code id} is {@link CatalogProductData::feedId()} verbatim, so the feed's id, whatever Channable forwards to each
 * marketplace, and {@code silvershop-suite/conversion-tracking}'s {@code content_ids} all agree by construction.
 */
class ChannableChannelFeed extends AbstractChannelFeed
{
    use Configurable;

    /**
     * How to emit the price: {@code combined} (default) emits {@code price} as {@code "89.95 EUR"} (raw numeric +
     * ISO-4217, the de-facto standard most feed tools expect); {@code split} emits {@code price} as a bare numeric
     * value. A discrete {@code currency} element is always emitted regardless, so {@code split} only changes whether
     * the {@code price} element carries the currency suffix.
     */
    private static string $price_as = 'combined';

    /**
     * Whether to flatten each variant attribute ({@see CatalogProductData::attributes()}) into its own element
     * (keyed by the slugified label, e.g. {@code <color>}, {@code <shoe_width>}). On by default — completeness is
     * the point; turn off for a fixed-columns-only feed.
     */
    private static bool $include_attributes = true;

    public function getChannelKey(): string
    {
        return 'channable';
    }

    public function getTitle(): string
    {
        return _t(self::class . '.Title', 'Channable (complete feed)');
    }

    public function getFormat(): FeedFormat
    {
        return Injector::inst()->get(RawXmlFormat::class);
    }

    public function mapItem(CatalogProductData $data, ?Buyable $buyable = null): array
    {
        $splitPrice = static::config()->get('price_as') === 'split';

        $map = [
            'id' => $data->feedId(),
            'item_group_id' => $data->itemGroupId(),
            'title' => $data->title(),
            'description' => $data->description(),
            'link' => $data->link(),
            'image_link' => $data->imageLink(),
            'additional_image_link' => $data->additionalImageLinks(),
            'availability' => $data->availability()->value,
            'price' => $splitPrice ? $this->numericPrice($data->price()) : $data->formattedPrice(),
            'sale_price' => $splitPrice ? $this->numericPrice($data->salePrice()) : $data->formattedSalePrice(),
            'currency' => $data->currency(),
            'brand' => $data->brand(),
            'gtin' => $data->gtin(),
            'mpn' => $data->mpn(),
            'identifier_exists' => $data->identifierExists() === false ? 'no' : null,
            'condition' => $data->condition()->value,
            'product_type' => $data->productType(),
            'secondary_product_type' => $data->secondaryCategories(),
            'quantity' => $data->quantity(),
            'weight' => $this->measurement($data->weight()),
            'height' => $this->measurement($data->height()),
            'width' => $this->measurement($data->width()),
            'depth' => $this->measurement($data->depth()),
            'last_modified' => $data->lastModified(),
        ];

        if (static::config()->get('include_attributes')) {
            // The fixed columns above win over an attribute whose slug collides with one of them.
            $map += $this->flattenedAttributes($data->attributes());
        }

        return $map;
    }

    /**
     * A bare, locale-independent price string with two decimals (dot decimal, no thousands separators), e.g.
     * {@code "89.95"}, or null. Used only for the {@code split} price mode.
     */
    private function numericPrice(?float $value): ?string
    {
        return $value === null ? null : number_format($value, 2, '.', '');
    }

    /**
     * A bare numeric measurement string (dot decimal) with trailing zeros trimmed, e.g. {@code "1.25"} or
     * {@code "10"}, or null. Preserves the stored precision without emitting a noisy {@code "10.00000"}.
     */
    private function measurement(?float $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return rtrim(rtrim(number_format($value, 5, '.', ''), '0'), '.');
    }

    /**
     * Flatten the variant attributes (label => value) into {@code slug(label) => value} elements. {@code color} /
     * {@code size} surface as named elements when those labels are used; any other label becomes its slug (e.g.
     * {@code "Shoe Width"} → {@code shoe_width}). A slug that would be an invalid XML element name is prefixed with
     * {@code attr_}; an empty slug or value is dropped.
     *
     * @param array<string, string> $attributes
     * @return array<string, string>
     */
    private function flattenedAttributes(array $attributes): array
    {
        $out = [];
        foreach ($attributes as $label => $value) {
            if ((string) $value === '') {
                continue;
            }
            $slug = $this->slug((string) $label);
            if ($slug === '') {
                continue;
            }
            if (preg_match('/^[a-z_]/', $slug) !== 1) {
                $slug = 'attr_' . $slug;
            }
            $out[$slug] = (string) $value;
        }

        return $out;
    }

    private function slug(string $label): string
    {
        $slug = strtolower(trim($label));

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $slug), '_');
    }
}
