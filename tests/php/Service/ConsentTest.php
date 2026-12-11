<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Service;

use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\AbandonedCart\Service\CartRecoveryService;
use SilverShop\AbandonedCart\Tests\Support\ShopFixtures;
use SilverShop\Model\Order;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * By default only an address that agreed gets the reminders: with the tick box, or a newsletter opt-in. What it agreed
 * to is kept, also when the cart is gone, and the unsubscribe link takes it back. Carts and rows from before the
 * update, without an answer, get nothing.
 */
class ConsentTest extends FunctionalTest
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

    public function testTheDefaultAsksForPermission(): void
    {
        $service = CartRecoveryService::create();
        $this->assertTrue($service->requiresConsent());
        $this->assertTrue($service->asksAtCheckout());
        $this->assertSame('require_consent', CartRecoveryService::config()->get('consent_mode'));
    }

    public function testACartWithoutAnAnswerGetsNothing(): void
    {
        $cart = $this->tick($this->cart('none@example.com', $this->product()), false);
        $this->leave($cart);

        $this->scan();
        $this->assertNull($this->findEmail('none@example.com'));
        $this->assertCount(0, CartRecovery::get(), 'nothing is kept about it');
    }

    public function testCartsFromBeforeTheUpdateGetNothing(): void
    {
        $cart = $this->cart('before@example.com', $this->product());
        $this->clearAnswer($cart);

        $this->scan();
        $this->assertNull($this->findEmail('before@example.com'));
    }

    public function testASeriesFromBeforeTheUpdateStops(): void
    {
        // Captured by 1.0 and emailed once, without anything about permission.
        $cart = $this->cart('series@example.com', $this->product());
        Config::modify()->set(CartRecoveryService::class, 'consent_mode', 'legitimate_interest');
        $this->scan();
        DB::query(
            'UPDATE "SilverShop_CartRecovery" SET "ConsentSource" = NULL, "ConsentAt" = NULL, "ConsentText" = NULL'
        );
        $this->clearAnswer($cart);
        Config::modify()->set(CartRecoveryService::class, 'consent_mode', 'require_consent');
        $this->clearEmails();

        $this->wait('+1 day');
        $this->scan();

        $this->assertNull($this->findEmail('series@example.com'));
        $recovery = $this->recoveryOf($cart);
        $this->assertSame(CartRecovery::STATUS_STOPPED, $recovery->Status);
        $this->assertSame(CartRecovery::STOP_NO_CONSENT, $recovery->StopReason);
        $this->assertEmpty($recovery->Token, 'the link goes too');
    }

    public function testWhatWasAgreedToStaysWhenTheCartIsCleanedUp(): void
    {
        $cart = $this->cart('proof@example.com', $this->product());
        $this->scan();
        $cart->delete();
        $this->clearEmails();

        $this->wait('+1 day');
        $this->scan();

        $this->assertEmailSent('proof@example.com');
        $recovery = CartRecovery::get()->filter('Email', 'proof@example.com')->first();
        $this->assertSame(CartRecoveryService::CONSENT_CHECKOUT, $recovery->ConsentSource);
        $this->assertSame('2026-12-10 12:00:00', $recovery->ConsentAt);
        $this->assertStringStartsWith("Send me a reminder if I don't complete the order", $recovery->ConsentText);
    }

    public function testTheUnsubscribeLinkTakesItBack(): void
    {
        $cart = $this->cart('back@example.com', $this->product());
        $this->scan();
        $this->wait('+1 hour');

        $this->assertSame(1, preg_match(
            '~\nUnsubscribe: \S+/(cart-recovery/unsubscribe/\w+)~',
            (string) $this->findEmail('back@example.com')['PlainContent'],
            $match
        ));
        $this->get($match[1]);

        $recovery = $this->recoveryOf($cart);
        $this->assertSame('2026-12-10 13:00:00', $recovery->ConsentWithdrawnAt);
        $this->assertSame('2026-12-10 12:00:00', $recovery->ConsentAt, 'what was agreed to stays, to show');
        $cart = Order::get()->byID($cart->ID);
        $this->assertNull($cart->CartReminderConsentAt, 'the box is no longer ticked');
        $this->assertSame('2026-12-10 10:00:00', $cart->LastEdited, 'the cart itself is not changed');
    }

    public function testWhatWasAgreedToIsKeptForFiveYearsWithoutTheCart(): void
    {
        $cart = $this->cart('kept@example.com', $this->product());
        $this->scan();
        $recovery = $this->recoveryOf($cart);
        $cart->delete();
        for ($day = 0; $day < 5; $day++) {
            $this->wait('+1 day');
            $this->scan();
        }
        $this->assertSame(CartRecovery::STATUS_COMPLETED, $this->again($recovery)->Status);

        $this->wait('+31 days');
        $this->scan();
        $kept = $this->again($recovery);
        $this->assertNotNull($kept, 'what was agreed to stays');
        $this->assertNull($kept->CartData);
        $this->assertSame(0, (int) $kept->OrderID);
        $this->assertEmpty($kept->Token, 'without the cart the link goes');
        $this->assertSame('kept@example.com', $kept->Email);
        $this->assertSame('2026-12-10 12:00:00', $kept->ConsentAt);
        $this->assertNotEmpty($kept->ConsentText);

        $this->wait('+5 years');
        $this->scan();
        $this->assertNull(CartRecovery::get()->byID($recovery->ID));
    }

    public function testWithoutAnythingAgreedToTheRowGoesAfterAMonth(): void
    {
        Config::modify()->set(CartRecoveryService::class, 'consent_mode', 'legitimate_interest');
        $cart = $this->cart('month@example.com', $this->product());
        $this->scan();
        $recovery = $this->recoveryOf($cart);
        $cart->delete();
        for ($day = 0; $day < 5; $day++) {
            $this->wait('+1 day');
            $this->scan();
        }

        $this->wait('+31 days');
        $this->scan();
        $this->assertNull(CartRecovery::get()->byID($recovery->ID));
    }

    public function testTheOldBehaviourStaysAvailable(): void
    {
        Config::modify()->set(CartRecoveryService::class, 'consent_mode', 'legitimate_interest');
        $cart = $this->tick($this->cart('old@example.com', $this->product()), false);
        $this->leave($cart);

        $this->scan();
        $this->assertEmailSent('old@example.com');
        $this->assertStringContainsString(
            'You received this because you left items in your cart at our store.',
            $this->findEmail('old@example.com')['PlainContent']
        );
        $this->assertSame(CartRecoveryService::CONSENT_LEGITIMATE_INTEREST, $this->recoveryOf($cart)->ConsentSource);
        $this->assertTrue(CartRecoveryService::create()->consentAllows('old@example.com'));
    }

    public function testANewsletterOptInCounts(): void
    {
        $this->subscribe('news@example.com', 'Subscribed');
        $cart = $this->tick($this->cart('news@example.com', $this->product()), false);
        $this->leave($cart);

        $this->scan();
        $this->assertEmailSent('news@example.com');
        $this->assertStringContainsString(
            'You get this because you signed up for our emails.',
            $this->findEmail('news@example.com')['PlainContent']
        );
        $recovery = $this->recoveryOf($cart);
        $this->assertSame(CartRecoveryService::CONSENT_NEWSLETTER, $recovery->ConsentSource);
        $this->assertSame('2026-12-01 09:00:00', $recovery->ConsentAt);
        $this->assertTrue(CartRecoveryService::create()->consentAllows('news@example.com'));
    }

    public function testANewsletterOptInDoesNotCountWhenTheShopSaysSo(): void
    {
        Config::modify()->set(CartRecoveryService::class, 'newsletter_consent', false);
        $this->subscribe('news@example.com', 'Subscribed');
        $this->leave($this->tick($this->cart('news@example.com', $this->product()), false));

        $this->scan();
        $this->assertNull($this->findEmail('news@example.com'));
    }

    public function testANewsletterSignUpThatIsNotConfirmedIsNoPermission(): void
    {
        $this->subscribe('pending@example.com', 'Pending');
        $this->leave($this->tick($this->cart('pending@example.com', $this->product()), false));

        $this->scan();
        $this->assertNull($this->findEmail('pending@example.com'));
    }

    public function testWithoutTheNewsletterModuleOnlyTheBoxCounts(): void
    {
        if (class_exists('SilverShop\Newsletter\Service\NewsletterConsent')) {
            $this->markTestSkipped('silvershop-suite/newsletter is installed.');
        }
        $this->cart('box@example.com', $this->product());
        $this->leave($this->tick($this->cart('nobox@example.com', $this->product()), false));

        $this->scan();
        $this->assertEmailSent('box@example.com');
        $this->assertNull($this->findEmail('nobox@example.com'));
        $this->assertFalse(CartRecoveryService::create()->newsletterOptedOut('box@example.com'));
    }

    private function clearAnswer(Order $order): void
    {
        DB::prepared_query(
            'UPDATE "SilverShop_Order" SET "CartReminderAnsweredAt" = NULL, "CartReminderConsentAt" = NULL,'
            . ' "CartReminderConsentText" = NULL WHERE "ID" = ?',
            [$order->ID]
        );
    }

    private function subscribe(string $email, string $status): void
    {
        $class = 'SilverShop\Newsletter\Model\NewsletterSubscription';
        if (!class_exists($class)) {
            $this->markTestSkipped('silvershop-suite/newsletter is not installed.');
        }
        $class::create([
            'Email' => $email,
            'Status' => $status,
            'Consent' => $status === 'Subscribed',
            'ConsentAt' => $status === 'Subscribed' ? '2026-12-01 09:00:00' : null,
            'Locale' => 'en_US',
        ])->write();
    }
}
