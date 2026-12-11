<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Service;

use Psr\Log\LoggerInterface;
use SilverShop\AbandonedCart\Cart\ReadOnlyCart;
use SilverShop\AbandonedCart\Job\SendCartRecoveryJob;
use SilverShop\AbandonedCart\Model\CartRecovery;
use SilverShop\Cart\ShoppingCart;
use SilverShop\Model\Buyable;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverShop\Extension\OrderManipulationExtension;
use SilverShop\Model\Variation\Variation;
use SilverShop\Newsletter\Model\NewsletterSubscription;
use SilverShop\Newsletter\Service\NewsletterConsent;
use SilverShop\Page\CartPage;
use SilverShop\Personalisation\Service\PersonalisationService;
use SilverShop\ShopTools;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\Email\Email;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Model\ArrayData;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Queries\SQLUpdate;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\Versioned\Versioned;

/**
 * The policy + orchestration layer for abandoned-cart recovery. It owns the detection query (§1), the self-contained
 * snapshot capture (§3), the claim-before-send sequence (§5), the consent gate (§4), the hybrid cart restore (§3),
 * and the retention prune (§7). A single home shared by the recurring
 * {@link \SilverShop\AbandonedCart\Job\ScanAbandonedCartsJob}, the per-cart {@link SendCartRecoveryJob}, the
 * {@link \SilverShop\AbandonedCart\Task\SendAbandonedCartRecoveryTask} CLI runner and the
 * {@link \SilverShop\AbandonedCart\Control\CartRecoveryController}.
 *
 * By default only an address that agreed gets the emails ({@see consentFor()}), one series per customer at a time, and
 * none after the customer ordered otherwise or left the newsletter ({@see stopReason()}). The link in an email gives
 * the cart with the customer's details only to its owner; anyone else gets the products ({@see resume()}).
 *
 * Mirrors {@link \SilverShop\StockAlerts\Service\StockAlertService}: a row is claimed before sending ({@see claim()},
 * so two runs at the same time never send the same email), a step counts as sent when the mail server took the email,
 * and what goes wrong is logged and tried again a limited number of times, without stopping the others.
 */
class CartRecoveryService
{
    use Configurable;
    use Extensible;
    use Injectable;

    /**
     * The recovery sequence: minutes after abandonment at which each step is sent. The first value also defines when a
     * cart first counts as abandoned. Empty is {@see DEFAULT_STEPS}: lists in the config are added to each other, so
     * with a default here a shop couldn't choose its own.
     *
     * @var array<int, int>
     */
    private static array $steps = [];

    /**
     * 1 hour, 24 hours and 72 hours.
     */
    private const DEFAULT_STEPS = [60, 1440, 4320];

    /**
     * Lawful basis. 'require_consent' (default): only an address that agreed, with the tick box in the checkout or
     * (with silvershop-suite/newsletter) a newsletter opt-in. 'legitimate_interest': as up to 1.0, every address from
     * the checkout and every member, with an unsubscribe link in each email. See the README; it is not legal advice.
     */
    private static string $consent_mode = 'require_consent';

    /**
     * With require_consent: ask in the checkout, with a tick box under the email address. Off: only a newsletter
     * opt-in counts.
     */
    private static bool $checkout_consent = true;

    /**
     * The step of core's stepped checkout that shows the tick box: 'auto' (the contact details step, where the email
     * address is asked; the summary step for a member who skips it), 'contactdetails' or 'summary'. '' shows it on no
     * step. The one-page checkout always shows it under the email address.
     */
    private static string $checkout_step = 'auto';

    /**
     * With require_consent: a newsletter opt-in (silvershop-suite/newsletter, NewsletterConsent) counts as agreeing.
     */
    private static bool $newsletter_consent = true;

    /**
     * Fields of a cart (Order) that hold personal data. A cart with any of these filled in comes back from the link in
     * full only for its owner; anyone else gets the products. Has a field more, add it (the list adds up).
     *
     * @var array<int, string>
     */
    private static array $personal_order_fields = [
        'Email',
        'FirstName',
        'Surname',
        'Notes',
        'IPAddress',
        'MemberID',
        'ShippingAddressID',
        'BillingAddressID',
        // silvershop-suite/vat-compliance, silvershop-suite/gift-wrap
        'VATNumber',
        'VATNumberName',
        'GiftMessage',
        'GiftFrom',
        'GiftTo',
    ];

    /**
     * Why an address may get the emails ({@link CartRecovery::$ConsentSource}).
     */
    public const CONSENT_CHECKOUT = 'checkout';

    public const CONSENT_NEWSLETTER = 'newsletter';

    public const CONSENT_LEGITIMATE_INTEREST = 'legitimate_interest';

    /**
     * Ignore carts whose last edit is older than this many minutes (don't chase stale husks). Neither is an email sent
     * that should have gone out longer ago than this. 0 disables the floor.
     */
    private static int $max_age_mins = 20160;

    /**
     * Safety cap on how many recovery emails a single inline (CLI) pass sends.
     */
    private static int $max_per_run = 100;

    /**
     * How often sending one email is tried before the row is marked Failed.
     */
    private static int $max_send_attempts = 5;

    /**
     * Minutes to wait after the first failed try. Each wait after that is three times as long: with 15 minutes and five
     * tries, the last one is ten hours after the first.
     */
    private static int $send_retry_mins = 15;

    /**
     * For this long nobody else may send the email that a run is busy with. Far longer than sending it takes; if the
     * run died halfway, the row is free again after it.
     */
    private const CLAIM_MINS = 30;

    /**
     * How long to wait before looking again at a cart in which nothing can be ordered at the moment.
     */
    private const SOLD_OUT_MINS = 1440;

    /**
     * Delete terminal rows this many days after they end. Of who unsubscribed the address stays, without the cart.
     */
    private static int $retention_days = 30;

    /**
     * Of an email sent on what the address agreed to (the tick box, a newsletter opt-in), keep that, without the cart,
     * this many days after sending: the Dutch regulator (ACM) asks shops to be able to show it for up to five years.
     */
    private static int $consent_proof_days = 1827;

    /**
     * Delivery channel: 'native' (v1). 'esp'/'both' are reserved for the v2 ESP-export seam.
     */
    private static string $delivery = 'native';

    /**
     * Attribute a placement even without a recorded resume click (covers typed-not-clicked returns). Off by default.
     */
    private static bool $attribute_on_place_without_click = false;

    /**
     * Sender address for the recovery emails; falls back to store-profile / SiteConfig / the framework admin.
     */
    private static string $from_email = '';

    /**
     * How many carts and emails this service could not handle.
     */
    protected int $failedCount = 0;

    /**
     * The configured step delays (minutes after abandonment), normalised to a list of positive ints.
     *
     * @return array<int, int>
     */
    public function steps(): array
    {
        $steps = [];
        foreach ((array) static::config()->get('steps') as $mins) {
            $steps[] = max(0, (int) $mins);
        }

        return $steps !== [] ? $steps : self::DEFAULT_STEPS;
    }

    /**
     * The cheap indexed candidate scan (§1): Cart-status orders whose last edit is older than the step-1 delay and
     * newer than the max-age floor. The per-row item/email/no-row guards are applied in {@link createMissingRows()}.
     */
    public function eligibleCarts(): DataList
    {
        $steps = $this->steps();
        $stepOneMins = (int) ($steps[0] ?? 60);
        $now = DBDatetime::now()->getTimestamp();

        $stepOneCutoff = date('Y-m-d H:i:s', $now - $stepOneMins * 60);
        $maxAgeMins = (int) static::config()->get('max_age_mins');
        $floor = $maxAgeMins > 0
            ? date('Y-m-d H:i:s', $now - $maxAgeMins * 60)
            : '1970-01-01 00:00:00';

        return Order::get()->filter([
            'Status' => 'Cart',
            'LastEdited:LessThanOrEqual' => $stepOneCutoff,
            'LastEdited:GreaterThan' => $floor,
        ]);
    }

