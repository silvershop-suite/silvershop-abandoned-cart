<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Extension;

use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\AbandonedCart\Service\CartRecoveryService;
use SilverShop\Model\Order;
use SilverStripe\Core\Extension;

/**
 * Recovery attribution (§6). Hooks {@link \SilverShop\Checkout\OrderProcessor::placeOrder()}'s `onPlaceOrder`
 * extension point — fired while the order is still the same record the {@link CartRecovery} row points at (the cart
 * *is* the order that gets placed; OrderID never changes across Cart→Unpaid/Paid), and before the cart session is
 * cleared.
 *
 * If a recovery exists for this order and it recorded a resume click (`ClickedAt`), the placement is attributed, also
 * after the last email: the row is marked Recovered with the order total. A placement without a recorded click stops
 * the sequence (we don't over-claim) — unless `attribute_on_place_without_click` is on. Entirely best-effort: a
 * failure here is logged and never breaks placing an order. A cart that somebody else got from the link (the
 * products only, {@see \SilverShop\AbandonedCart\Service\CartRecoveryService::resume()}) counts as well.
 *
 * It also keeps the customer's answer to the tick box in the checkout
 * ({@see \SilverShop\AbandonedCart\Checkout\CartReminderCheckoutComponent}): when it was answered, and when it was
 * ticked with the text that was shown.
 *
 * @property ?string $CartReminderAnsweredAt
 * @property ?string $CartReminderConsentAt
 * @property ?string $CartReminderConsentText
 * @extends Extension<Order>
 */
class OrderRecoveryExtension extends Extension
{
    private static array $db = [
        // The last time the customer sent the checkout form with the tick box, ticked or not.
        'CartReminderAnsweredAt' => 'Datetime',
        // When it was ticked, and the text the customer saw then. Empty when it isn't ticked.
        'CartReminderConsentAt' => 'Datetime',
        'CartReminderConsentText' => 'Text',
    ];

    public function onPlaceOrder(): void
    {
        try {
            $order = $this->getOwner();
            if (!$order instanceof Order || !$order->ID) {
                return;
            }

            $requireClick = !(bool) CartRecoveryService::config()->get('attribute_on_place_without_click');
            $recoveries = CartRecovery::get()
                ->filterAny(['OrderID' => (int) $order->ID, 'RestoredOrderID' => (int) $order->ID])
                ->filter('Status', [...CartRecovery::RESUMABLE_STATUSES, CartRecovery::STATUS_STOPPED])
                ->sort(['ClickedAt' => 'DESC', 'ID' => 'DESC']);
            $isAttributed = false;
            foreach ($recoveries->toArray() as $recovery) {
                if ($recovery->Status === CartRecovery::STATUS_STOPPED && !$this->continuedElsewhere($recovery)) {
                    continue;
                }
                if (!$isAttributed && ($recovery->ClickedAt || !$requireClick)) {
                    $recovery->markRecovered((float) $order->Total());
                    $isAttributed = true;
                } else {
                    // Placed, but not via a recovery click → stop the sequence rather than over-claim the conversion.
                    $recovery->markStopped(CartRecovery::STOP_PLACED);
                }
                $recovery->write();
            }
        } catch (\Throwable $error) {
            // Attribution is best-effort — never break placing an order.
            CartRecoveryService::logError('An order could not be matched with its cart recovery', $error);
        }
    }

    /**
     * The customer opened the link in another browser and went on there: that cart became the newer one and stopped
     * this series, but an order from it still comes from the email.
     */
    private function continuedElsewhere(CartRecovery $recovery): bool
    {
        return (int) $recovery->RestoredOrderID === (int) $this->getOwner()->ID
            && $recovery->StopReason === CartRecovery::STOP_NEWER_CART
            && $recovery->ClickedAt;
    }
}
