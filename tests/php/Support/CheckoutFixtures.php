<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Support;

use PHPUnit\Framework\Assert;
use SilverShop\Cart\ShoppingCart;
use SilverShop\Checkout\Step\Address;
use SilverShop\Checkout\Step\ContactDetails;
use SilverShop\Checkout\Step\Membership;
use SilverShop\Checkout\Step\PaymentMethod;
use SilverShop\Checkout\Step\Summary;
use SilverShop\Extension\SteppedCheckoutExtension;
use SilverShop\Model\Order;
use SilverShop\Page\CartPage;
use SilverShop\Page\CheckoutPage;
use SilverShop\Page\CheckoutPageController;
use SilverShop\Page\Product;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Omnipay\GatewayInfo;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\Security\SecurityToken;
use SilverStripe\View\SSViewer;

/**
 * Core's real checkout, one page or in steps, in a browser that has a mug in its cart. Payment is with a gateway on
 * the site itself, so sending the checkout form saves it and leaves the order a cart, waiting to be paid: where a
 * customer can drop out.
 *
 * Use in a FunctionalTest with ShopFixtures.
 */
trait CheckoutFixtures
{
    /**
     * The site's page around the shop's pages.
     */
    public const THEME = 'silvershop-suite/abandoned-cart:/tests/php/theme';

    protected function openShop(): Product
    {
        $this->autoFollowRedirection = false;
        SSViewer::set_themes([self::THEME, '$default']);
        SecurityToken::disable();
        ShoppingCart::singleton()->clear();
        Config::modify()->set(Payment::class, 'allowed_gateways', ['Dummy']);
        Config::modify()->merge(GatewayInfo::class, 'Dummy', ['is_offsite' => false]);

        foreach ([CartPage::class => 'cart', CheckoutPage::class => 'checkout'] as $class => $segment) {
            $page = $class::create(['Title' => ucfirst($segment), 'URLSegment' => $segment]);
            $page->write();
            $page->publishSingle();
        }
        $mug = $this->product('Mug', 10.0, ['URLSegment' => 'mug']);
        $this->get('cart/add/SilverShop-Page-Product/' . $mug->ID);

        return $mug;
    }

    protected function closeShop(): void
    {
        SecurityToken::enable();
        foreach ($this->stepClasses() as $class) {
            CheckoutPageController::remove_extension($class);
        }
        CheckoutPageController::remove_extension(SteppedCheckoutExtension::class);
    }

    /**
     * Core's stepped checkout, without the membership step.
     */
    protected function inSteps(): void
    {
        SteppedCheckoutExtension::setupSteps([
            'contactdetails' => ContactDetails::class,
            'shippingaddress' => Address::class,
            'billingaddress' => Address::class,
            'paymentmethod' => PaymentMethod::class,
            'summary' => Summary::class,
        ]);
        Config::modify()->set(CheckoutPage::class, 'first_step', 'contactdetails');
    }

    /**
     * @return array<int, string>
     */
    private function stepClasses(): array
    {
        return [Membership::class, ContactDetails::class, Address::class, PaymentMethod::class, Summary::class];
    }

    protected function page(string $url = 'checkout'): string
    {
        $response = $this->visit($url);
        Assert::assertSame(200, $response->getStatusCode(), "$url shows");

        return (string) $response->getBody();
    }

    /**
     * Fill in and send the (first) form of a page, as a browser does: only the fields that are on the page.
     *
     * @param array<string, string> $values field name, or the end of a namespaced one => value
     */
    protected function send(string $url, array $values): HTTPResponse
    {
        $body = $this->page($url);
        Assert::assertSame(1, preg_match('/<form[^>]*action="([^"]+)"/', $body, $form));
        preg_match_all('/<(?:input|select|textarea)[^>]*name="([^"]+)"/', $body, $names);
        preg_match('/<(?:button|input)[^>]*name="(action_[^"]+)"/', $body, $button);

        $data = [$button[1] => 1];
        foreach ($names[1] as $name) {
            foreach ($values as $key => $value) {
                if ($name === $key || str_ends_with($name, '_' . $key)) {
                    $data[$name] = $value;
                }
            }
        }

        $this->forgetCart();

        return $this->post(html_entity_decode($form[1]), $data);
    }

    /**
     * A new request: here every request runs in the same PHP process, and the cart object would be remembered.
     */
    protected function visit(string $url): HTTPResponse
    {
        $this->forgetCart();

        return $this->get($url);
    }

    protected function forgetCart(): void
    {
        Injector::inst()->unregisterNamedObject(ShoppingCart::class);
    }

    /**
     * @return array<string, string>
     */
    protected function address(string $component = 'ShippingAddress'): array
    {
        $values = ['Country' => 'NL', 'Address' => 'Damrak 1', 'City' => 'Amsterdam', 'State' => 'NH'];
        $values['Phone'] = '0612345678';
        $fields = [];
        foreach ($values as $name => $value) {
            $fields['SilverShop-Checkout-Component-' . $component . '_' . $name] = $value;
        }

        return $fields;
    }

    /**
     * A delivery and a billing address, for the one-page checkout.
     *
     * @return array<string, string>
     */
    protected function addresses(): array
    {
        return $this->address() + $this->address('BillingAddress');
    }

    /**
     * This browser's cart.
     */
    protected function myCart(): Order
    {
        $id = (int) $this->session()->get(ShoppingCart::config()->get('cartid_session_name'));
        $cart = Order::get()->byID($id);
        Assert::assertInstanceOf(Order::class, $cart, 'the browser has a cart');

        return $cart;
    }
}