    /**
     * Create a {@link CartRecovery} row (capturing the email + the JSON cart snapshot) for every newly-eligible
     * cart that does not have one yet. Returns the number created.
     */
    public function createMissingRows(): int
    {
        $created = 0;
        foreach ($this->eligibleCarts() as $order) {
            try {
                if ($order instanceof Order && $this->createRow($order)) {
                    $created++;
                }
            } catch (\Throwable $error) {
                $this->failedCount++;
                self::logError(sprintf('Cart #%d could not be captured', $order->ID), $error);
            }
        }

        return $created;
    }

    private function createRow(Order $order): bool
    {
        $rows = CartRecovery::get()->filter('OrderID', (int) $order->ID);
        if ($rows->exists()) {
            return false;
        }
        $email = $this->emailOf($order);
        if ($email === '' || !$order->Items()->exists()) {
            return false;
        }
        // Nothing is kept about a cart whose customer may not get the emails, ordered since or has a newer cart.
        $consent = $this->consentFor($order, $email);
        $memberID = (int) $order->MemberID;
        $changedAt = (int) strtotime((string) $order->LastEdited);
        if (
            $consent === null
            || $this->hasOrderedSince($email, $memberID, $changedAt, [(int) $order->ID])
            || $this->hasNewerCart($email, $memberID, $changedAt, (int) $order->ID)
        ) {
            return false;
        }

        $recovery = CartRecovery::create();
        $recovery->OrderID = (int) $order->ID;
        $recovery->MemberID = $memberID;
        $recovery->Email = $email;
        $recovery->CartData = $this->captureSnapshot($order);
        $recovery->Source = 'scan';
        $this->recordConsent($recovery, $consent);
        $recovery->write();

        // Another run was doing the same: one cart, one row. If both take theirs back, the next scan makes it.
        if ($rows->exclude('ID', (int) $recovery->ID)->exists()) {
            $recovery->delete();

            return false;
        }

        return true;
    }

    /**
     * The customer's address, or an empty string when there is none (yet) to send to.
     */
    private function emailOf(Order $order): string
    {
        $email = trim(mb_strtolower((string) $order->getLatestEmail()));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
    }

    /**
     * Capture the cart's reconstructable identity as a JSON snapshot (§3): per line the buyable polymorph, quantity and
     * what was chosen with it (+ title/details/price for display), plus the abandonment baseline. As the customer would
     * see it now; a line that can't be ordered at the moment is marked Unavailable and not in the total. Other modules
     * round-trip their own per-line data via the updateSnapshotLine / updateSnapshot extension hooks.
     */
    public function captureSnapshot(Order $order): string
    {
        $items = [];
        $this->asCustomer($order, function () use ($order, &$items): void {
            foreach ($order->Items() as $item) {
                $buyable = $item->Buyable();
                if (!$buyable instanceof DataObject || !$buyable->exists()) {
                    continue;
                }
                $line = $this->captureLine($item, $buyable);
                $this->extend('updateSnapshotLine', $line, $item);
                $items[] = $line;
            }
        });

        $snapshot = [
            'OrderID' => (int) $order->ID,
            'Currency' => (string) $order->Currency,
            // Line-item subtotal (display only); computed here to avoid an order calculate()/write side effect.
            'Total' => $this->totalOf($items),
            // The schedule baseline — survives the live order being deleted by CartCleanup.
            'AbandonedAt' => (string) $order->LastEdited,
            'CapturedAt' => DBDatetime::now()->getValue(),
            'Items' => $items,
        ];
        $this->extend('updateSnapshot', $snapshot, $order);

        return $this->encode($snapshot);
    }

    /**
     * @return array<string, mixed>
     */
    private function captureLine(OrderItem $item, DataObject $buyable): array
    {
        $line = [
            'BuyableClass' => (string) $buyable->ClassName,
            'BuyableID' => (int) $buyable->ID,
            'Quantity' => (int) $item->getField('Quantity'),
            'Title' => CartLineText::title($item),
            'Details' => CartLineText::details($item),
            'QuantityText' => CartLineText::quantity($item),
            'UnitPrice' => round((float) $item->UnitPrice(), 4),
            'LineTotal' => round((float) $item->Total(), 4),
            // What tells this line apart from another one with the same product: the choices in a bundle, an engraving.
            'Options' => $item->uniquedata(),
        ];
        $decimal = CartLineText::decimalQuantity($item);
        if ($decimal !== null) {
            $line['QuantityDecimal'] = $decimal;
        }
        if ($item->hasField('PersonalisationData') && $item->PersonalisationData) {
            $line['Personalisation'] = (string) $item->PersonalisationData;
        }
        if ($buyable instanceof Buyable) {
            // Without what was chosen with it: to see later how much the price has changed.
            $line['BasePrice'] = round((float) $buyable->sellingPrice(), 4);
            if (!$this->isPurchasable($buyable, $line['Quantity'])) {
                $line['Unavailable'] = true;
            }
        }

        return $line;
    }

