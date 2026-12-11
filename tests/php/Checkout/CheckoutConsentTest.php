<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Checkout;

use SilverShop\AbandonedCart\Checkout\CartReminderCheckoutComponent;
use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\AbandonedCart\Service\CartRecoveryService;
use SilverShop\AbandonedCart\Tests\Support\CheckoutFixtures;
use SilverShop\AbandonedCart\Tests\Support\ShopFixtures;
use SilverShop\Checkout\Step\ContactDetails;
use SilverShop\Model\Address;
use SilverShop\Model\Order;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;
use SilverStripe\View\SSViewer;

/**
 * The tick box for the reminders, in core's real checkout: one page, in steps, and on the summary for a member who
 * skips the contact details. Unticked until the customer ticks it, under the email address, and kept with the time and
 * the text that was shown.
 */
class CheckoutConsentTest extends FunctionalTest
{
    use ShopFixtures;
    use CheckoutFixtures;

    protected $usesDatabase = true;

    protected static $disable_themes = false;

    private const CONTACT = ['FirstName' => 'Ada', 'Surname' => 'Lovelace', 'Email' => 'ada@example.com'];

    private const BOX = '/<input[^>]*name="([^"]*CartReminder)"[^>]*>/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->listenToLog();
        DBDatetime::set_mock_now('2026-12-10 12:00:00');
        $this->openShop();
    }

    protected function tearDown(): void
    {
        $this->closeShop();
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    public function testOnePageAsksUnderTheEmailAddressUnticked(): void
    {
        $body = $this->page();

        $this->assertSame(1, preg_match(self::BOX, $body, $box));
        $this->assertStringNotContainsString('checked', $box[0], 'unticked until the customer ticks it');
        $text = html_entity_decode($body);
        $this->assertStringContainsString("Send me a reminder if I don't complete the order", $text);
        $this->assertStringContainsString('At most 3 emails, each with a link to unsubscribe.', $body);
        $email = strpos($body, 'name="SilverShop-Checkout-Component-CustomerDetails_Email"');
        $address = strpos($body, 'name="SilverShop-Checkout-Component-ShippingAddress_');
        $at = strpos($body, $box[0]);
        $this->assertTrue($email < $at && $at < $address, 'under the email address');

        // The line under the box is read with it.
        $this->assertSame(1, preg_match('/aria-describedby="([^"]+)"/', $box[0], $hint));
        $this->assertMatchesRegularExpression('/<span id="' . preg_quote($hint[1], '/') . '">At most 3 emails/', $body);
    }

    public function testOnePageTickedIsKeptWithTheTimeAndTheText(): void
    {
        $response = $this->send('checkout', self::CONTACT + $this->addresses() + ['CartReminder' => '1']);
        $this->assertSame(302, $response->getStatusCode());

        $cart = $this->myCart();
        $this->assertTrue($cart->IsCart(), 'saved, and waiting to be paid');
        $this->assertSame('2026-12-10 12:00:00', $cart->CartReminderConsentAt);
        $this->assertSame(
            "Send me a reminder if I don't complete the order (At most 3 emails, each with a link to unsubscribe.)",
            $cart->CartReminderConsentText
        );

        $this->leave($cart);
        $this->scan();
        $this->assertEmailSent('ada@example.com', null, 'You left something in your cart');
        $this->assertStringContainsString(
            'You get this because you asked for a reminder when ordering.',
            $this->findEmail('ada@example.com')['PlainContent']
        );
        $recovery = $this->recoveryOf($cart);
        $this->assertSame(CartRecoveryService::CONSENT_CHECKOUT, $recovery->ConsentSource);
        $this->assertSame('2026-12-10 12:00:00', $recovery->ConsentAt);
        $this->assertSame($cart->CartReminderConsentText, $recovery->ConsentText);
    }

    public function testOnePageUntickedMeansNoEmailsAndNothingKept(): void
    {
        $this->send('checkout', self::CONTACT + $this->addresses());

        $cart = $this->myCart();
        $this->assertSame('2026-12-10 12:00:00', $cart->CartReminderAnsweredAt);
        $this->assertNull($cart->CartReminderConsentAt);

        $this->leave($cart);
        $this->scan();
        $this->assertNull($this->findEmail('ada@example.com'));
        $this->assertCount(0, CartRecovery::get(), 'nothing is kept about it');
    }

    public function testStepsAskOnTheContactDetailsUnderTheEmailAddress(): void
    {
        $this->inSteps();
        $body = $this->page('checkout/contactdetails');

        $this->assertSame(1, preg_match(self::BOX, $body, $box));
        $this->assertStringNotContainsString('checked', $box[0]);
        $this->assertLessThan(strpos($body, $box[0]), strpos($body, 'CustomerDetails_Email"'));
        $this->assertStringContainsString('aria-describedby', $box[0]);

        $this->send('checkout/contactdetails', self::CONTACT + ['CartReminder' => '1']);
        $cart = $this->myCart();
        $this->assertSame('2026-12-10 12:00:00', $cart->CartReminderConsentAt);
        $this->assertSame('ada@example.com', $cart->Email);

        // Back to the step: it is still ticked.
        $this->assertSame(1, preg_match(self::BOX, $this->page('checkout/contactdetails'), $box));
        $this->assertStringContainsString('checked', $box[0]);
    }

    public function testUntickedLaterTheEmailsStop(): void
    {
        $this->inSteps();
        $this->send('checkout/contactdetails', self::CONTACT + ['CartReminder' => '1']);
        $this->leave($this->myCart());
        $this->scan();
        $recovery = $this->recoveryOf($this->myCart());
        $this->clearEmails();

        $this->wait('+2 hours');
        $this->send('checkout/contactdetails', self::CONTACT);
        $this->assertNull($this->myCart()->CartReminderConsentAt, 'taken back');
        $this->leave($this->myCart(), 2000);
        $this->scan();

        $this->assertNull($this->findEmail('ada@example.com'));
        $this->assertSame(CartRecovery::STATUS_STOPPED, $this->again($recovery)->Status);
        $this->assertSame(CartRecovery::STOP_NO_CONSENT, $this->again($recovery)->StopReason);
    }

    public function testAMemberWhoSkipsTheContactDetailsIsAskedOnTheSummary(): void
    {
        Config::modify()->set(ContactDetails::class, 'skip_if_logged_in', true);
        $this->inSteps();
        $member = Member::create(['FirstName' => 'Ada', 'Surname' => 'Lovelace', 'Email' => 'member@example.com']);
        $member->write();
        $this->logInAs($member);

        $this->assertSame(302, $this->visit('checkout/contactdetails')->getStatusCode(), 'the step is skipped');

        // Everything before the summary filled in.
        $cart = $this->myCart();
        $address = Address::create(['Country' => 'NL', 'Address' => 'Damrak 1', 'City' => 'Amsterdam']);
        $address->State = 'NH';
        $address->write();
        $cart->update(self::CONTACT + ['MemberID' => $member->ID]);
        $cart->update(['ShippingAddressID' => $address->ID, 'BillingAddressID' => $address->ID]);
        $cart->write();

        $body = $this->page('checkout/summary');
        $this->assertSame(1, preg_match(self::BOX, $body, $box));
        $this->assertSame(CartReminderCheckoutComponent::FIELD, $box[1]);

        $this->send('checkout/summary', ['CartReminder' => '1', 'ReadTermsAndConditions' => '1']);
        $this->assertSame('2026-12-10 12:00:00', $this->myCart()->CartReminderConsentAt);
    }

    public function testWithTheOldBehaviourTheCheckoutDoesNotAsk(): void
    {
        Config::modify()->set(CartRecoveryService::class, 'consent_mode', 'legitimate_interest');

        $this->assertDoesNotMatchRegularExpression(self::BOX, $this->page());

        $this->send('checkout', self::CONTACT + $this->addresses());
        $this->leave($this->myCart());
        $this->scan();
        $this->assertEmailSent('ada@example.com');
        $this->assertSame(
            CartRecoveryService::CONSENT_LEGITIMATE_INTEREST,
            $this->recoveryOf($this->myCart())->ConsentSource
        );
    }

    public function testAShopThatOnlyCountsTheNewsletterDoesNotAsk(): void
    {
        Config::modify()->set(CartRecoveryService::class, 'checkout_consent', false);

        $this->assertDoesNotMatchRegularExpression(self::BOX, $this->page());
    }

    public function testWithTheNewsletterBoxBothAreAsked(): void
    {
        if (!class_exists('SilverShop\Newsletter\Service\NewsletterConsent')) {
            $this->markTestSkipped('silvershop-suite/newsletter is not installed.');
        }
        $body = $this->page();
        $this->assertMatchesRegularExpression('/name="SubscribeNewsletter"/', $body);
        $this->assertMatchesRegularExpression(self::BOX, $body);

        // Only the newsletter: that is no answer to the reminders, and a guest's sign-up waits for its confirmation.
        $this->send('checkout', self::CONTACT + $this->addresses() + ['SubscribeNewsletter' => '1']);
        $this->assertNull($this->myCart()->CartReminderConsentAt);
        $this->leave($this->myCart());
        $this->scan();
        $this->assertNull($this->findEmail('ada@example.com'));
    }

    public function testWithOurCheckoutPartOnOnePage(): void
    {
        $this->withThePart();
        $body = $this->page();

        $section = '~<fieldset[^>]*silvershop-checkout-section--contact.*?</fieldset>~s';
        $this->assertSame(1, preg_match($section, $body, $contact));
        $this->assertSame(1, preg_match(self::BOX, $contact[0], $box), 'with the contact details');
        $email = strpos($contact[0], 'CustomerDetails_Email"');
        $this->assertLessThan(strpos($contact[0], $box[0]), $email, 'under the email');
        $this->assertStringNotContainsString('checked', $box[0]);
        $this->assertStringNotContainsString('section--extra', $body, 'not in "Additional details"');

        $sameBilling = ['BillingSameAsShipping' => '1'];
        $this->send('checkout', self::CONTACT + $this->address() + $sameBilling + ['CartReminder' => '1']);
        $this->assertSame('2026-12-10 12:00:00', $this->myCart()->CartReminderConsentAt);
        $this->assertSame('Damrak 1', $this->myCart()->ShippingAddress()->Address, 'the rest is saved too');
    }

    public function testWithOurCheckoutPartInSteps(): void
    {
        $this->inSteps();
        $this->withThePart();
        $body = $this->page('checkout/contactdetails');

        $this->assertSame(1, preg_match(self::BOX, $body, $box));
        $this->assertLessThan(strpos($body, $box[0]), strpos($body, 'CustomerDetails_Email"'));
        $this->assertStringContainsString('silvershop-checkout', $body, 'the part shows the step');

        $this->send('checkout/contactdetails', self::CONTACT + ['CartReminder' => '1']);
        $this->assertSame('2026-12-10 12:00:00', $this->myCart()->CartReminderConsentAt);
    }

    private function withThePart(): void
    {
        $part = 'SilverShop\StorefrontComponents\Checkout\CheckoutPart';
        if (!class_exists($part)) {
            $this->markTestSkipped('silvershop-suite/storefront-components is not installed.');
        }
        Config::modify()->set($part, 'enabled', true);
        SSViewer::set_themes([$part::THEME, self::THEME, '$default']);
    }

    public function testAnOrderPlacedKeepsTheAnswer(): void
    {
        $this->send('checkout', self::CONTACT + $this->addresses() + ['CartReminder' => '1']);
        $cart = $this->myCart();
        $cart->setStatus('Unpaid')->write();

        $order = Order::get()->byID($cart->ID);
        $this->assertSame('2026-12-10 12:00:00', $order->CartReminderConsentAt, 'the shop can still show it');
    }
}
