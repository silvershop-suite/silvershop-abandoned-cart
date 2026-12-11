<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Service;

use SilverShop\Model\OrderItem;
use SilverShop\Model\Product\OrderItem as ProductOrderItem;
use SilverShop\Model\Variation\Variation;
use SilverShop\ORM\FieldType\ShopCurrency;

/**
 * What the email says about a line of the cart. Plain text: the templates escape it.
 */
class CartLineText
{
    /**
     * The product, with what was chosen behind it for a variation: "T-shirt (Size:M, Colour:Red)".
     */
    public static function title(OrderItem $item): string
    {
        $buyable = $item->Buyable();
        $title = $item instanceof ProductOrderItem ? $item->getTableTitle() : ($buyable ? $buyable->getTitle() : '');
        $title = trim((string) $title);
        if (!$buyable instanceof Variation) {
            return $title;
        }

        $options = trim((string) $buyable->getTitle());
        // A shop can have put the product in the name of its variations (updateTitle).
        if ($title === '' || str_contains($options, $title)) {
            return $options;
        }

        return $options === '' ? $title : sprintf('%s (%s)', $title, $options);
    }

    /**
     * What else there is to say, in the order it is shown: what is in a bundle (silvershop-suite/product-bundles, or
     * anything else with a SubTitle), what the customer had put on it (silvershop-suite/personalisation).
     *
     * @return list<string>
     */
    public static function details(OrderItem $item): array
    {
        $details = [];
        // Of a variation that is the size and colour, which are in the title already.
        if ($item->hasMethod('SubTitle') && !$item->Buyable() instanceof Variation) {
            $details[] = (string) $item->SubTitle();
        }
        if ($item->hasMethod('PersonalisationSummary')) {
            foreach ($item->PersonalisationSummary() as $entry) {
                $details[] = $entry->Label . ': ' . $entry->Value;
            }
        }

        return array_values(array_filter(
            array_map('trim', $details),
            static fn (string $detail): bool => $detail !== ''
        ));
    }

    /**
     * "3", or "2,375 m²" for a product sold by measure (silvershop-suite/decimal-quantity), in the notation of the
     * shop's prices.
     */
    public static function quantity(OrderItem $item): string
    {
        $decimal = self::decimalQuantity($item);
        if ($decimal === null) {
            return (string) (int) $item->getField('Quantity');
        }
        $number = rtrim(rtrim(number_format($decimal, 4, '.', ''), '0'), '.');
        $unit = $item->hasMethod('DecimalQuantityUnit') ? (string) $item->DecimalQuantityUnit() : '';

        return trim(str_replace('.', self::decimalSign(), $number) . ' ' . $unit);
    }

    /**
     * The quantity of something sold by measure, null for anything that is counted.
     */
    public static function decimalQuantity(OrderItem $item): ?float
    {
        return $item->hasMethod('isDecimalLine') && $item->isDecimalLine()
            ? (float) $item->getField('QuantityDecimal')
            : null;
    }

    /**
     * Taken from a price, because where it comes from differs: core has a setting for it,
     * silvershop-suite/currency-format follows the language.
     */
    private static function decimalSign(): string
    {
        $price = ShopCurrency::create()->setValue(1.5)->Nice();

        return preg_match('/1(\D)5/u', $price, $match)
            ? $match[1]
            : (string) ShopCurrency::config()->get('decimal_delimiter');
    }
}
