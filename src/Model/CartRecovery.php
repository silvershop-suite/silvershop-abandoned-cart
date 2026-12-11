<?php

declare(strict_types=1);

namespace SilverShop\AbandonedCart\Model;

use SilverShop\AbandonedCart\Job\ScanAbandonedCartsJob;
use SilverShop\AbandonedCart\Service\CartRecoveryService;
use SilverShop\Model\Order;
use SilverShop\ORM\FieldType\ShopCurrency;
use SilverStripe\Control\Director;
use SilverStripe\Forms\FieldList;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;

/**
 * One abandoned cart's recovery record: a tokenised, self-contained snapshot of a {@link Order} that was left in
 * `Cart` status, so the shop can email the customer a one-click "return to your cart" link and restore the cart even
 * after core's {@link \SilverShop\Tasks\CartCleanupTask} has deleted the live order.
 *
 * The row is deliberately self-contained (the §3 snapshot decision): it keeps the recipient {@link $Email} and a JSON
 * {@link $CartData} snapshot of the cart's reconstructable identity (per line: BuyableClass/BuyableID/Quantity and
 * what was chosen, plus title/price for display), captured at scan time and brought up to date before every email.
 * Recovery therefore never depends on the ephemeral Cart order surviving — a deleted cart is rebuilt from the snapshot
 * at current prices/stock.
 *
 * It borrows {@link \SilverShop\StockAlerts\Model\StockAlert}'s idioms: a unique {@link $Token}
 * (`bin2hex(random_bytes(16))`) backing the one-click resume link, and email masking on any display surface.
 * Lifecycle: Active → (Recovered | Unsubscribed | Stopped | Completed | Failed). Recovered, Unsubscribed and Stopped
 * null the token immediately (killing the live resume link). After the last email (Completed) or a given-up one
 * (Failed) the customer can still come back with it, until the row is pruned after a retention window. Who
 * unsubscribed is remembered.
 *
 * The row also keeps why the customer may be emailed ({@link $ConsentSource}): the tick box in the checkout, with
 * when it was ticked and the text that was shown, a newsletter opt-in, or the shop's legitimate interest. An
 * unsubscribe withdraws it ({@link $ConsentWithdrawnAt}). A series that ends early says why ({@link $StopReason}).
 *
 * @property string $Token
 * @property ?string $UnsubscribeKey
 * @property string $Email
 * @property ?string $CartData
 * @property string $Status
 * @property int $LastStepSent
 * @property ?string $LastSentAt
 * @property int $SendAttempts
 * @property ?string $SendAfter
 * @property ?string $ClickedAt
 * @property ?string $RecoveredAt
 * @property float $RecoveredValue
 * @property string $Source
 * @property ?string $ConsentSource
 * @property ?string $ConsentAt
 * @property ?string $ConsentText
 * @property ?string $ConsentWithdrawnAt
 * @property ?string $StopReason
 * @property int $OrderID
 * @property int $RestoredOrderID
 * @property int $MemberID
 * @method Order Order()
 * @method Order RestoredOrder()
 * @method Member Member()
 */
class CartRecovery extends DataObject
{
    public const STATUS_ACTIVE = 'Active';

    public const STATUS_RECOVERED = 'Recovered';

    public const STATUS_UNSUBSCRIBED = 'Unsubscribed';

    public const STATUS_STOPPED = 'Stopped';

    public const STATUS_COMPLETED = 'Completed';

    /**
     * An email could not be sent, however often it was tried.
     */
    public const STATUS_FAILED = 'Failed';

    /**
     * In these the link in the emails brings the cart back, and an order that comes out of it counts as recovered.
     */
    public const RESUMABLE_STATUSES = [self::STATUS_ACTIVE, self::STATUS_COMPLETED, self::STATUS_FAILED];

    /**
     * Sentinel for {@link $LastStepSent} meaning "no step sent yet" (step indexes are 0-based).
     */
    public const STEP_NONE = -1;

