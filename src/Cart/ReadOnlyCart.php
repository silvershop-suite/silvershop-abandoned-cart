<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Cart;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Model\Order;

/**
 * Stands in for the shopping cart while a customer's cart is read for an email, so that modules see it as the current
 * one: silvershop/stock takes what is in all other carts off the stock, and without this the last one, in this cart,
 * would look sold out. It only looks: the real one deletes lines that can't be ordered and saves new totals.
 */
class ReadOnlyCart extends ShoppingCart
{
    public function __construct(private readonly ?Order $cart = null)
    {
    }

    public function current(): ?Order
    {
        return $this->cart;
    }
}
