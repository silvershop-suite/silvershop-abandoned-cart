<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Fixture;

use SilverShop\Model\OrderItem;
use SilverStripe\Dev\TestOnly;

/**
 * The order-item for {@link CartRecoveryTestProduct}: its buyable relationship points at the TestOnly buyable, so
 * {@link OrderItem::Buyable()} resolves without a real Product.
 *
 * @property int $BuyableTestID
 * @property ?string $Message
 * @method CartRecoveryTestProduct BuyableTest()
 */
class CartRecoveryTestOrderItem extends OrderItem implements TestOnly
{
    private static string $table_name = 'AbandonedCart_TestOrderItem';

    private static array $db = [
        'Message' => 'Varchar(255)',
    ];

    private static array $has_one = [
        'BuyableTest' => CartRecoveryTestProduct::class,
    ];

    private static string $buyable_relationship = 'BuyableTest';

    /**
     * Two with another message are two lines.
     */
    private static array $required_fields = ['Message'];
}