    /**
     * Why a series ended early ({@link $StopReason}).
     */
    public const STOP_PLACED = 'placed';

    public const STOP_EMPTIED = 'emptied';

    public const STOP_NO_CONSENT = 'no-consent';

    public const STOP_UNSUBSCRIBED = 'unsubscribed';

    public const STOP_NEWSLETTER_OPT_OUT = 'newsletter-opt-out';

    public const STOP_ORDERED = 'ordered';

    public const STOP_NEWER_CART = 'newer-cart';

    private static string $table_name = 'SilverShop_CartRecovery';

    private static string $singular_name = 'Cart recovery';

    private static string $plural_name = 'Cart recoveries';

    /**
     * Mask the recipient's address (m•••@example.com) wherever it is shown back on an admin/report surface. The
     * real {@link $Email} is always used internally for sending; this is display-only privacy hardening. Default on.
     */
    private static bool $mask_displayed_email = true;

    private static array $db = [
        // Plain Varchar (not DBEmail) so a snapshot write never trips SS6's email FieldValidator.
        'Email' => 'Varchar(254)',
        // JSON snapshot of the cart's reconstructable identity (see CartRecoveryService::captureSnapshot()).
        'CartData' => 'Text',
        'Status' => "Enum('Active,Recovered,Unsubscribed,Stopped,Completed,Failed','Active')",
        // 0-based index of the last recovery step emailed; -1 = none sent yet.
        'LastStepSent' => 'Int',
        'LastSentAt' => 'Datetime',
        // How often sending the next step was tried, and the moment before which nobody may try (again).
        'SendAttempts' => 'Int',
        'SendAfter' => 'Datetime',
        'ClickedAt' => 'Datetime',
        'RecoveredAt' => 'Datetime',
        // ShopCurrency so Nice() renders the shop's currency on the report (plain DBCurrency defaults to $).
        'RecoveredValue' => ShopCurrency::class . '(19,4)',
        'Token' => 'Varchar(64)',
        // For the unsubscribe link. Unlike the token it stays, so that link works in every email.
        'UnsubscribeKey' => 'Varchar(64)',
        'Source' => 'Varchar(50)',
        // Why this address may get the emails: 'checkout' (the tick box), 'newsletter' or 'legitimate_interest'.
        'ConsentSource' => 'Varchar(30)',
        // When it was given, and for the tick box the text the customer saw: so the shop can show it.
        'ConsentAt' => 'Datetime',
        'ConsentText' => 'Text',
        // When it was taken back with the unsubscribe link.
        'ConsentWithdrawnAt' => 'Datetime',
        // Why the series ended before the last email (see the STOP_ constants).
        'StopReason' => 'Varchar(30)',
    ];

    private static array $has_one = [
        'Order' => Order::class,
        // The cart somebody else got from the link: the products only (see CartRecoveryService::resume()).
        'RestoredOrder' => Order::class,
        // The customer's account, when the cart had one: one series per customer counts by it too.
        'Member' => Member::class,
    ];

    private static array $indexes = [
        'Token' => ['type' => 'unique', 'columns' => ['Token']],
        'UnsubscribeKey' => ['type' => 'unique', 'columns' => ['UnsubscribeKey']],
        // Has this address unsubscribed?
        'EmailStatus' => ['type' => 'index', 'columns' => ['Email', 'Status']],
        // Attribution lookup on placement: "the recovery row for this order".
        'OrderStatus' => ['type' => 'index', 'columns' => ['OrderID', 'Status']],
        'RestoredOrderStatus' => ['type' => 'index', 'columns' => ['RestoredOrderID', 'Status']],
        'MemberStatus' => ['type' => 'index', 'columns' => ['MemberID', 'Status']],
        'Status' => ['type' => 'index', 'columns' => ['Status']],
    ];

    private static string $default_sort = 'Created DESC';

