<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Service;

use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\AbandonedCart\Service\CartRecoveryService;
use SilverShop\AbandonedCart\Tests\Support\CheckoutFixtures;
use SilverShop\AbandonedCart\Tests\Support\ShopFixtures;
use SilverShop\Cart\ShoppingCart;
use SilverShop\Model\Order;
use SilverShop\Page\Product;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Dev\TestSession;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;

/**
 * The button in the email brings the cart back. A link can be forwarded, or a typo in the address sends it to a
 * stranger: the name, email address, addresses and phone number come back only for the owner. Anyone else gets the
 * products, quantities and choices in a cart of their own.
 */
class PrivacyRestoreTest extends FunctionalTest
{
    use ShopFixtures;
    use CheckoutFixtures;

    protected $usesDatabase = true;

    protected static $disable_themes = false;

    private const CONTACT = ['FirstName' => 'Ada', 'Surname' => 'Lovelace', 'Email' => 'ada@example.com'];

    /**
     * What the customer filled in, and none of it may reach a stranger.
     */
    private const PERSONAL = ['Ada', 'Lovelace', 'ada@example.com', 'Damrak', 'Amsterdam', '0612345678'];

    private Product $mug;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToLog();
        DBDatetime::set_mock_now('2026-12-10 12:00:00');
        $this->mug = $this->openShop();
        // A second mug, so the quantity shows.
        $this->visit('cart/add/SilverShop-Page-Product/' . $this->mug->ID);
    }

    protected function tearDown(): void
    {
        $this->closeShop();
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    public function testAStrangerGetsTheProductsOnly(): void
    {
        $cart = $this->abandonedCheckout();

        $this->otherBrowser();
        $this->openTheLink();
        $theirs = $this->myCart();

        $this->assertNotSame((int) $cart->ID, (int) $theirs->ID, 'a cart of their own');
        $this->assertSame(2, (int) $theirs->Items()->first()->Quantity);
        $this->assertSame((int) $this->mug->ID, (int) $theirs->Items()->first()->ProductID);
        foreach (['Email', 'FirstName', 'Surname', 'Notes'] as $field) {
            $this->assertEmpty($theirs->$field, "no $field");
        }
        $this->assertSame(0, (int) $theirs->MemberID);
        $this->assertSame(0, (int) $theirs->ShippingAddressID);
        $this->assertSame(0, (int) $theirs->BillingAddressID);
        $this->assertNull($theirs->CartReminderConsentAt, 'and not the customer\'s permission either');

        $page = html_entity_decode($this->page());
        foreach (self::PERSONAL as $personal) {
            $this->assertStringNotContainsString($personal, $page);
        }

        // The customer's own cart is as it was.
        $cart = Order::get()->byID($cart->ID);
        $this->assertSame('ada@example.com', $cart->Email);
        $this->assertCount(1, $cart->Items());
    }

    public function testInTheCustomersOwnBrowserTheCartComesBackWhole(): void
    {
        $cart = $this->abandonedCheckout();

        $this->openTheLink();

        $this->assertSame((int) $cart->ID, (int) $this->myCart()->ID);
        $this->assertStringContainsString('Lovelace', $this->page());
    }

    public function testTheMemberItBelongsToGetsItWholeInAnyBrowser(): void
    {
        $member = Member::create(['FirstName' => 'Ada', 'Surname' => 'Lovelace', 'Email' => 'ada@example.com']);
        $member->write();
        $cart = $this->abandonedCheckout($member);

        $this->otherBrowser();
        $this->logInAs($member);
        $this->openTheLink();

        $this->assertSame((int) $cart->ID, (int) $this->myCart()->ID);
    }

    public function testAnotherMemberGetsTheProductsOnly(): void
    {
        $member = Member::create(['Email' => 'ada@example.com']);
        $member->write();
        $cart = $this->abandonedCheckout($member);

        $this->otherBrowser();
        $other = Member::create(['Email' => 'grace@example.com']);
        $other->write();
        $this->logInAs($other);
        $this->openTheLink();

        $theirs = $this->myCart();
        $this->assertNotSame((int) $cart->ID, (int) $theirs->ID);
        $this->assertEmpty($theirs->Email);
        $this->assertNotSame((int) $member->ID, (int) $theirs->MemberID);
    }

    public function testOpenedTwiceInTheOtherBrowserNothingIsDoubled(): void
    {
        $this->abandonedCheckout();

        $this->otherBrowser();
        $this->openTheLink();
        $first = $this->myCart();
        $this->openTheLink();

        $this->assertSame((int) $first->ID, (int) $this->myCart()->ID);
        $this->assertCount(1, $this->myCart()->Items());
        $this->assertSame(2, (int) $this->myCart()->Items()->first()->Quantity);
    }

    public function testTheEmailsStayAboutTheCustomersCart(): void
    {
        $cart = $this->abandonedCheckout();

        // The stranger adds something of their own.
        $this->otherBrowser();
        $this->openTheLink();
        $hat = $this->product('Hat', 5.0, ['URLSegment' => 'hat']);
        $this->visit('cart/add/SilverShop-Page-Product/' . $hat->ID);
        $this->assertCount(2, $this->myCart()->Items());

        $this->clearEmails();
        $this->wait('+1 day');
        $this->scan();
        $text = $this->findEmail('ada@example.com')['PlainContent'];
        $this->assertStringContainsString('- Mug (2)', $text);
        $this->assertStringNotContainsString('Hat', $text);
        $this->assertSame((int) $cart->ID, (int) $this->recoveryOf($cart)->OrderID);
    }

    public function testAnOrderFromTheStrangersCartStillCounts(): void
    {
        $cart = $this->abandonedCheckout();
        $recovery = $this->recoveryOf($cart);

        $this->otherBrowser();
        $this->openTheLink();
        $theirs = $this->myCart();
        $theirs->calculate();
        $theirs->extend('onPlaceOrder');

        $this->assertSame(CartRecovery::STATUS_RECOVERED, $this->again($recovery)->Status);
        $this->assertEqualsWithDelta(20.0, (float) $this->again($recovery)->RecoveredValue, 0.001);
    }

    public function testTheCustomerGoesOnInAnotherBrowserAndOrdersThere(): void
    {
        $cart = $this->abandonedCheckout();
        $recovery = $this->recoveryOf($cart);

        // On the phone: the products, and the details filled in again, with the box.
        $this->otherBrowser();
        $this->openTheLink();
        $this->send('checkout', self::CONTACT + $this->addresses() + ['CartReminder' => '1']);
        $phone = $this->myCart();
        $this->leave($phone);
        $this->wait('+2 hours');
        $this->scan();
        $this->assertSame(CartRecovery::STOP_NEWER_CART, $this->again($recovery)->StopReason, 'one series at a time');

        $phone = Order::get()->byID($phone->ID);
        $phone->calculate();
        $phone->extend('onPlaceOrder');
        $this->assertSame(CartRecovery::STATUS_RECOVERED, $this->again($recovery)->Status, 'it came from the email');
        $this->assertSame(CartRecovery::STATUS_STOPPED, $this->recoveryOf($phone)->Status);
    }

    public function testAStrangerIsNotSentToAnOrderThatWasPlaced(): void
    {
        $cart = $this->abandonedCheckout();
        // Placed without passing core's hook (an order made in the CMS, say): the link still works.
        $cart->setStatus('Unpaid')->write();

        $this->otherBrowser();
        $response = $this->openTheLink();
        $location = (string) $response->getHeader('Location');
        $this->assertStringNotContainsString('order', $location);
        $this->assertStringEndsWith('/cart', rtrim($location, '/'));
    }

    public function testACleanedUpCartBroughtBackInOneBrowserIsNotHandedToAnother(): void
    {
        $cart = $this->abandonedCheckout();
        $cart->delete();

        // Somebody brings it back, and fills in their own name.
        $this->otherBrowser();
        $this->openTheLink();
        $first = $this->myCart();
        $first->update(['FirstName' => 'Grace', 'Email' => 'grace@example.com'])->write();

        $this->otherBrowser();
        $this->openTheLink();
        $second = $this->myCart();
        $this->assertNotSame((int) $first->ID, (int) $second->ID);
        $this->assertEmpty($second->Email);
        $this->assertSame(2, (int) $second->Items()->first()->Quantity);
    }

    public function testWhatTheCustomerAgreedToDoesNotCountForAnotherAddress(): void
    {
        $cart = $this->abandonedCheckout();
        $cart->delete();
        $this->otherBrowser();
        $this->openTheLink();
        // That cart gets another address without the question (an account, a module).
        $this->myCart()->update(['Email' => 'grace@example.com'])->write();
        $this->leave($this->myCart());

        $this->clearEmails();
        $this->wait('+1 day');
        $this->scan();
        $this->assertNull($this->findEmail('grace@example.com'));
        $this->assertNull($this->findEmail('ada@example.com'));
    }

    public function testWhatCountsAsPersonalData(): void
    {
        $service = CartRecoveryService::create();
        $empty = Order::create();
        $empty->write();
        $this->assertFalse($service->holdsPersonalData($empty));

        $personal = ['Email' => 'a@example.com', 'Surname' => 'X', 'ShippingAddressID' => 3, 'MemberID' => 4];
        foreach ($personal as $field => $value) {
            $order = Order::create([$field => $value]);
            $this->assertTrue($service->holdsPersonalData($order), $field);
        }
    }

    /**
     * The customer fills in the one-page checkout with everything and ticks the box, doesn't pay, and gets the first
     * email.
     */
    private function abandonedCheckout(?Member $member = null): Order
    {
        $this->send('checkout', self::CONTACT + $this->addresses() + ['CartReminder' => '1']);
        $cart = $this->myCart();
        if ($member) {
            $cart->MemberID = $member->ID;
            $cart->write();
        }
        $this->assertSame('0612345678', $cart->ShippingAddress()->Phone);
        $this->leave($cart);
        $this->scan();
        $this->assertEmailSent('ada@example.com');

        return Order::get()->byID($cart->ID);
    }

    private function otherBrowser(): void
    {
        // The one before goes first: it takes its controller off the stack when it goes.
        $this->mainSession = null;
        $this->mainSession = new TestSession();
        $this->forgetCart();
    }

    private function openTheLink(): \SilverStripe\Control\HTTPResponse
    {
        $this->assertSame(1, preg_match(
            '~(cart-recovery/resume/\w+)~',
            (string) $this->findEmail('ada@example.com')['PlainContent'],
            $match
        ));
        $response = $this->visit($match[1]);
        $this->assertContains($response->getStatusCode(), [301, 302]);

        return $response;
    }
}
