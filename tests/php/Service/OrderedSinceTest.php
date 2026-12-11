<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Service;

use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\AbandonedCart\Tests\Support\ShopFixtures;
use SilverShop\Model\Order;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;

/**
 * A customer who ordered after leaving the cart, with another cart or as a guest, gets no more reminders about it.
 * That doesn't count as recovered.
 */
class OrderedSinceTest extends SapphireTest
{
    use ShopFixtures;

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToLog();
        DBDatetime::set_mock_now('2026-12-10 12:00:00');
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    public function testOrderedWithAnotherCartTheEmailsStop(): void
    {
        $cart = $this->cart('ada@example.com', $this->product());
        $this->scan();
        $recovery = $this->recoveryOf($cart);
        $this->clearEmails();

        // As a guest, the address typed differently.
        $this->placed('Ada@Example.com');
        $this->wait('+1 day');
        $this->scan();

        $this->assertNull($this->findEmail('ada@example.com'));
        $recovery = $this->again($recovery);
        $this->assertSame(CartRecovery::STATUS_STOPPED, $recovery->Status);
        $this->assertSame(CartRecovery::STOP_ORDERED, $recovery->StopReason);
        $this->assertSame(0.0, (float) $recovery->RecoveredValue, 'not recovered');
    }

    public function testOrderedAsTheSameMemberWithAnotherAddress(): void
    {
        $member = Member::create(['Email' => 'member@example.com']);
        $member->write();
        $cart = $this->cart('', $this->product());
        $cart->MemberID = $member->ID;
        $cart->write();
        $this->leave($cart);
        $this->scan();
        $this->assertEmailSent('member@example.com');
        $this->clearEmails();

        $this->placed('work@example.com', (int) $member->ID);
        $this->wait('+1 day');
        $this->scan();

        $this->assertNull($this->findEmail('member@example.com'));
        $this->assertSame(CartRecovery::STOP_ORDERED, $this->recoveryOf($cart)->StopReason);
    }

    public function testAnOrderFromBeforeTheCartWasChangedDoesNotCount(): void
    {
        $this->placed('ada@example.com');
        $this->wait('+30 minutes');
        $cart = $this->cart('ada@example.com', $this->product());
        $this->leave($cart, 0);

        $this->wait('+2 hours');
        $this->scan();
        $this->assertEmailSent('ada@example.com');
    }

    public function testACartWhoseCustomerOrderedSinceIsNotKept(): void
    {
        $cart = $this->cart('ada@example.com', $this->product());
        $this->placed('ada@example.com');

        $this->scan();
        $this->assertNull($this->findEmail('ada@example.com'));
        $this->assertCount(0, CartRecovery::get()->filter('OrderID', $cart->ID));
    }

    public function testSomebodyElsesOrderDoesNotCount(): void
    {
        $cart = $this->cart('ada@example.com', $this->product());
        $this->placed('grace@example.com');

        $this->scan();
        $this->assertEmailSent('ada@example.com');
        $this->assertTrue($this->recoveryOf($cart)->isActive());
    }

    /**
     * An order placed now, by a guest or a member.
     */
    private function placed(string $email, int $memberID = 0): Order
    {
        $order = Order::create(['Email' => $email, 'MemberID' => $memberID]);
        $order->write();
        $order->update(['Status' => 'Unpaid', 'Placed' => DBDatetime::now()->getValue()])->write();

        return $order;
    }
}