    private static array $summary_fields = [
        'DisplayEmail' => 'Email',
        'Status' => 'Status',
        'ItemCount' => 'Items',
        'CartTotal' => 'Cart value',
        'LastSentAt.Nice' => 'Last sent',
        'RecoveredValue' => 'Recovered value',
        'Created.Nice' => 'Captured',
    ];

    private static array $searchable_fields = [
        'Email',
        'Status',
    ];

    public function getCMSFields(): FieldList
    {
        $fields = parent::getCMSFields();
        // What the customer agreed to, and why the emails stopped, is shown as it was kept: not to be edited.
        foreach (['ConsentSource', 'ConsentAt', 'ConsentText', 'ConsentWithdrawnAt', 'StopReason'] as $name) {
            if ($fields->dataFieldByName($name)) {
                $fields->makeFieldReadonly($name);
            }
        }

        return $fields;
    }

    /**
     * Up to 1.0.0 the repeating scan stopped after one round. Start it again where that happened.
     */
    public function requireDefaultRecords(): void
    {
        parent::requireDefaultRecords();

        if (static::class !== self::class) {
            return;
        }
        try {
            if (ScanAbandonedCartsJob::restartIfStopped()) {
                DB::alteration_message('Abandoned carts: repeating scan planned again', 'created');
            }
        } catch (\Throwable $error) {
            CartRecoveryService::logError('The repeating scan could not be planned', $error);
        }
    }

    protected function onBeforeWrite(): void
    {
        parent::onBeforeWrite();

        if (!$this->Status) {
            $this->Status = self::STATUS_ACTIVE;
        }
        // Default the step sentinel on a brand-new row only (an explicit 0+ must survive).
        if (!$this->isInDB() && $this->getField('LastStepSent') === null) {
            $this->LastStepSent = self::STEP_NONE;
        }
        // Mint a token for an active row that lacks one; never re-mint for a terminal row (whose token was
        // nulled on purpose), so a resurrected write can't bring the resume link back from the dead.
        if (!$this->Token && !$this->isTerminal()) {
            $this->Token = bin2hex(random_bytes(16));
        }
        if (!$this->UnsubscribeKey) {
            $this->UnsubscribeKey = bin2hex(random_bytes(16));
        }
        $this->Email = trim(mb_strtolower((string) $this->Email));
    }

    /**
     * Absolute one-click URL that restores this cart into the visitor's session.
     */
    public function ResumeLink(): string
    {
        return Director::absoluteURL('cart-recovery/resume/' . $this->Token);
    }

    /**
     * Absolute one-click URL that unsubscribes this address (suppresses all further mail, about any cart).
     */
    public function UnsubscribeLink(): string
    {
        return Director::absoluteURL('cart-recovery/unsubscribe/' . ($this->UnsubscribeKey ?: $this->Token));
    }

    public function isActive(): bool
    {
        return $this->Status === self::STATUS_ACTIVE;
    }

    public function isTerminal(): bool
    {
        return in_array($this->Status, [
            self::STATUS_RECOVERED,
            self::STATUS_UNSUBSCRIBED,
            self::STATUS_STOPPED,
            self::STATUS_COMPLETED,
            self::STATUS_FAILED,
        ], true);
    }

    /**
     * Mark this recovery converted: a placed order attributed to the recovery click. Stamps the recovered value
     * and kills the token. Caller writes.
     */
    public function markRecovered(float $value): void
    {
        $this->Status = self::STATUS_RECOVERED;
        $this->RecoveredAt = DBDatetime::now()->getValue();
        $this->RecoveredValue = $value;
        $this->setField('Token', null);
    }

    /**
     * Mark unsubscribed (one-click). Terminal; kills the token. Caller writes.
     */
    public function markUnsubscribed(): void
    {
        $this->Status = self::STATUS_UNSUBSCRIBED;
        $this->setField('Token', null);
        // Whatever the address agreed to, it is taken back now.
        if (!$this->ConsentWithdrawnAt) {
            $this->ConsentWithdrawnAt = DBDatetime::now()->getValue();
        }
    }

