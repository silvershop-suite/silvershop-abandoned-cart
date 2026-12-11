<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Service;

use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\AbandonedCart\Service\CartRecoveryService;
use SilverShop\AbandonedCart\Tests\Support\ShopFixtures;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * "You won't receive any more cart-recovery emails": not about another cart either, and the link is there in every
 * email.
 */
class UnsubscribeTest extends FunctionalTest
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

    public function testTheNextCartGetsNoEmailsEither(): void
    {
        $mug = $this->product();
        $this->cart('bye@example.com', $mug);
        $other = $this->cart('bye@example.com', $mug);
        $this->scan();
        $this->assertStringContainsStringIgnoringCase('unsubscribed', $this->openUnsubscribeLink('bye@example.com'));

        $this->clearEmails();
        $this->wait('+1 day');
        $next = $this->cart('Bye@Example.com', $mug);
        $this->scan();

        $this->assertNull($this->findEmail('bye@example.com'));
        $this->assertCount(0, CartRecovery::get()->filter('OrderID', $next->ID), 'Nothing is kept about it.');
        $this->assertFalse($this->recoveryOf($other)->isActive());
    }

    public function testItIsRememberedWithoutTheCart(): void
    {
        $mug = $this->product();
        $this->cart('memory@example.com', $mug);
        $this->scan();
        $this->openUnsubscribeLink('memory@example.com');

        $this->clearEmails();
        $this->wait('+31 days');
        $this->scan();
        $rows = CartRecovery::get()->filter('Email', 'memory@example.com');
        $this->assertCount(1, $rows);
        $this->assertNull($rows->first()->CartData);
        $this->assertSame(0, (int) $rows->first()->OrderID);

        $this->cart('memory@example.com', $mug);
        $this->scan();
        $this->assertNull($this->findEmail('memory@example.com'));
    }

    public function testTheLinkWorksAfterTheLastEmail(): void
    {
        $order = $this->cart('last@example.com', $this->product());
        for ($day = 0; $day < 5; $day++) {
            $this->scan();
            $this->wait('+1 day');
        }
        $this->assertSame(CartRecovery::STATUS_COMPLETED, $this->recoveryOf($order)->Status);

        $this->assertStringContainsStringIgnoringCase('unsubscribed', $this->openUnsubscribeLink('last@example.com'));
        $this->assertStringContainsStringIgnoringCase('unsubscribed', $this->openUnsubscribeLink('last@example.com'));
        $this->assertTrue(CartRecoveryService::create()->isUnsubscribed('last@example.com'));
    }

    public function testARecoveredCartStaysInTheReport(): void
    {
        $order = $this->cart('bought@example.com', $this->product());
        $this->scan();
        $recovery = $this->recoveryOf($order);
        $recovery->markRecovered(10.0);
        $recovery->write();

        $this->openUnsubscribeLink('bought@example.com');
        $this->openUnsubscribeLink('bought@example.com');

        $this->assertSame(CartRecovery::STATUS_RECOVERED, $this->again($recovery)->Status);
        $this->assertTrue(CartRecoveryService::create()->isUnsubscribed('bought@example.com'));
        $this->assertCount(2, CartRecovery::get()->filter('Email', 'bought@example.com'));
    }

    public function testALinkFromBeforeTheUpdate(): void
    {
        $order = $this->cart('old@example.com', $this->product());
        $this->scan();
        $token = $this->recoveryOf($order)->Token;

        $this->assertStringContainsStringIgnoringCase(
            'unsubscribed',
            (string) $this->get('cart-recovery/unsubscribe/' . $token)->getBody()
        );
    }

    public function testUnsubscribingDuringTheLastTryIsNotForgotten(): void
    {
        CartRecoveryService::config()->set('max_send_attempts', 1);
        $order = $this->cart('during@example.com', $this->product());
        $mailer = $this->breakMail();
        $mailer->during = function () use ($order): void {
            CartRecoveryService::create()->unsubscribeByToken((string) $this->recoveryOf($order)->Token);
            throw new \RuntimeException('The mail server hangs up');
        };
        CartRecoveryService::create()->processDueNow();

        $this->assertSame(CartRecovery::STATUS_UNSUBSCRIBED, $this->recoveryOf($order)->Status);
    }

    private function openUnsubscribeLink(string $email): string
    {
        $this->assertSame(1, preg_match(
            '~\nUnsubscribe: \S+/(cart-recovery/unsubscribe/\w+)~',
            (string) $this->findEmail($email)['PlainContent'],
            $match
        ));

        return (string) $this->get($match[1])->getBody();
    }
}
