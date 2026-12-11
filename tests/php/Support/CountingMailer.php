<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Tests\Support;

use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\TestMailer;
use SilverStripe\Dev\TestOnly;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mime\RawMessage;

/**
 * The test mailer, counting every email: findEmail() only gives the first one to an address.
 */
class CountingMailer extends TestMailer implements TestOnly
{
    public int $count = 0;

    public static function install(): self
    {
        $dispatcher = Injector::inst()->get(EventDispatcherInterface::class . '.mailer');
        $mailer = new self(new NullTransport($dispatcher), $dispatcher);
        Injector::inst()->registerService($mailer, MailerInterface::class);

        return $mailer;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        $this->count++;
        parent::send($message, $envelope);
    }
}