    /**
     * Mark stopped — the cart was placed-without-click, emptied, or consent was withdrawn, the customer ordered
     * otherwise or has a newer cart. Terminal; kills the token. Caller writes.
     *
     * @param string $reason one of the STOP_ constants
     */
    public function markStopped(string $reason = ''): void
    {
        $this->Status = self::STATUS_STOPPED;
        $this->setField('Token', null);
        if ($reason !== '') {
            $this->StopReason = $reason;
        }
    }

    /**
     * Mark the whole sequence sent with no conversion. Terminal, but the token stays: the customer may only open the
     * last email days later. Caller writes.
     */
    public function markCompleted(): void
    {
        $this->Status = self::STATUS_COMPLETED;
    }

    /**
     * Mark given up: an email could not be sent. Terminal; the links in earlier emails keep working. Caller writes.
     */
    public function markFailed(): void
    {
        $this->Status = self::STATUS_FAILED;
        $this->SendAfter = null;
    }

    /**
     * Stamp the first resume click (for attribution). Caller writes. No-op once already stamped.
     */
    public function markClicked(): void
    {
        if (!$this->ClickedAt) {
            $this->ClickedAt = DBDatetime::now()->getValue();
        }
    }

    /**
     * The decoded cart snapshot as an associative array (empty on absent/corrupt JSON).
     *
     * @return array<string, mixed>
     */
    public function getSnapshot(): array
    {
        $json = (string) $this->getField('CartData');
        if ($json === '') {
            return [];
        }
        $data = json_decode($json, true);

        return is_array($data) ? $data : [];
    }

    /**
     * The snapshot line items as an {@link ArrayList} of {@link ArrayData} for the recovery email template: Title (for
     * a variation "T-shirt (Size:M)"), Details (a list with a Text each: what is in a bundle, an engraving), Quantity,
     * QuantityText ("2", "2,375 m²"), and a ShopCurrency UnitPrice and LineTotal. Without what can't be ordered at the
     * moment.
     */
    public function CartItems(): ArrayList
    {
        $list = ArrayList::create();
        foreach ($this->availableLines() as $line) {
            $qty = self::lineQuantity($line);
            $unit = (float) ($line['UnitPrice'] ?? 0);
            $details = ArrayList::create();
            foreach ((array) ($line['Details'] ?? []) as $detail) {
                $details->push(ArrayData::create(['Text' => (string) $detail]));
            }
            $list->push(ArrayData::create([
                'Title' => (string) ($line['Title'] ?? ''),
                'Details' => $details,
                'Quantity' => $qty,
                'QuantityText' => (string) ($line['QuantityText'] ?? $qty),
                'UnitPrice' => ShopCurrency::create()->setValue($unit),
                'LineTotal' => ShopCurrency::create()->setValue((float) ($line['LineTotal'] ?? $unit * $qty)),
            ]));
        }

        return $list;
    }

    /**
     * Total number of units across the snapshot lines. Something sold by measure (2.5 m²) is one.
     */
    public function getItemCount(): int
    {
        $count = 0;
        foreach ($this->availableLines() as $line) {
            $count += isset($line['QuantityDecimal']) ? 1 : (int) ($line['Quantity'] ?? 0);
        }

        return $count;
    }

    /**
     * How many of it: 2, or 2.375 for something sold by measure.
     *
     * @param array<string, mixed> $line
     */
    public static function lineQuantity(array $line): int|float
    {
        return isset($line['QuantityDecimal']) ? (float) $line['QuantityDecimal'] : (int) ($line['Quantity'] ?? 0);
    }

    /**
     * The lines of the snapshot that could be ordered when it was made.
     *
     * @return list<array<string, mixed>>
     */
    private function availableLines(): array
    {
        $lines = $this->getSnapshot()['Items'] ?? [];

        return array_values(array_filter(
            is_array($lines) ? $lines : [],
            static fn (mixed $line): bool => is_array($line) && empty($line['Unavailable'])
        ));
    }

