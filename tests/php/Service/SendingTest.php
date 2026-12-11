<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Service;

use SilverShop\AbandonedCart\Job\ScanAbandonedCartsJob;
use SilverShop\AbandonedCart\Job\SendCartRecoveryJob;
use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\AbandonedCart\Service\CartRecoveryService;
use SilverShop\AbandonedCart\Tests\Support\ShopFixtures;
use SilverShop\Model\Order;
use SilverShop\Page\Product;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Group;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;
use Symbiote\QueuedJobs\Services\QueuedJob;

/**
 * From the cart that was left to the emails: in the queue, from the command line, with the settings as they are
 * shipped, and with a mail server that doesn't work.
 */
class SendingTest extends SapphireTest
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

    public function testTheQueueSendsWithoutARequest(): void
    {
        $order = $this->cart('queue@example.com', $this->product('Mug', 10.0)->createItem(2));

        ScanAbandonedCartsJob::scheduleNext();
        DBDatetime::set_mock_now('2026-12-10 12:31:00');
        $this->runQueue();

        $this->assertSame([], $this->log->errors);
        $this->assertEmailSent('queue@example.com', null, 'You left something in your cart');
        $this->assertStringContainsString('- Mug (2) — $20.00', $this->findEmail('queue@example.com')['PlainContent']);
        $this->assertCount(1, $this->jobs(SendCartRecoveryJob::class, QueuedJob::STATUS_COMPLETE));
        $recovery = $this->recoveryOf($order);
        $this->assertSame(0, (int) $recovery->LastStepSent);
        $this->assertSame('2026-12-10 12:31:00', $recovery->LastSentAt);
    }

    public function testACartGetsThreeEmailsInThreeDays(): void
    {
        $this->cart('three@example.com', $this->product());
        $mailer = $this->watchMail();

        ScanAbandonedCartsJob::scheduleNext();
        $sentAt = [];
        for ($hour = 1; $hour <= 120; $hour++) {
            $this->wait('+1 hour');
            $before = $mailer->tries;
            $this->runQueue();
            if ($mailer->tries > $before) {
                $sentAt[$hour] = $mailer->tries;
            }
        }

        // Left two hours before the start.
        $this->assertSame([1 => 1, 24 => 2, 72 => 3], $sentAt);
        $this->assertSame(CartRecovery::STATUS_COMPLETED, CartRecovery::get()->first()->Status);
    }

    public function testAShopChoosesItsOwnSteps(): void
    {
        $this->assertSame([60, 1440, 4320], CartRecoveryService::create()->steps());

        // The way the config of a project is added.
        Config::modify()->merge(CartRecoveryService::class, 'steps', [180]);
        $this->assertSame([180], CartRecoveryService::create()->steps());
    }

    public function testACartThatIsFoundLateGetsTheEmailsApartToo(): void
    {
        $this->leave($this->cart('late@example.com', $this->product()), 5 * 24 * 60);
        $mailer = $this->watchMail();

        $sentAt = [];
        for ($hour = 0; $hour <= 80; $hour++) {
            $before = $mailer->tries;
            CartRecoveryService::create()->processDueNow();
            if ($mailer->tries > $before) {
                $sentAt[] = $hour;
            }
            $this->wait('+1 hour');
        }

        $this->assertSame([0, 23, 71], $sentAt);
    }

    public function testNothingIsSentThatIsWeeksTooLate(): void
    {
        $recovery = $this->sendFirst($this->cart('weeks@example.com', $this->product()));

        // The queue stood still.
        $this->wait('+40 days');
        $this->clearEmails();
        $this->scan();

        $this->assertNull($this->findEmail('weeks@example.com'));
        $this->assertSame(CartRecovery::STATUS_COMPLETED, $this->again($recovery)->Status);
    }

    public function testNotWhileTheCustomerIsBusyWithTheCart(): void
    {
        $order = $this->cart('busy@example.com', $this->product());
        $recovery = $this->sendFirst($order);
        $this->clearEmails();

        // A day later the customer comes back and changes something.
        $this->wait('+1 day');
        $this->leave($order, 5);
        $this->scan();
        $this->assertNull($this->findEmail('busy@example.com'));

        $this->wait('+1 day');
        $this->scan();
        $this->assertEmailSent('busy@example.com');
        $this->assertSame(1, (int) $this->again($recovery)->LastStepSent);
    }

    public function testNotWhenTheCustomerCameBackBeforeTheQueueGotToIt(): void
    {
        $order = $this->cart('back@example.com', $this->product());
        CartRecoveryService::create()->scanAndEnqueue();
        $this->assertCount(1, $this->jobs(SendCartRecoveryJob::class));

        $this->leave($order, 0);
        $this->runQueue();
        $this->assertNull($this->findEmail('back@example.com'));
        $this->assertTrue($this->recoveryOf($order)->isActive());
    }

    public function testAFailedEmailIsLoggedAndTriedAgain(): void
    {
        $order = $this->cart('retry@example.com', $this->product());

        $mailer = $this->breakMail();
        $result = CartRecoveryService::create()->processDueNow();
        $this->assertSame([0, 1], [$result['sent'], $result['failed']]);

        $recovery = $this->recoveryOf($order);
        $this->assertSame(CartRecovery::STEP_NONE, (int) $recovery->LastStepSent, 'Not sent is not sent.');
        $this->assertNull($recovery->LastSentAt);
        $this->assertSame(1, (int) $recovery->SendAttempts);
        $this->assertSame('2026-12-10 12:15:00', $recovery->SendAfter);
        $this->assertCount(1, $this->log->errors);
        $this->assertStringContainsString(
            "cart recovery #{$recovery->ID} could not be sent: Connection refused",
            $this->log->errors[0]
        );

        // Not at once.
        $this->scan();
        $this->assertSame(1, $mailer->tries);

        $this->repairMail();
        DBDatetime::set_mock_now('2026-12-10 12:15:00');
        $this->scan();
        $this->assertEmailSent('retry@example.com', null, 'You left something in your cart');
        $recovery = $this->again($recovery);
        $this->assertSame(0, (int) $recovery->LastStepSent);
        $this->assertSame(0, (int) $recovery->SendAttempts);
        $this->assertNull($recovery->SendAfter);
    }

    public function testItGivesUpAfterFiveTries(): void
    {
        $order = $this->cart('never@example.com', $this->product());
        $mailer = $this->breakMail();

        $next = [];
        for ($try = 1; $try <= 7; $try++) {
            CartRecoveryService::create()->processDueNow();
            $after = $this->recoveryOf($order)->SendAfter;
            $next[] = $after;
            DBDatetime::set_mock_now($after ?: '2026-12-11 12:00:00');
        }

        $this->assertSame(5, $mailer->tries);
        $this->assertSame([
            '2026-12-10 12:15:00',
            '2026-12-10 13:00:00',
            '2026-12-10 15:15:00',
            '2026-12-10 22:00:00',
            null,
            null,
            null,
        ], $next);
        $this->assertSame(CartRecovery::STATUS_FAILED, $this->recoveryOf($order)->Status);
        $this->assertStringContainsString('given up after 5 tries', end($this->log->errors));
    }

    public function testOneBadAddressDoesNotStopTheOthers(): void
    {
        $mug = $this->product();
        $this->cart('first@example.com', $mug);
        $bad = $this->cart('bad@example.com', $mug);
        $this->cart('last@example.com', $mug);

        $this->breakMail('bad@example.com');
        $this->scan();
        $this->repairMail();

        $this->assertEmailSent('first@example.com');
        $this->assertEmailSent('last@example.com');
        $this->assertSame(CartRecovery::STEP_NONE, (int) $this->recoveryOf($bad)->LastStepSent);
    }

    public function testOneBadProductDoesNotStopTheScan(): void
    {
        $bad = $this->product('Bad');
        $badCart = $this->cart('bad@example.com', $bad);
        $this->cart('good@example.com', $this->product('Good'));

        BrokenPriceExtension::$brokenID = (int) $bad->ID;
        Product::add_extension(BrokenPriceExtension::class);
        try {
            $this->scan();
        } finally {
            Product::remove_extension(BrokenPriceExtension::class);
            BrokenPriceExtension::$brokenID = 0;
        }

        $this->assertEmailSent('good@example.com');
        $this->assertNull($this->findEmail('bad@example.com'));
        $this->assertStringContainsString(
            "Cart #{$badCart->ID} could not be captured: This price is broken",
            implode("\n", $this->log->errors)
        );

        // It is there again when the product is repaired.
        $this->scan();
        $this->assertEmailSent('bad@example.com');
    }

    public function testAMailServerThatIsDownIsNotTriedForEverybody(): void
    {
        Config::modify()->set(CartRecoveryService::class, 'max_per_run', 2);
        $mug = $this->product();
        for ($number = 0; $number < 4; $number++) {
            $this->cart("customer$number@example.com", $mug);
        }

        $mailer = $this->breakMail();
        CartRecoveryService::create()->processDueNow();
        $this->assertSame(2, $mailer->tries);
    }

    public function testAnotherRunDuringSendingLeavesItAlone(): void
    {
        $order = $this->cart('once@example.com', $this->product());

        $mailer = $this->watchMail();
        $mailer->during = function () use ($order): void {
            $this->assertSame(0, CartRecoveryService::create()->processDueNow()['sent']);
            $this->assertFalse(CartRecoveryService::create()->sendStep((int) $this->recoveryOf($order)->ID, 0));
        };
        $this->assertSame(1, CartRecoveryService::create()->processDueNow()['sent']);

        $this->assertSame(1, $mailer->tries);
        $this->assertSame(0, (int) $this->recoveryOf($order)->LastStepSent);
    }

    public function testOfTwoRunsThatSawTheSameCartOnlyOneGetsIt(): void
    {
        $order = $this->cart('race@example.com', $this->product());
        $service = RecoveryProbe::create();
        $service->createMissingRows();
        $seenByOne = $this->recoveryOf($order);
        $seenByTwo = $this->recoveryOf($order);
        $seenByThree = $this->recoveryOf($order);

        $this->assertSame((int) $seenByOne->ID, (int) $service->probeClaim($seenByOne)?->ID);
        $this->assertNull($service->probeClaim($seenByTwo));
        $this->assertSame(1, (int) $this->recoveryOf($order)->SendAttempts);

        // Also when the first one is ready by then.
        $service->probeSent($this->recoveryOf($order), 0);
        $this->assertSame(0, (int) $this->recoveryOf($order)->SendAttempts);
        $this->assertNull($service->probeClaim($seenByThree));
    }

    public function testTwoScansAtTheSameTimeMakeOneRow(): void
    {
        $order = $this->cart('twin@example.com', $this->product());

        OtherScanExtension::$isBusy = false;
        CartRecovery::add_extension(OtherScanExtension::class);
        try {
            CartRecoveryService::create()->createMissingRows();
        } finally {
            CartRecovery::remove_extension(OtherScanExtension::class);
        }

        $this->assertCount(1, CartRecovery::get()->filter('OrderID', $order->ID));
    }

    public function testARunThatDiedGivesItBack(): void
    {
        $order = $this->cart('died@example.com', $this->product());
        $service = RecoveryProbe::create();
        $service->createMissingRows();
        $this->assertNotNull($service->probeClaim($this->recoveryOf($order)));

        DBDatetime::set_mock_now('2026-12-10 12:29:59');
        $this->assertSame(0, CartRecoveryService::create()->processDueNow()['sent']);
        DBDatetime::set_mock_now('2026-12-10 12:30:00');
        $this->assertSame(1, CartRecoveryService::create()->processDueNow()['sent']);
        $this->assertEmailSent('died@example.com');
    }

    public function testARunThatDiedAtTheLastTryIsGivenUp(): void
    {
        Config::modify()->set(CartRecoveryService::class, 'max_send_attempts', 1);
        $order = $this->cart('last@example.com', $this->product());
        $service = RecoveryProbe::create();
        $service->createMissingRows();
        $this->assertNotNull($service->probeClaim($this->recoveryOf($order)));

        DBDatetime::set_mock_now('2026-12-10 12:30:00');
        $this->assertSame(0, CartRecoveryService::create()->processDueNow()['sent']);
        $this->assertSame(CartRecovery::STATUS_FAILED, $this->recoveryOf($order)->Status);
    }

    public function testWhatWasSentIsNotSentAgainWhenSavingGoesWrong(): void
    {
        $order = $this->cart('saving@example.com', $this->product());

        CartRecovery::add_extension(RefuseSentExtension::class);
        try {
            $this->assertSame(1, CartRecoveryService::create()->processDueNow()['sent']);
        } finally {
            CartRecovery::remove_extension(RefuseSentExtension::class);
        }

        $recovery = $this->recoveryOf($order);
        $this->assertSame(0, (int) $recovery->LastStepSent);
        $this->assertSame('2026-12-10 12:00:00', $recovery->LastSentAt);
        $this->assertNull($recovery->SendAfter);
        $this->assertStringContainsString('saving that went wrong', implode("\n", $this->log->errors));
    }

    public function testAnEmailIsAboutTheLiveSite(): void
    {
        $product = $this->product('T-shirt', 10.0);
        // Without a price of its own it has the one of the product.
        $this->cart('draft@example.com', $product, $this->variation($product, ['Size' => 'M'], 0.0));

        // A task in the browser works with drafts.
        $this->onDraft(function () use ($product): void {
            $product->update(['Title' => 'Not public yet', 'BasePrice' => 1])->write();
            CartRecoveryService::create()->processDueNow();
            $this->assertSame(Versioned::DRAFT, Versioned::get_stage());
        });

        $email = $this->findEmail('draft@example.com');
        $this->assertStringContainsString('- T-shirt (1) — $10.00', $email['PlainContent']);
        $this->assertStringContainsString('- T-shirt (Size:M) (1) — $10.00', $email['PlainContent']);
        $this->assertStringNotContainsString('stage=', $email['Content']);
    }

    public function testWhatCanNotBeOrderedIsNotInTheEmail(): void
    {
        $mug = $this->product('Mug', 10.0);
        $gone = $this->product('Gone', 30.0);
        $shirt = $this->product('T-shirt');
        $order = $this->cart(
            'some@example.com',
            $mug,
            $gone,
            $this->variation($shirt, ['Size' => 'M']),
            $closed = $this->product('Closed')
        );
        $this->onDraft(static function () use ($gone, $shirt, $closed): void {
            $gone->doUnpublish();
            $shirt->doUnpublish();
            $closed->update(['AllowPurchase' => false])->write();
            $closed->publishSingle();
        });

        $this->scan();

        $text = $this->findEmail('some@example.com')['PlainContent'];
        $this->assertStringContainsString('- Mug (1) — $10.00', $text);
        $this->assertStringContainsString('Cart total: $10.00', $text);
        $this->assertStringNotContainsString('Gone', $text);
        $this->assertStringNotContainsString('T-shirt', $text);
        $this->assertStringNotContainsString('Closed', $text);
        $this->assertCount(4, $order->Items(), 'Only looking: the cart stays as it is.');
    }

    public function testSoldOutBeforeTheSecondEmail(): void
    {
        $mug = $this->product('Mug');
        $hat = $this->product('Hat');
        $this->setStock($mug, 5);
        $this->setStock($hat, 5);
        $recovery = $this->sendFirst($this->cart('soldout@example.com', $mug, $hat));
        $this->assertStringContainsString('Hat', $this->findEmail('soldout@example.com')['PlainContent']);

        $this->clearEmails();
        $this->setStock($hat, 0);
        $this->wait('+1 day');
        $this->scan();
        $this->assertEmailSent('soldout@example.com', null, 'Still thinking it over? Your cart is waiting');
        $this->assertStringNotContainsString('Hat', $this->findEmail('soldout@example.com')['PlainContent']);
        $this->assertCount(2, $this->again($recovery)->getSnapshot()['Items'], 'It can come back.');
    }

    public function testNothingIsSentWhenAllOfItIsSoldOut(): void
    {
        $mug = $this->product();
        $this->setStock($mug, 0);
        $order = $this->cart('nothing@example.com', $mug);

        $this->scan();
        $this->assertNull($this->findEmail('nothing@example.com'));
        $recovery = $this->recoveryOf($order);
        $this->assertTrue($recovery->isActive());
        $this->assertSame(0, (int) $recovery->SendAttempts, 'Nothing went wrong.');
        $this->assertSame([], $this->log->errors);

        // Back in stock the next day.
        $this->setStock($mug, 5);
        $this->wait('+1 day');
        $this->scan();
        $this->assertEmailSent('nothing@example.com', null, 'You left something in your cart');
    }

    public function testNothingIsSentWhileTheOnlyProductIsOffTheSite(): void
    {
        $mug = $this->product();
        $recovery = $this->sendFirst($this->cart('offline@example.com', $mug));
        $this->clearEmails();

        $this->onDraft(static fn () => $mug->doUnpublish());
        $this->wait('+1 day');
        $this->scan();
        $this->scan();
        $this->assertNull($this->findEmail('offline@example.com'));
        $this->assertTrue($this->again($recovery)->isActive(), 'It can come back.');

        $this->onDraft(static fn () => $mug->publishSingle());
        $this->wait('+1 day');
        $this->scan();
        $this->assertEmailSent('offline@example.com');
    }

    public function testTheLastOneInTheCartItselfIsNotSoldOut(): void
    {
        $mug = $this->product('Mug');
        $this->setStock($mug, 1);
        $this->cart('lastone@example.com', $mug);

        $this->scan();
        $this->assertEmailSent('lastone@example.com');
    }

    public function testThePriceIsTheOneOfToday(): void
    {
        $mug = $this->product('Mug', 10.0);
        $order = $this->cart('price@example.com', $mug->createItem(2));
        $cleaned = $this->cart('cleaned@example.com', $mug->createItem(2));
        $this->scan();
        $this->assertStringContainsString('$20.00', $this->findEmail('price@example.com')['PlainContent']);

        // Core's CartCleanupTask.
        $cleaned->delete();
        $this->changePrice($mug, 12.5);
        $this->clearEmails();
        $this->wait('+1 day');
        $this->scan();

        foreach (['price@example.com', 'cleaned@example.com'] as $address) {
            $text = $this->findEmail($address)['PlainContent'];
            $this->assertStringContainsString('- Mug (2) — $25.00', $text);
            $this->assertStringContainsString('Cart total: $25.00', $text);
        }
        $this->assertSame('2026-12-10 10:00:00', Order::get()->byID($order->ID)->LastEdited, 'Only looking.');
    }

    public function testAProductThatIsGoneAfterTheCartWasCleanedUp(): void
    {
        $mug = $this->product('Mug', 10.0);
        $hat = $this->product('Hat', 5.0);
        $order = $this->cart('both@example.com', $mug, $hat);
        $this->scan();
        $this->clearEmails();

        $order->delete();
        $this->onDraft(static fn () => $hat->doUnpublish());
        $this->wait('+1 day');
        $this->scan();

        $text = $this->findEmail('both@example.com')['PlainContent'];
        $this->assertStringContainsString('Cart total: $10.00', $text);
        $this->assertStringNotContainsString('Hat', $text);
    }

    public function testThePriceIsTheOneOfTheCustomer(): void
    {
        $class = 'SilverShop\Discounts\Model\SpecificPrice';
        if (!class_exists($class)) {
            $this->markTestSkipped('silvershop/discounts is not installed.');
        }
        Product::add_extension('SilverShop\Discounts\Extensions\SpecificPricingExtension');
        $group = Group::create();
        $group->Title = 'Trade';
        $group->write();
        $customer = Member::create();
        $customer->Email = 'trade@example.com';
        $customer->write();
        $customer->Groups()->add($group);
        $mug = $this->product('Mug', 10.0);
        $price = $class::create();
        $price->update(['Price' => 8, 'ProductID' => $mug->ID, 'GroupID' => $group->ID])->write();

        $cart = $this->cart('', $mug);
        $cart->MemberID = $customer->ID;
        $cart->write();
        $this->leave($cart);
        $this->cart('guest@example.com', $mug);
        // Somebody of the shop starts it in the browser, with a customer's account to try things.
        $this->logInAs($customer);
        CartRecoveryService::create()->processDueNow();

        $this->assertStringContainsString('$8.00', $this->findEmail('trade@example.com')['PlainContent']);
        $this->assertStringContainsString('$10.00', $this->findEmail('guest@example.com')['PlainContent']);
    }

    public function testACorrectedAddressGetsTheNextEmail(): void
    {
        $order = $this->cart('typo@exmaple.com', $this->product());
        $this->scan();
        $this->clearEmails();

        $order->Email = 'typo@example.com';
        $order->write();
        $this->leave($order);
        $this->wait('+1 day');
        $this->scan();

        $this->assertEmailSent('typo@example.com');
        $this->assertNull($this->findEmail('typo@exmaple.com'));
    }

    /**
     * What was added since the first email is in the second.
     */
    public function testTheEmailIsAboutTheCartAsItIsNow(): void
    {
        $order = $this->cart('now@example.com', $this->product('Mug'));
        $this->scan();
        $this->clearEmails();

        $hat = $this->product('Hat')->createItem(3);
        $hat->OrderID = $order->ID;
        $hat->write();
        $this->wait('+1 day');
        $this->scan();

        $this->assertStringContainsString('- Hat (3)', $this->findEmail('now@example.com')['PlainContent']);
    }

    private function sendFirst(Order $order): CartRecovery
    {
        $this->scan();
        $recovery = $this->recoveryOf($order);
        $this->assertSame(0, (int) $recovery->LastStepSent);

        return $recovery;
    }
}

/**
 * Shows how a row is claimed.
 */
class RecoveryProbe extends CartRecoveryService implements TestOnly
{
    public function probeClaim(CartRecovery $recovery): ?CartRecovery
    {
        return $this->claim($recovery);
    }

    public function probeSent(CartRecovery $recovery, int $step): void
    {
        $this->markSent($recovery, $step);
    }
}

/**
 * Another scan that looked before the first one saved its row.
 */
class OtherScanExtension extends Extension implements TestOnly
{
    public static bool $isBusy = false;

    public function onBeforeWrite(): void
    {
        if (self::$isBusy) {
            return;
        }
        self::$isBusy = true;
        CartRecoveryService::create()->createMissingRows();
    }
}

class RefuseSentExtension extends Extension implements TestOnly
{
    public function onBeforeWrite(): void
    {
        if ($this->getOwner()->LastSentAt) {
            throw new \LogicException('Refused');
        }
    }
}

class BrokenPriceExtension extends Extension implements TestOnly
{
    public static int $brokenID = 0;

    public function updateSellingPrice(): void
    {
        if ((int) $this->getOwner()->ID === self::$brokenID) {
            throw new \LogicException('This price is broken');
        }
    }
}