    /**
     * Bring a row up to date before an email: the customer can have changed the cart (or a typo in the address), and
     * the shop its products, prices and stock.
     */
    protected function refresh(CartRecovery $recovery): void
    {
        $order = $recovery->Order();
        $snapshot = $recovery->getSnapshot();
        if ($order->exists()) {
            $email = $this->emailOf($order) ?: (string) $recovery->Email;
            if ($email !== $recovery->Email && $recovery->ConsentSource === self::CONSENT_CHECKOUT) {
                // Another address now: what the earlier one agreed to doesn't count for it.
                $this->recordConsent($recovery, ['Source' => '', 'At' => null, 'Text' => null]);
            }
            $recovery->Email = $email;
            $recovery->MemberID = (int) $order->MemberID ?: (int) $recovery->MemberID;
            $recovery->CartData = $this->captureSnapshot($order);
        }
        // What the customer agreed to, as it is now: the proof stays with the row when the cart is cleaned up.
        $consent = $this->consentFor($order, (string) $recovery->Email, $recovery);
        if ($consent !== null) {
            $this->recordConsent($recovery, $consent);
        }
        if ($order->exists() && $recovery->getSnapshot()['Items']) {
            return;
        }

        // The cart itself has been cleaned up, or all its products are gone (they may come back): go by what was in it.
        foreach ($snapshot['Items'] as $key => $line) {
            unset($line['Unavailable']);
            $buyable = $this->resolveBuyable((string) ($line['BuyableClass'] ?? ''), (int) ($line['BuyableID'] ?? 0));
            if (!$buyable || !$this->isPurchasable($buyable, (int) ($line['Quantity'] ?? 1))) {
                $line['Unavailable'] = true;
            } elseif (isset($line['BasePrice'], $line['UnitPrice'], $line['LineTotal'])) {
                $price = round((float) $buyable->sellingPrice(), 4);
                $change = $price - (float) $line['BasePrice'];
                $line['BasePrice'] = $price;
                $line['UnitPrice'] = round((float) $line['UnitPrice'] + $change, 4);
                $line['LineTotal'] = round(
                    (float) $line['LineTotal'] + $change * CartRecovery::lineQuantity($line),
                    4
                );
            }
            $snapshot['Items'][$key] = $line;
        }
        $snapshot['Total'] = $this->totalOf($snapshot['Items']);
        $recovery->CartData = $this->encode($snapshot);
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     */
    private function totalOf(array $lines): float
    {
        $total = 0.0;
        foreach ($lines as $line) {
            if (empty($line['Unavailable'])) {
                $total += (float) ($line['LineTotal']
                    ?? (float) ($line['UnitPrice'] ?? 0) * CartRecovery::lineQuantity($line));
            }
        }

        return round($total, 4);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function encode(array $snapshot): string
    {
        return (string) json_encode(
            $snapshot,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    /**
     * Scan + enqueue (the queued-worker path): prune terminal rows, capture any newly-eligible carts, then for every
     * Active row whose next step is due enqueue a per-cart {@link SendCartRecoveryJob}. Rows that are no longer
     * eligible (placed/emptied) are stopped; a fully-sequenced row is completed.
     *
     * @return array{created:int, enqueued:int, pruned:int, stopped:int, completed:int, failed:int}
     */
    public function scanAndEnqueue(): array
    {
        $enqueued = 0;
        $result = $this->scan(static function (CartRecovery $recovery, int $step) use (&$enqueued): bool {
            SendCartRecoveryJob::enqueue((int) $recovery->ID, $step);
            $enqueued++;

            return true;
        });

        return $result + ['enqueued' => $enqueued];
    }

    /**
     * Scan + send inline (the CLI / no-worker path): same as {@link scanAndEnqueue()} but calls {@link sendStep()}
     * directly instead of queuing, bounded by max_per_run.
     *
     * @return array{created:int, sent:int, pruned:int, stopped:int, completed:int, failed:int}
     */
    public function processDueNow(): array
    {
        $cap = max(1, (int) static::config()->get('max_per_run'));
        $tried = 0;
        $sent = 0;
        $result = $this->scan(function (CartRecovery $recovery, int $step) use ($cap, &$tried, &$sent): bool {
            $failedBefore = $this->failedCount;
            $isSent = $this->sendStep((int) $recovery->ID, $step);
            $sent += (int) $isSent;
            // With a mail server that doesn't answer, every try takes long.
            $tried += (int) ($isSent || $this->failedCount > $failedBefore);

            return $tried < $cap;
        });

        return $result + ['sent' => $sent];
    }

    /**
     * What goes wrong with one cart is logged and doesn't stop the others.
     *
     * @param callable(CartRecovery, int): bool $send does or plans the step that is due, and says whether to go on
     * @return array{created:int, pruned:int, stopped:int, completed:int, failed:int}
     */
    private function scan(callable $send): array
    {
        $failedBefore = $this->failedCount;
        $pruned = $this->pruneExpired();
        $created = $this->createMissingRows();
        $stopped = 0;
        $completed = 0;

        // Each one is read when its turn comes: in the meantime the customer can have ordered or unsubscribed.
        foreach (CartRecovery::get()->filter('Status', CartRecovery::STATUS_ACTIVE)->column('ID') as $id) {
            try {
                $recovery = CartRecovery::get()->byID((int) $id);
                if (!$recovery || !$recovery->isActive()) {
                    continue;
                }
                $reason = $this->stopReason($recovery);
                if ($reason !== null) {
                    $this->stop($recovery, $reason);
                    $stopped++;
                    continue;
                }
                $step = $this->dueStepIndex($recovery);
                if ($step !== null) {
                    if (!$send($recovery, $step)) {
                        break;
                    }
                } elseif ($this->isSequenceExhausted($recovery) || $this->isTooLate($recovery)) {
                    $recovery->markCompleted();
                    $recovery->write();
                    $completed++;
                }
            } catch (\Throwable $error) {
                $this->failedCount++;
                self::logError(sprintf('Cart recovery #%d could not be handled', $id), $error);
            }
        }

        $failed = $this->failedCount - $failedBefore;

        return compact('created', 'pruned', 'stopped', 'completed', 'failed');
    }

    /**
     * Send one recovery step for one row: claim it (§5, {@see claim()}), bring it up to date, send, and only then
     * write down that the step was sent. A step that was sent before, by whoever, is left alone. If sending fails the
     * row is due again later ({@see planRetry()}). Returns whether an email was sent.
     */
    public function sendStep(int $recoveryID, int $stepIndex): bool
    {
        $recovery = CartRecovery::get()->byID($recoveryID);
        if (!$recovery instanceof CartRecovery || !$recovery->isActive()) {
            return false;
        }
        if ((int) $recovery->LastStepSent >= $stepIndex) {
            return false;
        }
        $reason = $this->stopReason($recovery);
        if ($reason !== null) {
            $this->stop($recovery, $reason);

            return false;
        }
        $recovery = $this->claim($recovery);

        return $recovery
            && $this->asCustomer($recovery->Order(), fn (): bool => $this->sendClaimed($recovery, $stepIndex));
    }

    private function sendClaimed(CartRecovery $recovery, int $stepIndex): bool
    {
        $isSent = false;
        try {
            $this->refresh($recovery);
            // The address can have been corrected, the customer can have unsubscribed or ordered meanwhile.
            $reason = $this->stopReason($recovery);
            if ($reason !== null) {
                $this->stop($recovery, $reason);

                return false;
            }
            $canOrder = $recovery->CartItems()->exists();
            if (!$canOrder) {
                // All of it is sold out or gone at the moment. Nothing went wrong, so this doesn't count as a try.
                $recovery->SendAttempts = max(0, (int) $recovery->SendAttempts - 1);
                $recovery->SendAfter = $this->minutesFromNow(self::SOLD_OUT_MINS);
            }
            $recovery->write();
            if (!$canOrder) {
                return false;
            }
            $isSent = $this->sendRecoveryEmail($recovery, $stepIndex);
        } catch (\Throwable $error) {
            self::logError(sprintf('The email for cart recovery #%d could not be made', $recovery->ID), $error);
        }

        if ($isSent) {
            $this->markSent($recovery, $stepIndex);
        } else {
            $this->failedCount++;
            $this->planRetry($recovery);
        }

        return $isSent;
    }

    /**
     * Take a row, so that this run is the only one that sends its next email. One UPDATE does the checking and the
     * taking, and the database handles those one after the other: of two runs that saw the same row, the second no
     * longer finds the step and the number of tries it saw, changes no row and leaves it alone. Returns the row as it
     * is now, or null.
     */
    protected function claim(CartRecovery $candidate): ?CartRecovery
    {
        if ($this->isWaiting($candidate)) {
            return null;
        }
        $attempts = (int) $candidate->SendAttempts;
        if ($attempts >= $this->maxAttempts()) {
            // The last try never came back.
            $this->planRetry($candidate);

            return null;
        }

        $update = SQLUpdate::create(self::table());
        $update->assign('"SendAttempts"', $attempts + 1);
        $update->assign('"SendAfter"', $this->minutesFromNow(self::CLAIM_MINS));
        $update->addWhere([
            '"ID"' => (int) $candidate->ID,
            '"Status"' => CartRecovery::STATUS_ACTIVE,
            '"LastStepSent"' => (int) $candidate->LastStepSent,
            '"SendAttempts"' => $attempts,
        ]);
        $update->execute();

        return DB::affected_rows() === 1 ? CartRecovery::get()->byID((int) $candidate->ID) : null;
    }

    /**
     * The email is on its way. If that can't be saved in the normal way (an extension or a rule of the project refuses
     * it), it is still written down: otherwise the customer would get it again. Completion is left to the next scan.
     */
    protected function markSent(CartRecovery $recovery, int $stepIndex): void
    {
        $now = DBDatetime::now()->getValue();
        try {
            $recovery->LastStepSent = $stepIndex;
            $recovery->LastSentAt = $now;
            $recovery->SendAttempts = 0;
            $recovery->SendAfter = null;
            $recovery->write();
        } catch (\Throwable $error) {
            self::logError(sprintf('Cart recovery #%d was sent, but saving that went wrong', $recovery->ID), $error);
            SQLUpdate::create(
                self::table(),
                [
                    '"LastStepSent"' => $stepIndex,
                    '"LastSentAt"' => $now,
                    '"SendAttempts"' => 0,
                    '"SendAfter"' => null,
                ],
                ['"ID"' => (int) $recovery->ID]
            )->execute();
        }
    }

    /**
     * Sending failed: wait a while, three times as long as the time before, or give up after the last try.
     */
    protected function planRetry(CartRecovery $recovery): void
    {
        $attempts = (int) $recovery->SendAttempts;
        if ($attempts < $this->maxAttempts()) {
            $wait = max(1, (int) static::config()->get('send_retry_mins')) * 3 ** max(0, $attempts - 1);
            $recovery->SendAfter = $this->minutesFromNow($wait);
            $recovery->write();

            return;
        }

        self::logError(sprintf('Cart recovery #%d was given up after %d tries', $recovery->ID, $attempts));
        $this->end($recovery, static fn (CartRecovery $current) => $current->markFailed());
    }

    private function stop(CartRecovery $recovery, string $reason = ''): void
    {
        $this->end($recovery, static fn (CartRecovery $current) => $current->markStopped($reason));
    }

    /**
     * End an Active row, as it is now: a customer who unsubscribed while this run was busy stays unsubscribed.
     *
     * @param callable(CartRecovery): void $mark
     */
    private function end(CartRecovery $recovery, callable $mark): void
    {
        $current = CartRecovery::get()->byID((int) $recovery->ID);
        if ($current && $current->isActive()) {
            $mark($current);
            $current->write();
        }
    }

    private function maxAttempts(): int
    {
        return max(1, (int) static::config()->get('max_send_attempts'));
    }

    private function minutesFromNow(int $minutes): string
    {
        return date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() + $minutes * 60);
    }

    private static function table(): string
    {
        return sprintf('"%s"', CartRecovery::getSchema()->baseDataTable(CartRecovery::class));
    }

    /**
     * How many carts and emails this service could not handle (they are tried again, see the log).
     */
    public function getFailedCount(): int
    {
        return $this->failedCount;
    }

    /**
     * Whether a row is still worth mailing: if the live order exists it must still be an unplaced, non-empty Cart;
     * if the live order is gone (cleanup) the snapshot alone keeps it recoverable provided it has lines.
     */
    public function stillEligible(CartRecovery $recovery): bool
    {
        $order = $recovery->Order();
        if ($order instanceof Order && $order->exists()) {
            if (!$order->IsCart()) {
                return false; // placed / cancelled — stop the sequence
            }
            if (!$order->Items()->exists()) {
                return false; // emptied
            }
        }

        $items = $recovery->getSnapshot()['Items'] ?? [];

        return is_array($items) && $items !== [];
    }

    /**
     * Why the series of a row has to end now ({@see CartRecovery} STOP_ constants), or null when it may go on: the
     * cart was ordered or emptied, the address unsubscribed or left the newsletter, there is no permission (any more),
     * the customer ordered otherwise after last changing this cart, or the customer has a newer cart.
     */
    public function stopReason(CartRecovery $recovery): ?string
    {
        $order = $recovery->Order();
        $order = $order->exists() ? $order : null;
        if (!$this->stillEligible($recovery)) {
            return $order && !$order->IsCart() ? CartRecovery::STOP_PLACED : CartRecovery::STOP_EMPTIED;
        }

        $email = ($order ? $this->emailOf($order) : '') ?: trim(mb_strtolower((string) $recovery->Email));
        if ($this->isUnsubscribed($email)) {
            return CartRecovery::STOP_UNSUBSCRIBED;
        }
        if ($this->newsletterOptedOut($email)) {
            return CartRecovery::STOP_NEWSLETTER_OPT_OUT;
        }
        if ($this->consentFor($order, $email, $recovery) === null) {
            return CartRecovery::STOP_NO_CONSENT;
        }

        $memberID = $order ? (int) $order->MemberID : (int) $recovery->MemberID;
        $changedAt = $this->changedAt($recovery);
        $ownCarts = [(int) $recovery->OrderID, (int) $recovery->RestoredOrderID];
        if ($this->hasOrderedSince($email, $memberID, $changedAt, $ownCarts)) {
            return CartRecovery::STOP_ORDERED;
        }
        if ($this->hasNewerCart($email, $memberID, $changedAt, (int) $recovery->OrderID, (int) $recovery->ID)) {
            return CartRecovery::STOP_NEWER_CART;
        }

        return null;
    }

    /**
     * Whether the customer (this address, or this member) placed an order after the moment given: then the emails
     * about an older cart stop. Leaves out the carts of the series itself; those count as ordered or recovered.
     *
     * @param array<int, int> $ownCarts
     */
    public function hasOrderedSince(string $email, int $memberID, int $since, array $ownCarts = []): bool
    {
        $email = trim(mb_strtolower($email));
        $customer = $this->customerFilter($email, $memberID);
        if ($customer === []) {
            return false;
        }
        $orders = Order::get()
            ->exclude('Status', 'Cart')
            ->filter('Placed:GreaterThan', date('Y-m-d H:i:s', $since))
            ->filterAny($customer);
        $ownCarts = array_values(array_filter($ownCarts));

        return ($ownCarts ? $orders->exclude('ID', $ownCarts) : $orders)->exists();
    }

    /**
     * Whether the customer has a cart that was changed later than the one given, with something in it, or a series
     * about one: only the newest gets emails. Of two changed in the same second the one made last counts as newer.
     */
    public function hasNewerCart(string $email, int $memberID, int $changedAt, int $orderID, int $recoveryID = 0): bool
    {
        $email = trim(mb_strtolower($email));
        $customer = $this->customerFilter($email, $memberID);
        if ($customer === []) {
            return false;
        }

        $carts = Order::get()
            ->filter(['Status' => 'Cart', 'LastEdited:GreaterThanOrEqual' => date('Y-m-d H:i:s', $changedAt)])
            ->filterAny($customer);
        if ($orderID > 0) {
            $carts = $carts->exclude('ID', $orderID);
        }
        foreach ($carts as $cart) {
            if (
                self::isNewer((int) strtotime((string) $cart->LastEdited), (int) $cart->ID, $changedAt, $orderID)
                && $cart->Items()->exists()
            ) {
                return true;
            }
        }

        // A series about a cart that core's cleanup has removed already.
        $rows = CartRecovery::get()->filter('Status', CartRecovery::STATUS_ACTIVE)->filterAny(
            $memberID > 0 ? ['Email' => $email, 'MemberID' => $memberID] : ['Email' => $email]
        );
        if ($recoveryID > 0) {
            $rows = $rows->exclude('ID', $recoveryID);
        }
        foreach ($rows as $row) {
            if (
                (int) $row->OrderID !== $orderID
                && self::isNewer($this->changedAt($row), (int) $row->OrderID, $changedAt, $orderID)
            ) {
                return true;
            }
        }

        return false;
    }

    private static function isNewer(int $changedAt, int $orderID, int $thanChangedAt, int $thanOrderID): bool
    {
        return $changedAt > $thanChangedAt || ($changedAt === $thanChangedAt && $orderID > $thanOrderID);
    }

    /**
     * The orders of a customer: by address (as typed, so in any case), and by account.
     *
     * @return array<string, mixed>
     */
    private function customerFilter(string $email, int $memberID): array
    {
        $filter = [];
        if ($email !== '') {
            $filter['Email:ExactMatch:nocase'] = $email;
        }
        if ($memberID > 0) {
            $filter['MemberID'] = $memberID;
        }

        return $filter;
    }

    /**
     * When the customer last changed the cart of a row: the live cart, or the snapshot when it was cleaned up.
     */
    public function changedAt(CartRecovery $recovery): int
    {
        $order = $recovery->Order();

        return max(
            (int) strtotime($recovery->getAbandonedAt()),
            $order->exists() ? (int) strtotime((string) $order->LastEdited) : 0
        );
    }

    /**
     * The next step index due to send now, or null when nothing is due yet, it is too late for it, or the whole
     * sequence is sent.
     */
    public function dueStepIndex(CartRecovery $recovery): ?int
    {
        $next = $this->nextStep($recovery);
        if ($next === null || $this->isWaiting($recovery) || $this->isTooLate($recovery)) {
            return null;
        }

        return DBDatetime::now()->getTimestamp() >= $this->dueAt($recovery, $next) ? $next : null;
    }

    private function nextStep(CartRecovery $recovery): ?int
    {
        $next = max(0, (int) $recovery->LastStepSent + 1);

        return $next < count($this->steps()) ? $next : null;
    }

    /**
     * Somebody is sending the next email, it has to wait for another try, or everything was sold out.
     */
    private function isWaiting(CartRecovery $recovery): bool
    {
        return $recovery->SendAfter
            && strtotime((string) $recovery->SendAfter) > DBDatetime::now()->getTimestamp();
    }

    /**
     * Counted from the last time the customer changed the cart. And never sooner after the email before it than the
     * steps are apart: for a cart that is found late (the queue stood still, the shop just started with this) all of
     * them would be due at once.
     */
    private function dueAt(CartRecovery $recovery, int $step): int
    {
        $steps = $this->steps();
        $dueAt = $this->changedAt($recovery) + $steps[$step] * 60;
        if ($step > 0 && $recovery->LastSentAt) {
            $gap = max(0, $steps[$step] - $steps[$step - 1]);
            $dueAt = max($dueAt, (int) strtotime((string) $recovery->LastSentAt) + $gap * 60);
        }

        return $dueAt;
    }

    /**
     * Whether the next email should have gone out so long ago (max_age_mins) that it is better not sent at all.
     */
    public function isTooLate(CartRecovery $recovery): bool
    {
        $next = $this->nextStep($recovery);
        $maxAge = (int) static::config()->get('max_age_mins');

        return $next !== null
            && $maxAge > 0
            && DBDatetime::now()->getTimestamp() > $this->dueAt($recovery, $next) + $maxAge * 60;
    }

    /**
     * Whether every configured step has already been sent (so the row should complete).
     */
    public function isSequenceExhausted(CartRecovery $recovery): bool
    {
        return ((int) $recovery->LastStepSent + 1) >= count($this->steps());
    }

    /**
     * The consent gate (§4) for an address alone. Never for an address that unsubscribed from these emails or left the
     * newsletter. legitimate_interest: allowed. require_consent: only with a newsletter opt-in, as far as the address
     * tells; the tick box belongs to a cart, see {@see consentFor()}.
     */
    public function consentAllows(string $email): bool
    {
        $email = trim(mb_strtolower($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $this->isSuppressed($email)) {
            return false;
        }

        return !$this->requiresConsent() || $this->newsletterConsentOf($email) !== null;
    }

    /**
     * Whether only an address that agreed gets the emails (the default), and not every one from the checkout.
     */
    public function requiresConsent(): bool
    {
        return (string) static::config()->get('consent_mode') !== self::CONSENT_LEGITIMATE_INTEREST;
    }

    /**
     * Whether the checkout asks with the tick box.
     */
    public function asksAtCheckout(): bool
    {
        return $this->requiresConsent() && (bool) static::config()->get('checkout_consent');
    }

    /**
     * Why the customer of a cart may get the emails, or null when they may not: Source (a CONSENT_ constant), and
     * when and with which text it was given, as far as known.
     *
     * Never to an address that unsubscribed or left the newsletter. With legitimate_interest every address may. Else
     * the tick box counts: the last answer given with this cart, or, for a cart that was cleaned up or that the link
     * brought into another browser, the one the row kept, for the address it was given with. And a newsletter opt-in
     * (newsletter_consent).
     *
     * @return array{Source: string, At: ?string, Text: ?string}|null
     */
    public function consentFor(?Order $order, string $email, ?CartRecovery $recovery = null): ?array
    {
        $email = trim(mb_strtolower($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $this->isSuppressed($email)) {
            return null;
        }
        if (!$this->requiresConsent()) {
            return ['Source' => self::CONSENT_LEGITIMATE_INTEREST, 'At' => null, 'Text' => null];
        }

        $order = $order?->exists() ? $order : null;
        if ($order && $order->getField('CartReminderAnsweredAt')) {
            if ($order->getField('CartReminderConsentAt')) {
                return [
                    'Source' => self::CONSENT_CHECKOUT,
                    'At' => (string) $order->getField('CartReminderConsentAt'),
                    'Text' => (string) $order->getField('CartReminderConsentText'),
                ];
            }
        } elseif (
            $recovery
            && $recovery->ConsentSource === self::CONSENT_CHECKOUT
            && $recovery->ConsentAt
            && !$recovery->ConsentWithdrawnAt
            && trim(mb_strtolower((string) $recovery->Email)) === $email
        ) {
            return [
                'Source' => self::CONSENT_CHECKOUT,
                'At' => (string) $recovery->ConsentAt,
                'Text' => (string) $recovery->ConsentText,
            ];
        }

        return $this->newsletterConsentOf($email);
    }

    /**
     * @param array{Source: string, At: ?string, Text: ?string} $consent
     */
    private function recordConsent(CartRecovery $recovery, array $consent): void
    {
        $recovery->ConsentSource = $consent['Source'];
        $recovery->ConsentAt = $consent['At'];
        $recovery->ConsentText = $consent['Text'];
    }

    /**
     * A newsletter opt-in of the address, when that counts (require_consent + newsletter_consent).
     *
     * @return array{Source: string, At: ?string, Text: ?string}|null
     */
    private function newsletterConsentOf(string $email): ?array
    {
        if (
            !(bool) static::config()->get('newsletter_consent')
            || !class_exists(NewsletterConsent::class)
            || !NewsletterConsent::has($email)
        ) {
            return null;
        }
        $subscription = NewsletterConsent::subscription($email);

        return [
            'Source' => self::CONSENT_NEWSLETTER,
            'At' => $subscription?->ConsentAt ? (string) $subscription->ConsentAt : null,
            'Text' => null,
        ];
    }

    /**
     * Whether the address doesn't want these emails: it unsubscribed from them, or left the newsletter.
     */
    public function isSuppressed(string $email): bool
    {
        return $this->isUnsubscribed($email) || $this->newsletterOptedOut($email);
    }

    /**
     * Whether silvershop-suite/newsletter says the address doesn't want mail: it unsubscribed, bounced or was cleaned
     * (by the shop's email service), and has no newsletter it still gets. Counts in every consent_mode. False without
     * that module.
     *
     * Uses NewsletterConsent::suppressed() of newsletter 1.4 and newer; with an older version it reads the
     * subscriptions itself, by the same rule.
     */
    public function newsletterOptedOut(string $email): bool
    {
        if (!class_exists(NewsletterSubscription::class) || !class_exists(NewsletterConsent::class)) {
            return false;
        }
        $email = trim(mb_strtolower($email));
        if ($email === '') {
            return false;
        }
        // A method of a later version of that module: laundered, so the analysis doesn't decide it can't exist.
        $consent = $this->asDynamic(NewsletterConsent::class);
        $method = 'suppressed';
        if (is_string($consent) && method_exists($consent, $method)) {
            return (bool) $consent::$method($email);
        }

        return NewsletterSubscription::get()->filter([
            'Email' => $email,
            'Status' => [
                NewsletterSubscription::STATUS_UNSUBSCRIBED,
                NewsletterSubscription::STATUS_BOUNCED,
                NewsletterSubscription::STATUS_CLEANED,
            ],
        ])->exists() && !NewsletterConsent::has($email);
    }

    /**
     * Whether this address unsubscribed from these emails, with the link in one about any of its carts.
     */
    public function isUnsubscribed(string $email): bool
    {
        return $this->unsubscribedRows($email)->exists();
    }

    private function unsubscribedRows(string $email): DataList
    {
        return CartRecovery::get()->filter([
            'Email' => trim(mb_strtolower($email)),
            'Status' => CartRecovery::STATUS_UNSUBSCRIBED,
        ]);
    }

    /**
     * Restore a cart for a resume click — hybrid (§3): the exact live-order fast path when the Cart order still
     * exists (core reprices + prunes unavailable on load), else rebuild a fresh cart from the snapshot at current
     * price/stock. Returns the outcome, the resulting cart order, the titles skipped as unavailable, and a redirect.
     *
     * A link can be forwarded, or typed into the wrong address. The cart itself, with the name, email address,
     * addresses and phone number the customer filled in, only comes back for its owner ({@see isOwner()}). Anyone else
     * gets the products, quantities and choices in a cart of their own ({@see restoreProducts()}), never the same cart:
     * whoever has that can still fill in their details. An order that was placed already isn't shown to them.
     *
     * @return array{outcome:string, order:?Order, skipped:array<int,string>, redirect:string}
     */
    public function resume(CartRecovery $recovery): array
    {
        $order = $recovery->Order();
        if ($order instanceof Order && $order->exists()) {
            $isOwner = $this->isOwner($order);
            if (!$order->IsCart()) {
                // Already placed (e.g. recovered on another device) — its owner goes to the order itself.
                return [
                    'outcome' => 'placed',
                    'order' => $isOwner ? $order : null,
                    'skipped' => [],
                    'redirect' => $isOwner ? $this->orderLink($order) : $this->cartLink(),
                ];
            }
            if ($order->Items()->exists()) {
                if (!$isOwner) {
                    return $this->restoreProducts($recovery, $order);
                }
                // GUARD satisfied (IsCart) — the exact restore. setCurrent() E_USER_ERRORs on a non-cart.
                ShoppingCart::singleton()->setCurrent($order);

                return ['outcome' => 'restored', 'order' => $order, 'skipped' => [], 'redirect' => $this->cartLink()];
            }
        }

        return $this->rebuildFromSnapshot($recovery);
    }

    /**
     * Whether the visitor owns a cart: logged in as the member it belongs to, or in the browser session that has it.
     * The link alone proves nothing: it can have been forwarded.
     */
    public function isOwner(Order $order): bool
    {
        $member = Security::getCurrentUser();
        if ((int) $order->MemberID > 0 && $member && (int) $member->ID === (int) $order->MemberID) {
            return true;
        }
        $session = ShopTools::getSession();
        if ((int) $session->get((string) ShoppingCart::config()->get('cartid_session_name')) === (int) $order->ID) {
            return true;
        }

        $placed = array_map('intval', OrderManipulationExtension::get_session_order_ids() ?? []);

        return in_array((int) $order->ID, $placed, true);
    }

    /**
     * Whether a cart holds personal data: one of the personal_order_fields is filled in. Other modules can say so too,
     * with the updateHoldsPersonalData extension hook. For a shop's own checks: the link gives a cart to its owner
     * only, with or without.
     */
    public function holdsPersonalData(Order $order): bool
    {
        $holds = false;
        foreach (array_unique((array) static::config()->get('personal_order_fields')) as $field) {
            if (!$order->hasField((string) $field)) {
                continue;
            }
            $value = $order->getField((string) $field);
            if ($value !== null && $value !== '' && $value !== 0 && $value !== '0') {
                $holds = true;
                break;
            }
        }
        $this->extend('updateHoldsPersonalData', $holds, $order);

        return $holds;
    }

    /**
     * For anyone but the owner: the products of the cart as it is now, with their quantities and choices, in a cart of
     * the visitor's own. The series stays about the customer's cart; an order from this one still counts as recovered.
     * Opened again in the same browser, the link brings back that cart instead of adding everything again.
     *
     * @return array{outcome:string, order:?Order, skipped:array<int,string>, redirect:string}
     */
    protected function restoreProducts(CartRecovery $recovery, Order $order): array
    {
        $restored = $recovery->RestoredOrder();
        if ($restored->exists() && $restored->IsCart() && $restored->Items()->exists() && $this->isOwner($restored)) {
            ShoppingCart::singleton()->setCurrent($restored);

            return ['outcome' => 'restored', 'order' => $restored, 'skipped' => [], 'redirect' => $this->cartLink()];
        }

        $recovery->CartData = $this->captureSnapshot($order);
        $result = $this->addLines($recovery);
        if ($result['order'] instanceof Order && $result['order']->exists() && $recovery->isInDB()) {
            $recovery->RestoredOrderID = (int) $result['order']->ID;
            $recovery->write();
        }

        return [
            'outcome' => $result['restored'] > 0 ? 'rebuilt' : 'empty',
            'order' => $result['order'] ?? ShoppingCart::singleton()->current(),
            'restored' => $result['restored'],
            'skipped' => $result['skipped'],
            'redirect' => $this->cartLink(),
        ];
    }

    /**
     * Rebuild a fresh cart from the snapshot at current price/stock (§3). Resolves each buyable, skips anything
     * deleted/unpublished/unpurchasable (surfaced for a "no longer available" message), and adds the rest with what
     * was chosen. From then on the row is about the new cart: the link brings back that one instead of adding
     * everything again, and the emails stop when it is ordered.
     *
     * @return array{outcome:string, order:?Order, skipped:array<int,string>, redirect:string}
     */
    public function rebuildFromSnapshot(CartRecovery $recovery): array
    {
        $result = $this->addLines($recovery);
        $order = $result['order'];
        if ($order instanceof Order && $order->exists() && $recovery->isInDB()) {
            $this->moveTo($recovery, $order);
        }

        return [
            'outcome' => $result['restored'] > 0 ? 'rebuilt' : 'empty',
            'order' => ($order instanceof Order && $order->exists()) ? $order : ShoppingCart::singleton()->current(),
            'restored' => $result['restored'],
            'skipped' => $result['skipped'],
            'redirect' => $this->cartLink(),
        ];
    }

    /**
     * Add the lines of the snapshot to the visitor's cart at current price/stock, with what was chosen: never the name,
     * addresses or anything else of the customer. Returns how many were added, the titles skipped and the cart.
     *
     * @return array{restored:int, skipped:array<int,string>, order:?Order}
     */
    private function addLines(CartRecovery $recovery): array
    {
        self::ensureRequest();

        $cart = ShoppingCart::singleton();
        $restored = 0;
        $skipped = [];
        $order = null;

        foreach ($recovery->getSnapshot()['Items'] ?? [] as $line) {
            if (!is_array($line)) {
                continue;
            }
            $title = (string) ($line['Title'] ?? '');
            $qty = max(1, (int) ($line['Quantity'] ?? 1));
            $buyable = $this->resolveBuyable((string) ($line['BuyableClass'] ?? ''), (int) ($line['BuyableID'] ?? 0));

            if (!$buyable instanceof Buyable || !$this->isPurchasable($buyable, $qty)) {
                $skipped[] = $title;
                continue;
            }

            $chosen = (array) ($line['Options'] ?? []);
            $options = $chosen;
            if (isset($line['QuantityDecimal'])) {
                $options['quantitydecimal'] = $line['QuantityDecimal'];
            }
            $this->extend('updateRebuildOptions', $options, $line);
            if (isset($line['Personalisation']) && class_exists(PersonalisationService::class)) {
                PersonalisationService::stash(
                    (string) ($chosen['PersonalisationHash'] ?? ''),
                    (string) $line['Personalisation']
                );
            }

            // The cart puts these in a query as they are, and a customer can have typed them.
            $escaped = array_map(
                static fn (mixed $value): mixed => is_string($value) ? Convert::raw2sql($value) : $value,
                $options
            );
            $added = $cart->add($buyable, $qty, $escaped);
            if ($added instanceof OrderItem) {
                if ($escaped !== $options) {
                    $added->update(array_intersect_key($options, $chosen));
                    $added->write();
                }
                $restored++;
                $order = $added->Order();
            } else {
                $skipped[] = $title;
            }
        }

        return [
            'restored' => $restored,
            'skipped' => $skipped,
            'order' => ($order instanceof Order && $order->exists()) ? $order : null,
        ];
    }

    private function moveTo(CartRecovery $recovery, Order $order): void
    {
        $recovery->OrderID = (int) $order->ID;
        $recovery->write();

        // The items went into a cart that the visitor already had. One cart, one series of emails.
        $others = CartRecovery::get()
            ->filter(['OrderID' => (int) $order->ID, 'Status' => CartRecovery::STATUS_ACTIVE])
            ->exclude('ID', (int) $recovery->ID);
        foreach ($others->toArray() as $other) {
            $other->markCompleted();
            $other->write();
        }
    }

    /**
     * Unsubscribe by the key in an unsubscribe link, or by the token (the links in emails up to 1.0.0). It is the
     * address that is unsubscribed ({@see isUnsubscribed()}), not only this cart, and it works after the last email
     * too. It withdraws the permission: the row says when, and the tick box of the cart is no longer ticked.
     */
    public function unsubscribeByToken(string $token): ?CartRecovery
    {
        $token = trim($token);
        $recovery = $token === ''
            ? null
            : CartRecovery::get()->filterAny(['UnsubscribeKey' => $token, 'Token' => $token])->first();
        if (!$recovery) {
            return null;
        }
        $email = (string) $recovery->Email;
        $earlier = $this->unsubscribedRows($email)->first();
        if ($earlier instanceof CartRecovery) {
            return $earlier;
        }
        if ($recovery->Status === CartRecovery::STATUS_RECOVERED) {
            // That one stays in the report of recovered carts.
            $recovery = CartRecovery::create();
            $recovery->Email = $email;
            $recovery->Source = 'unsubscribe';
        }
        $recovery->markUnsubscribed();
        $recovery->write();
        $this->untick($recovery->Order());

        return $recovery;
    }

    /**
     * Take the tick of the tick box off a cart, without changing anything else (the moment it was last changed counts
     * for the emails).
     */
    private function untick(Order $order): void
    {
        if (!$order->exists() || !$order->IsCart() || !$order->getField('CartReminderConsentAt')) {
            return;
        }
        SQLUpdate::create(
            sprintf('"%s"', Order::getSchema()->tableForField(Order::class, 'CartReminderConsentAt')),
            ['"CartReminderConsentAt"' => null, '"CartReminderConsentText"' => null],
            ['"ID"' => (int) $order->ID]
        )->execute();
    }

    /**
     * Look up a resume-able recovery by its token. Ordered, stopped and unsubscribed rows have a nulled token, so a
     * non-empty token never resolves one of those.
     */
    public function byToken(string $token): ?CartRecovery
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        return CartRecovery::get()->filter('Token', $token)->first();
    }

    /**
     * Prune terminal rows past the retention window. Of who unsubscribed only the cart goes: without the address we
     * would email them again. Of an email sent on what the address agreed to, what it agreed to stays for
     * consent_proof_days after sending, without the cart: the shop has to be able to show it. Returns the number
     * deleted.
     */
    public function pruneExpired(): int
    {
        $days = (int) static::config()->get('retention_days');
        if ($days <= 0) {
            return 0;
        }
        $now = DBDatetime::now()->getTimestamp();
        $cutoff = date('Y-m-d H:i:s', $now - $days * 86400);
        $proofFrom = date('Y-m-d H:i:s', $now - max(0, (int) static::config()->get('consent_proof_days')) * 86400);
        $agreed = [self::CONSENT_CHECKOUT, self::CONSENT_NEWSLETTER];

        $stale = CartRecovery::get()
            ->exclude('Status', [CartRecovery::STATUS_ACTIVE, CartRecovery::STATUS_UNSUBSCRIBED])
            ->filter('LastEdited:LessThan', $cutoff);

        $count = 0;
        $deletable = $stale->filterAny([
            'ConsentSource' => null,
            'ConsentSource:not' => $agreed,
            'LastSentAt' => null,
            'LastSentAt:LessThan' => $proofFrom,
        ]);
        foreach ($deletable->toArray() as $recovery) {
            $recovery->delete();
            $count++;
        }

        $proof = $stale->filter(['ConsentSource' => $agreed, 'LastSentAt:GreaterThanOrEqual' => $proofFrom])
            ->filterAny(['CartData:not' => null, 'Token:not' => null]);
        $unsubscribed = CartRecovery::get()
            ->filter(['Status' => CartRecovery::STATUS_UNSUBSCRIBED, 'LastEdited:LessThan' => $cutoff])
            ->exclude('CartData', null);
        foreach (array_merge($proof->toArray(), $unsubscribed->toArray()) as $recovery) {
            $recovery->CartData = null;
            $recovery->OrderID = 0;
            $recovery->RestoredOrderID = 0;
            $recovery->MemberID = 0;
            $recovery->setField('Token', null);
            $recovery->write();
        }

        return $count;
    }

    /**
     * Send the recovery email for one step. Logs it and returns false (without throwing) when sending fails. Stamps the
     * notification-log key + order headers.
     */
    public function sendRecoveryEmail(CartRecovery $recovery, int $stepIndex): bool
    {
        try {
            $this->buildRecoveryEmail($recovery, $stepIndex)->send();

            return true;
        } catch (\Throwable $error) {
            self::logError(sprintf('The email for cart recovery #%d could not be sent', $recovery->ID), $error);

            return false;
        }
    }

    /**
     * Build the recovery {@link Email} for one step — templates, data, sender identity, subject, and the
     * notification-log header stamps. Separated from the send so the composition (notably the header stamps) is
     * unit-testable.
     */
    public function buildRecoveryEmail(CartRecovery $recovery, int $stepIndex): Email
    {
        $email = Email::create()
            ->setHTMLTemplate('SilverShop\\AbandonedCart\\Email\\CartRecoveryEmail')
            ->setPlainTemplate('SilverShop\\AbandonedCart\\Email\\CartRecoveryEmailPlain')
            ->setData($this->emailData($recovery, $stepIndex))
            ->setTo($recovery->Email)
            ->setFrom($this->senderEmail(), $this->senderName())
            ->setSubject($this->subjectForStep($recovery, $stepIndex));

        // notification-log contract (soft dep): stamp an exact key + order attribution. These are the literal
        // header names NotificationCapture reads; referencing them as strings keeps notification-log optional.
        $headers = $email->getHeaders();
        $headers->addTextHeader('X-SilverShop-Notification-Key', 'cart.recovery');
        $headers->addTextHeader('X-SilverShop-Order-ID', (string) (int) $recovery->OrderID);

        return $email;
    }

    /**
     * Shared template data for the recovery email.
     */
    public function emailData(CartRecovery $recovery, int $stepIndex): ArrayData
    {
        $data = ArrayData::create([
            'ShopName' => $this->senderName(),
            'Email' => $recovery->Email,
            'ResumeLink' => $recovery->ResumeLink(),
            'UnsubscribeLink' => $recovery->UnsubscribeLink(),
            'Items' => $recovery->CartItems(),
            'ItemCount' => $recovery->getItemCount(),
            'CartTotal' => $recovery->getCartTotal(),
            'Step' => $stepIndex,
            'StepNumber' => $stepIndex + 1,
            // Why the customer gets it: 'checkout' (the tick box), 'newsletter' or 'legitimate_interest'.
            'ConsentSource' => (string) $recovery->ConsentSource,
        ]);
        $this->extend('updateEmailData', $data, $recovery, $stepIndex);

        return $data;
    }

    /**
     * Per-step subject line (gentle nudge → reminder → last call), falling back to the first-step copy.
     */
    public function subjectForStep(CartRecovery $recovery, int $stepIndex): string
    {
        return match ($stepIndex) {
            0 => _t(self::class . '.Subject1', 'You left something in your cart'),
            1 => _t(self::class . '.Subject2', 'Still thinking it over? Your cart is waiting'),
            default => _t(self::class . '.Subject3', 'Your cart is waiting — complete your order'),
        };
    }

    public function senderEmail(): string
    {
        $configured = (string) static::config()->get('from_email');
        if ($configured) {
            return $configured;
        }

        $siteConfig = SiteConfig::current_site_config();
        if ($siteConfig->hasField('ContactEmail') && $siteConfig->ContactEmail) {
            return (string) $siteConfig->ContactEmail;
        }

        $admin = Email::config()->get('admin_email');
        if (is_array($admin)) {
            $admin = array_key_first($admin) ?: '';
        }

        return $admin ?: ('no-reply@' . (parse_url(Director::absoluteBaseURL(), PHP_URL_HOST) ?: 'example.com'));
    }

    public function senderName(): string
    {
        $siteConfig = SiteConfig::current_site_config();
        if ($siteConfig->hasMethod('StoreProfileName')) {
            $name = $siteConfig->StoreProfileName();
            if ($name) {
                return (string) $name;
            }
        }

        return (string) $siteConfig->Title;
    }

    /**
     * The shop's cart page link (fallback: the site root).
     */
    public function cartLink(): string
    {
        if (class_exists(CartPage::class)) {
            try {
                $link = (string) CartPage::find_link();
                if ($link !== '') {
                    return $link;
                }
            } catch (\Throwable) {
                // A missing/misconfigured cart page must never break the recovery redirect — fall back to home.
            }
        }

        return Director::baseURL();
    }

    /**
     * The link to an already-placed order (checkout/order for a guest, account/order for a member).
     */
    protected function orderLink(Order $order): string
    {
        try {
            $link = (string) $order->Link();
            if ($link !== '') {
                return $link;
            }
        } catch (\Throwable) {
            // Fall back to home if the order/checkout page link cannot be resolved.
        }

        return Director::baseURL();
    }

    /**
     * Resolve a snapshot line's buyable polymorph to a live, existing Buyable, or null.
     */
    protected function resolveBuyable(string $class, int $id): ?Buyable
    {
        if ($class === '' || $id < 1 || !is_subclass_of($class, DataObject::class)) {
            return null;
        }
        $record = $class::get()->byID($id);

        return ($record instanceof Buyable && $record->exists()) ? $record : null;
    }

    /**
     * Whether a buyable can currently be purchased at the requested quantity (published + canPurchase gate). Of a
     * variation the product has to be there too: it has no page of its own.
     */
    protected function isPurchasable(Buyable $buyable, int $quantity): bool
    {
        // Launder to mixed so the optional Versioned isPublished() (not on the Buyable interface), reached via
        // hasMethod()/__call, analyses cleanly — mirrors silvershop-suite/stock-alerts' StockAlertService::asDynamic().
        $dynamic = $this->asDynamic($buyable);
        if ($dynamic->hasMethod('isPublished') && !$dynamic->isPublished()) {
            return false;
        }
        if ($buyable instanceof Variation && !$buyable->Product()?->exists()) {
            return false;
        }

        return $buyable->canPurchase(Security::getCurrentUser(), $quantity);
    }

    /**
     * Launder a buyable to mixed so its optional Versioned/Extensible methods (hasMethod, isPublished), reached via
     * __call, analyse cleanly whether or not the concrete type declares them.
     *
     * @param mixed $buyable
     * @return mixed
     */
    protected function asDynamic($buyable)
    {
        return $buyable;
    }

    /**
     * Do something the way the customer of a cart would get it on the website, whoever runs it: with a request ({@see
     * withRequest()}), on the live site (tasks and jobs started in the browser work with drafts), with the prices of
     * that customer and not of who started the task, and with the cart as the current one, but only to look at ({@see
     * ReadOnlyCart}).
     */
    protected function asCustomer(?Order $order, callable $callback): mixed
    {
        $order = $order?->exists() ? $order : null;
        $member = $order?->Member();

        return self::withRequest(static fn (): mixed => Versioned::withVersionedMode(
            static function () use ($order, $member, $callback): mixed {
                Versioned::set_stage(Versioned::LIVE);
                self::forgetStock();
                $cart = ShoppingCart::singleton();
                Injector::inst()->registerService(ReadOnlyCart::create($order), ShoppingCart::class);
                try {
                    return Member::actAs($member?->exists() ? $member : null, $callback);
                } finally {
                    Injector::inst()->registerService($cart, ShoppingCart::class);
                }
            }
        ));
    }

    /**
     * Do something that needs a request, also where there is none. On the command line (a cron job) asking for a price
     * throws without one: silvershop/core looks in the session for the currency, and modules such as
     * silvershop/discounts can look there too. Everything is as it was afterwards, for the other jobs in the same run.
     */
    public static function withRequest(callable $callback): mixed
    {
        $injector = Injector::inst();
        $current = $injector->has(HTTPRequest::class) ? $injector->get(HTTPRequest::class) : null;
        if (!Director::is_cli() || Controller::curr() || ($current instanceof HTTPRequest && $current->hasSession())) {
            return $callback();
        }

        $request = new HTTPRequest('GET', '/');
        $request->setSession(new Session([]));
        $injector->registerService($request, HTTPRequest::class);
        try {
            return $callback();
        } finally {
            if ($current) {
                $injector->registerService($current, HTTPRequest::class);
            } else {
                $injector->unregisterNamedObject(HTTPRequest::class);
            }
        }
    }

    /**
     * Let silvershop/stock read the stock again. It remembers what it read for the whole request, and a queue that
     * handles many jobs is one long request.
     */
    private static function forgetStock(): void
    {
        /** @var string $stock only suggested */
        $stock = 'SilverShop\Stock\Extensions\ProductStockExtension';
        if (method_exists($stock, 'flushStockCache')) {
            $stock::flushStockCache();
        }
    }

    /**
     * To the site's log (and, from a queued job, to its messages in the CMS). Without the customer's address.
     */
    public static function logError(string $message, ?\Throwable $error = null): void
    {
        Injector::inst()->get(LoggerInterface::class)->error(
            'Abandoned carts: ' . $message . ($error ? ': ' . $error->getMessage() : ''),
            $error ? ['exception' => $error] : []
        );
    }

    /**
     * Ensure a current HTTPRequest is registered, and leave it there: for a command that is only about these carts.
     * Anything else uses {@see withRequest()}. A no-op in a web context.
     */
    public static function ensureRequest(): void
    {
        if (!Director::is_cli()) {
            return;
        }
        try {
            $request = new HTTPRequest('GET', '/');
            $request->setSession(new Session([]));
            Injector::inst()->registerService($request, HTTPRequest::class);
        } catch (\Throwable) {
            // Best-effort — the per-line add() still guards its own calls.
        }
    }
}
