<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Service;

use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\AbandonedCart\Service\CartRecoveryService;
use SilverShop\AbandonedCart\Tests\Fixture\CartRecoveryTestOrderItem;
use SilverShop\AbandonedCart\Tests\Fixture\CartRecoveryTestProduct;
use SilverShop\AbandonedCart\Tests\Support\ShopFixtures;
use SilverShop\Cart\ShoppingCart;
use SilverShop\Model\Order;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * The button in the email: until when it works, and what comes back when the cart itself has been cleaned up.
 */
class RestoreTest extends FunctionalTest
{
    use ShopFixtures;

    protected $usesDatabase = true;

    protected $autoFollowRedirection = false;

    protected static $extra_dataobjects = [
        CartRecoveryTestProduct::class,
        CartRecoveryTestOrderItem::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToLog();
        ShoppingCart::singleton()->clear();
        DBDatetime::set_mock_now('2026-12-10 12:00:00');
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    public function testTheLinkInTheLastEmailWorksForWeeks(): void
    {
        $order = $this->cart('last@example.com', $this->product());
        for ($day = 0; $day < 5; $day++) {
            $this->scan();
            $this->wait('+1 day');
        }
        $recovery = $this->recoveryOf($order);
        $this->assertSame(CartRecovery::STATUS_COMPLETED, $recovery->Status);

        $this->wait('+10 days');
        // In another browser: the products, in a cart of its own (see PrivacyRestoreTest).
        $this->assertCount(1, Order::get()->byID($this->openLinkIn('last@example.com'))->Items());

        // And what comes out of it counts.
        $order->extend('onPlaceOrder');
        $this->assertSame(CartRecovery::STATUS_RECOVERED, $this->again($recovery)->Status);
    }

    public function testAnOrderWithoutTheLinkDoesNotCount(): void
    {
        $order = $this->cart('direct@example.com', $this->product());
        for ($day = 0; $day < 5; $day++) {
            $this->scan();
            $this->wait('+1 day');
        }

        $order->extend('onPlaceOrder');
        $this->assertSame(CartRecovery::STATUS_STOPPED, $this->recoveryOf($order)->Status);
    }

    public function testOpeningTheLinkTwiceDoesNotDoubleACleanedUpCart(): void
    {
        $cart = $this->rebuiltCart('twice@example.com', $this->product()->createItem(2));
        // A new visit gets a cart of its own (PrivacyRestoreTest), with the same.
        $again = Order::get()->byID($this->openLinkIn('twice@example.com'));

        foreach ([$cart, $again] as $each) {
            $this->assertCount(1, $each->Items());
            $this->assertSame(2, (int) $each->Items()->first()->Quantity);
        }
    }

    public function testTheEmailsStopWhenACleanedUpCartIsOrderedAfterAll(): void
    {
        $cart = $this->rebuiltCart('ordered@example.com', $this->product());
        $recovery = $this->recoveryOf($cart);

        $cart->calculate();
        $cart->extend('onPlaceOrder');
        $cart->Email = 'ordered@example.com';
        $cart->setStatus('Unpaid')->write();
        $this->assertSame(CartRecovery::STATUS_RECOVERED, $this->again($recovery)->Status);
        $this->assertEqualsWithDelta(10.0, (float) $this->again($recovery)->RecoveredValue, 0.001);

        $this->clearEmails();
        for ($day = 0; $day < 5; $day++) {
            $this->wait('+1 day');
            $this->scan();
        }
        $this->assertNull($this->findEmail('ordered@example.com'));
    }

    public function testOneSeriesOfEmailsWhenItComesInACartThatHadItsOwn(): void
    {
        $mug = $this->product('Mug');
        $first = $this->cart('two@example.com', $mug);
        $this->scan();
        $link = $this->linkIn('two@example.com');
        $first->delete();
        $this->clearEmails();
        $second = $this->cart('two@example.com', $this->product('Hat'));
        $this->scan();
        $visitorCart = Order::get()->byID($this->openLinkIn('two@example.com'));

        // The series of the older cart stopped when the newer one got its own (OneSeriesTest): its link adds nothing.
        $this->get($link);
        $this->assertCount(1, $visitorCart->Items());
        $active = CartRecovery::get()->filter(['OrderID' => $second->ID, 'Status' => CartRecovery::STATUS_ACTIVE]);
        $this->assertCount(1, $active);

        $second->extend('onPlaceOrder');
        $this->assertCount(1, CartRecovery::get()->filter('Status', CartRecovery::STATUS_RECOVERED));
        $this->assertCount(1, CartRecovery::get()->filter('Status', CartRecovery::STATUS_STOPPED));
    }

    public function testAnEngravingComesBack(): void
    {
        if (!class_exists('SilverShop\Personalisation\Service\PersonalisationService')) {
            $this->markTestSkipped('silvershop-suite/personalisation is not installed.');
        }
        $ring = $this->product('Ring');
        $json = '[{"key":"a","label":"Text","type":"Text","value":"Zoë\'s ring"}]';
        $cart = $this->rebuiltCart(
            'ring@example.com',
            $ring->createItem(1, ['PersonalisationHash' => md5('a'), 'PersonalisationData' => $json]),
            $ring->createItem(2)
        );

        $this->assertCount(2, $cart->Items());
        $engraved = $cart->Items()->filter('PersonalisationHash', md5('a'))->first();
        $this->assertSame($json, $engraved->PersonalisationData);
        $this->assertSame(1, (int) $engraved->Quantity);
        $this->assertSame(2, (int) $cart->Items()->filter('PersonalisationHash', null)->first()->Quantity);
    }

    public function testTheChoicesInABundleComeBack(): void
    {
        [$bundle, $choice] = $this->bundle();
        $cart = $this->rebuiltCart('bundle@example.com', $bundle->createItem(1, ['SelectedItemIDs' => $choice->ID]));

        $line = $cart->Items()->first();
        $this->assertSame((string) $choice->ID, (string) $line->SelectedItemIDs);
        $this->assertEqualsWithDelta(18.0, (float) $line->UnitPrice(), 0.001);
    }

    public function testAMeasureComesBack(): void
    {
        $cart = $this->rebuiltCart('measure@example.com', $this->carpetLine(2.375));

        $this->assertEqualsWithDelta(2.375, (float) $cart->Items()->first()->QuantityDecimal, 0.0001);
        $this->assertEqualsWithDelta(95.0, (float) $cart->Items()->first()->Total(), 0.001);
    }

    /**
     * What tells lines apart can be something the customer typed, and the cart puts it in a query as it is.
     */
    public function testTypedTextComesBackAsItWasAndIsNoSql(): void
    {
        $product = CartRecoveryTestProduct::create();
        $product->update(['Title' => 'Card', 'Price' => 3])->write();
        $text = 'Love, O\'Brien\' OR 1=1 -- "\\';
        $cart = $this->rebuiltCart('typed@example.com', $product->createItem(1, ['Message' => $text]));

        $this->assertCount(1, $cart->Items());
        $this->assertSame($text, $cart->Items()->first()->Message);
    }

    /**
     * The first email about a cart, the cart cleaned up by core's task, and then the button.
     */
    private function rebuiltCart(string $email, mixed ...$items): Order
    {
        $order = $this->cart($email, ...$items);
        $this->scan();
        $this->assertSame([], $this->log->errors);
        $order->delete();

        $id = $this->openLinkIn($email);
        $this->assertNotSame((int) $order->ID, $id);

        return Order::get()->byID($id);
    }

    /**
     * The number of the cart that the visitor has then.
     */
    private function openLinkIn(string $email): int
    {
        $response = $this->get($this->linkIn($email));
        $this->assertContains($response->getStatusCode(), [301, 302]);

        return (int) $this->session()->get(ShoppingCart::config()->get('cartid_session_name'));
    }

    private function linkIn(string $email): string
    {
        $this->assertSame(1, preg_match(
            '~(cart-recovery/resume/\w+)~',
            (string) $this->findEmail($email)['PlainContent'],
            $match
        ));
        // A new visit: nothing is remembered from the one before.
        ShoppingCart::singleton()->clear(false);

        return $match[1];
    }
}
