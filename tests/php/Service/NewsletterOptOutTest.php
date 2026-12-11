<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Service;

use PHPUnit\Framework\Attributes\TestWith;
use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\AbandonedCart\Service\CartRecoveryService;
use SilverShop\AbandonedCart\Tests\Support\ShopFixtures;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * An address that left the newsletter, or that the shop's email service gave up on, gets no reminders: in every
 * consent_mode, also with the box ticked.
 */
class NewsletterOptOutTest extends SapphireTest
{
    use ShopFixtures;

    protected $usesDatabase = true;

    private const SUBSCRIPTION = 'SilverShop\Newsletter\Model\NewsletterSubscription';

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(self::SUBSCRIPTION)) {
            $this->markTestSkipped('silvershop-suite/newsletter is not installed.');
        }
        $this->listenToLog();
        DBDatetime::set_mock_now('2026-12-10 12:00:00');
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    #[TestWith(['require_consent', 'Unsubscribed'])]
    #[TestWith(['require_consent', 'Bounced'])]
    #[TestWith(['require_consent', 'Cleaned'])]
    #[TestWith(['legitimate_interest', 'Unsubscribed'])]
    #[TestWith(['legitimate_interest', 'Cleaned'])]
    public function testNoRemindersForAnAddressThatLeft(string $mode, string $status): void
    {
        Config::modify()->set(CartRecoveryService::class, 'consent_mode', $mode);
        $this->newsletter('left@example.com', $status);
        $this->cart('left@example.com', $this->product());

        $this->scan();
        $this->assertNull($this->findEmail('left@example.com'));
        $this->assertCount(0, CartRecovery::get());
        $this->assertTrue(CartRecoveryService::create()->newsletterOptedOut('Left@Example.com'));
        $this->assertFalse(CartRecoveryService::create()->consentAllows('left@example.com'));
    }

    public function testLeavingTheNewsletterStopsASeries(): void
    {
        $cart = $this->cart('series@example.com', $this->product());
        $this->scan();
        $this->assertEmailSent('series@example.com');
        $this->clearEmails();

        $this->newsletter('series@example.com', 'Unsubscribed');
        $this->wait('+1 day');
        $this->scan();

        $this->assertNull($this->findEmail('series@example.com'));
        $recovery = $this->recoveryOf($cart);
        $this->assertSame(CartRecovery::STATUS_STOPPED, $recovery->Status);
        $this->assertSame(CartRecovery::STOP_NEWSLETTER_OPT_OUT, $recovery->StopReason);
    }

    public function testStillSubscribedInAnotherLanguageIsNoOptOut(): void
    {
        $this->newsletter('both@example.com', 'Unsubscribed', 'en_US');
        $this->newsletter('both@example.com', 'Subscribed', 'nl_NL');
        $this->cart('both@example.com', $this->product());

        $this->scan();
        $this->assertEmailSent('both@example.com');
        $this->assertFalse(CartRecoveryService::create()->newsletterOptedOut('both@example.com'));
    }

    public function testAnAddressThatNeverSubscribedIsNoOptOut(): void
    {
        $this->newsletter('other@example.com', 'Unsubscribed');
        $this->cart('never@example.com', $this->product());

        $this->scan();
        $this->assertEmailSent('never@example.com');
    }

    private function newsletter(string $email, string $status, string $locale = 'en_US'): void
    {
        $class = self::SUBSCRIPTION;
        $class::create([
            'Email' => $email,
            'Status' => $status,
            'Consent' => $status === 'Subscribed',
            'ConsentAt' => '2026-11-01 09:00:00',
            'Locale' => $locale,
        ])->write();
    }
}