    /**
     * The snapshot cart total as a ShopCurrency field (renders the shop currency via Nice()).
     */
    public function getCartTotal(): ShopCurrency
    {
        return ShopCurrency::create()->setValue((float) ($this->getSnapshot()['Total'] ?? 0));
    }

    /**
     * The moment the cart was last edited before abandonment (the fixed baseline for the step schedule),
     * read from the snapshot; falls back to the row's own Created.
     */
    public function getAbandonedAt(): string
    {
        $at = (string) ($this->getSnapshot()['AbandonedAt'] ?? '');

        return $at !== '' ? $at : (string) $this->Created;
    }

    /**
     * The address to show on an admin/report surface — masked (m•••@example.com) when {@link $mask_displayed_email}
     * is on (default), the full address otherwise.
     */
    public function getDisplayEmail(): string
    {
        return (bool) static::config()->get('mask_displayed_email')
            ? self::maskEmail((string) $this->Email)
            : (string) $this->Email;
    }

    /**
     * Mask an email's local part to its first character (m•••@example.com).
     */
    public static function maskEmail(string $email): string
    {
        $email = trim($email);
        $at = strpos($email, '@');
        if ($at === false || $at === 0) {
            return $email === '' ? '' : '•••';
        }

        return mb_substr($email, 0, 1) . '•••' . substr($email, $at);
    }

    /**
     * Why the series ended early, in words, or '' when it didn't.
     */
    public function getStopReasonNice(): string
    {
        return match ((string) $this->StopReason) {
            '' => '',
            self::STOP_PLACED => _t(self::class . '.StopPlaced', 'The cart was ordered'),
            self::STOP_EMPTIED => _t(self::class . '.StopEmptied', 'The cart was emptied'),
            self::STOP_NO_CONSENT => _t(self::class . '.StopNoConsent', 'No permission to email'),
            self::STOP_UNSUBSCRIBED => _t(self::class . '.StopUnsubscribed', 'The address unsubscribed'),
            self::STOP_NEWSLETTER_OPT_OUT => _t(
                self::class . '.StopNewsletterOptOut',
                'The address left the newsletter'
            ),
            self::STOP_ORDERED => _t(self::class . '.StopOrdered', 'The customer ordered since'),
            self::STOP_NEWER_CART => _t(self::class . '.StopNewerCart', 'The customer has a newer cart'),
            default => (string) $this->StopReason,
        };
    }

    public function getStatusNice(): string
    {
        return match ($this->Status) {
            self::STATUS_ACTIVE => _t(self::class . '.StatusActive', 'Active'),
            self::STATUS_RECOVERED => _t(self::class . '.StatusRecovered', 'Recovered'),
            self::STATUS_UNSUBSCRIBED => _t(self::class . '.StatusUnsubscribed', 'Unsubscribed'),
            self::STATUS_STOPPED => _t(self::class . '.StatusStopped', 'Stopped'),
            self::STATUS_COMPLETED => _t(self::class . '.StatusCompleted', 'Completed'),
            self::STATUS_FAILED => _t(self::class . '.StatusFailed', 'Could not be sent'),
            default => (string) $this->Status,
        };
    }

    public function canView($member = null): bool
    {
        return $this->canModerate($member);
    }

    public function canEdit($member = null): bool
    {
        return $this->canModerate($member);
    }

    public function canCreate($member = null, $context = []): bool
    {
        return $this->canModerate($member);
    }

    public function canDelete($member = null): bool
    {
        return $this->canModerate($member);
    }

    public function canModerate(?Member $member = null): bool
    {
        return Permission::check('CMS_ACCESS_SilverShop\AbandonedCart\Admin\AbandonedCartAdmin', 'any', $member)
            || Permission::check('ADMIN', 'any', $member);
    }
}
