<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Service;

use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\AbandonedCart\Tests\Support\CountingMailer;
use SilverShop\AbandonedCart\Tests\Support\ShopFixtures;
use SilverShop\Model\Order;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;

/**
 * A customer with several carts gets reminders about the newest only: by address, and by account.
 */
class OneSeriesTest extends SapphireTest
{
    use ShopFixtures;

    protected $usesDatabase = true;

    private CountingMailer $mailer;

    private int $counted = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToLog();
        DBDatetime::set_mock_now('2026-12-10 12:00:00');
        $this->mailer = CountingMailer::install();
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    public function testOfTwoCartsOnlyTheNewestGetsEmails(): void
    {
        $older = $this->leave($this->cart('ada@example.com', $this->product('Mug')), 180);
        $newer = $this->cart('ada@example.com', $this->product('Hat'));

        $this->scan();

        $this->assertSame(1, $this->sent());
        $this->assertStringContainsString('Hat', $this->findEmail('ada@example.com')['PlainContent']);
        $this->assertCount(0, CartRecovery::get()->filter('OrderID', $older->ID), 'nothing kept about the older one');
        $this->assertTrue($this->recoveryOf($newer)->isActive());
    }

    public function testANewerCartStopsTheSeriesOfTheOlderOne(): void
    {
        $older = $this->cart('ada@example.com', $this->product('Mug'));
        $this->scan();
        $this->assertSame(1, $this->sent());
        $this->clearEmails();

        $this->wait('+3 hours');
        $newer = $this->cart('ada@example.com', $this->product('Hat'));
        $this->scan();

        $older = $this->recoveryOf($older);
        $this->assertSame(CartRecovery::STATUS_STOPPED, $older->Status);
        $this->assertSame(CartRecovery::STOP_NEWER_CART, $older->StopReason);
        $this->assertStringContainsString('Hat', $this->findEmail('ada@example.com')['PlainContent']);
        $this->assertSame(1, $this->sent());
        $this->assertTrue($this->recoveryOf($newer)->isActive());
    }

    public function testACartTheCustomerIsBusyWithStopsTheOlderSeries(): void
    {
        $older = $this->cart('ada@example.com', $this->product('Mug'));
        $this->scan();
        $this->assertSame(1, $this->sent());
        $this->clearEmails();

        $this->wait('+1 day');
        $this->leave($this->cart('ada@example.com', $this->product('Hat')), 10);
        $this->scan();

        $this->assertSame(0, $this->sent(), 'not about the old cart, and the new one is not left yet');
        $this->assertSame(CartRecovery::STOP_NEWER_CART, $this->recoveryOf($older)->StopReason);
    }

    public function testCountedByAccountToo(): void
    {
        $member = Member::create(['Email' => 'member@example.com']);
        $member->write();
        $older = $this->leave($this->cart('home@example.com', $this->product('Mug')), 180);
        $newer = $this->cart('work@example.com', $this->product('Hat'));
        foreach ([$older, $newer] as $cart) {
            $minutes = $cart->ID === $older->ID ? 180 : 120;
            $cart->MemberID = $member->ID;
            $cart->write();
            $this->leave($cart, $minutes);
        }

        $this->scan();

        $this->assertSame(1, $this->sent());
        $this->assertCount(0, CartRecovery::get()->filter('OrderID', $older->ID));
        $this->assertTrue($this->recoveryOf($newer)->isActive());
    }

    public function testAnEmptyNewerCartDoesNotCount(): void
    {
        $older = $this->cart('ada@example.com', $this->product('Mug'));
        $empty = Order::create(['Email' => 'ada@example.com']);
        $empty->write();

        $this->scan();
        $this->assertEmailSent('ada@example.com');
        $this->assertTrue($this->recoveryOf($older)->isActive());
    }

    public function testANewerCartThatWasCleanedUpStillCounts(): void
    {
        $older = $this->leave($this->cart('ada@example.com', $this->product('Mug')), 300);
        $newer = $this->cart('ada@example.com', $this->product('Hat'));
        $this->scan();
        $this->assertTrue($this->recoveryOf($newer)->isActive());

        // Core's CartCleanupTask, and the older cart edited again an hour ago... but still before the newer one.
        $newer->delete();
        $this->leave($older, 150);
        $this->clearEmails();
        $this->wait('+1 day');
        $this->scan();

        $this->assertCount(0, CartRecovery::get()->filter('OrderID', $older->ID));
        $this->assertStringContainsString('Hat', $this->findEmail('ada@example.com')['PlainContent']);
    }

    public function testDifferentCustomersEachGetTheirOwn(): void
    {
        $this->cart('ada@example.com', $this->product('Mug'));
        $this->cart('grace@example.com', $this->product('Mug'));

        $this->scan();
        $this->assertSame(2, $this->sent());
    }

    /**
     * The emails handed to the mail server since the last time this was asked.
     */
    private function sent(): int
    {
        $count = $this->mailer->count - $this->counted;
        $this->counted = $this->mailer->count;

        return $count;
    }
}
