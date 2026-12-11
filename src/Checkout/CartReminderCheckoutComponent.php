<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Checkout;

use SilverShop\AbandonedCart\Service\CartRecoveryService;
use SilverShop\Checkout\Component\CheckoutComponent;
use SilverShop\Model\Order;
use SilverStripe\Core\Convert;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\FieldList;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * The tick box in the checkout: "Send me a reminder if I don't complete the order", unticked until the customer ticks
 * it. Saved on the order with the form: when it was answered, and when it was ticked with the text that was shown
 * ({@see \SilverShop\AbandonedCart\Extension\OrderRecoveryExtension}), so the shop can show what the customer agreed
 * to. Unticked later, it is taken back.
 *
 * One-page checkout: added with an Injector `calls:` entry (see _config/abandoned-cart.yml), like
 * silvershop-suite/gift-wrap, so it goes with other modules' changes to that form. Stepped checkout: added to a step by
 * {@see \SilverShop\AbandonedCart\Extension\CheckoutReminderExtension}, which also puts it under the email address.
 * Shows nothing and saves nothing unless the shop asks for permission ({@see CartRecoveryService::asksAtCheckout()}).
 */
class CartReminderCheckoutComponent extends CheckoutComponent
{
    public const FIELD = 'CartReminder';

    public function getFormFields(Order $order): FieldList
    {
        $fields = FieldList::create();
        if (CartRecoveryService::singleton()->asksAtCheckout()) {
            $fields->push(
                CheckboxField::create(self::FIELD, self::label())
                    ->setDescription(Convert::raw2xml(self::hint()))
                    ->addExtraClass('silvershop-cart-reminder')
            );
        }

        return $fields;
    }

    public function validateData(Order $order, array $data): bool
    {
        return true;
    }

    public function getData(Order $order): array
    {
        return CartRecoveryService::singleton()->asksAtCheckout()
            ? [self::FIELD => (bool) $order->getField('CartReminderConsentAt')]
            : [];
    }

    public function setData(Order $order, array $data): Order
    {
        if (!CartRecoveryService::singleton()->asksAtCheckout() || !array_key_exists(self::FIELD, $data)) {
            return $order;
        }

        $now = DBDatetime::now()->getValue();
        $order->setField('CartReminderAnsweredAt', $now);
        if (!empty($data[self::FIELD])) {
            // Ticked before with the same text: that moment stays.
            $text = self::shownText();
            if (!$order->getField('CartReminderConsentAt') || $order->getField('CartReminderConsentText') !== $text) {
                $order->setField('CartReminderConsentAt', $now);
                $order->setField('CartReminderConsentText', $text);
            }
        } else {
            $order->setField('CartReminderConsentAt', null);
            $order->setField('CartReminderConsentText', null);
        }
        $order->write();

        return $order;
    }

    public static function label(): string
    {
        return _t(self::class . '.Label', "Send me a reminder if I don't complete the order");
    }

    /**
     * Under the box: how many emails at most, and that each one can be used to unsubscribe.
     */
    public static function hint(): string
    {
        return _t(
            self::class . '.Hint',
            'One email at most, with a link to unsubscribe.|At most {count} emails, each with a link to unsubscribe.',
            ['count' => count(CartRecoveryService::singleton()->steps())]
        );
    }

    /**
     * What the customer saw, as it is kept with the order: the box's text and the line under it.
     */
    public static function shownText(): string
    {
        return self::label() . ' (' . self::hint() . ')';
    }
}
