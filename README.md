# silvershop-suite/abandoned-cart

Abandoned-cart recovery for [SilverShop](https://github.com/silvershop/silvershop-core). It detects carts left
behind, sends a short, timed recovery-email sequence, and restores the cart from a one-click tokenised link — with a
**self-contained snapshot** so recovery works even after a cart is cleaned up.

Native and out-of-the-box: no ESP account required. Every scheduled send is visible and auditable in
`QueuedJobAdmin`, every email can be logged by `silvershop-suite/notification-log`, and recovered revenue is reported in the
CMS.

## Requirements

- `silverstripe/framework ^6.0`
- `silvershop/core ^6.2` — provides the shared email shell (`OrderEmailHeader` / `OrderEmailFooter`) the recovery
  email wraps itself in.
- `symbiote/silverstripe-queuedjobs ^6.0` — all scheduling is queued jobs, not opaque OS cron.

PHP 8.3 / 8.4.

## Install

```bash
composer require silvershop-suite/abandoned-cart
```

Then `vendor/bin/sake db:build --flush` (or `dev/build?flush=1`). No customer gets an email until you start the recurring
scan, once:

```bash
vendor/bin/sake tasks:SendAbandonedCartRecoveryTask --schedule
```

The first scan also finds the carts that were left in the 14 days before it (`max_age_mins`), as far as their
customers agreed to the emails (see [Permission](#permission-gdpr-and-eprivacy)).

The emails go through the queue of `symbiote/silverstripe-queuedjobs`, so a live site needs its cron job, as the user of
the web server:

```
* * * * * cd /path/to/site && vendor/bin/sake tasks:ProcessJobQueueTask
```

From then on the scan plans itself, and a database build starts it again should it ever have stopped. To stop the emails,
pause or cancel it under **Jobs** in the CMS. Set `SS_BASE_URL` in `.env` (for the links in the emails) and `SS_ERROR_LOG`
(for what goes wrong).

On a site without that cron job, let this one do everything, and don't use `--schedule`:

```
*/15 * * * * cd /path/to/site && vendor/bin/sake tasks:SendAbandonedCartRecoveryTask --run
```

Without `--run` the task only lists what is due.

## How it works

1. **Detection.** A cart in SilverShop *is* an `Order` with `Status = 'Cart'`. The recurring
   `ScanAbandonedCartsJob` finds carts whose `LastEdited` is older than the first step delay (and newer than a
   `max_age_mins` floor), that have at least one line item and a known customer email
   (`Order::getLatestEmail()` — a member's address, or a guest's once they entered it at checkout), and whose
   customer may get the emails ([Permission](#permission-gdpr-and-eprivacy)). Nothing is kept about the others.

2. **Snapshot.** For each newly-eligible cart a `CartRecovery` row is written with a unique token, the recipient
   email, and a **JSON snapshot** of the cart's reconstructable identity (per line: buyable class/ID, quantity, what was
   chosen with it, and title/price for display). Recovery never depends on the live cart surviving.

3. **Sequence.** Each `CartRecovery` is sent up to three recovery emails on a configurable cadence (default
   **1 h / 24 h / 72 h** after the customer last changed the cart), one per due step, via a per-cart
   `SendCartRecoveryJob`. A cart that is found late gets them just as far apart. A row is **claimed before sending**, so
   two runs at the same time never send the same email, and a step counts as sent when the mail server has taken the
   email. If that fails, it is written to the log and tried again: five times in about ten hours. After that the row is
   *Failed*. One that fails doesn't stop the others. The sequence stops (*Stopped*, with the reason in `StopReason`)
   the moment:
   - the cart is ordered or emptied;
   - the address unsubscribes, leaves the newsletter, or the permission is gone (the box unticked later);
   - the customer ordered after last changing this cart, with another cart or as a guest: by the same address (in any
     case) or the same account. That doesn't count as recovered;
   - the customer has a newer cart, by address or by account: only the newest gets reminders, one series at a time.

   A sequence that sent everything is *Completed*.

   The email is about the cart, the prices and the stock at that moment, as that customer would see them on the live
   site. It says which variation, what is in a bundle (`silvershop-suite/product-bundles`), what was engraved
   (`silvershop-suite/personalisation`) and how much of something sold by measure (`silvershop-suite/decimal-quantity`).
   What can't be ordered is left out; if that is everything, the email waits until something can.

4. **Restore.** The email's "Return to your cart" button hits `cart-recovery/resume/<token>`. An email can be
   forwarded, or sent to a mistyped address, so the link alone proves nothing:
   - **the owner** — logged in as the member the cart belongs to, or in the browser session that has the cart — gets
     the cart itself, with what they filled in at the checkout (core reprices and prunes anything no longer
     purchasable);
   - **anyone else** gets the products, quantities and choices (variation, bundle contents, engraving, measure) in a
     cart of their own, never the name, email address, addresses, phone number or account. Not the same cart either:
     whoever has that one can still fill in their details. Opened again in the same browser, that cart comes back
     instead of a second one. An order from it counts as recovered, and the emails stay about the customer's own cart;
   - when the cart itself was cleaned up, a fresh cart is rebuilt from the snapshot at **current price and stock**,
     with the same choices, skipping any product that is gone or unavailable (surfaced as "no longer available"). The
     snapshot price is display-only and is never used to sell.

   A cart that was ordered in the meantime sends its owner to the order, and anyone else to the cart page.
   `CartRecoveryService::isOwner()` and `holdsPersonalData()` (with the `personal_order_fields` setting and the
   `updateHoldsPersonalData` hook) are there for a shop's own checks.

5. **Attribution.** The resume click is stamped; when the order is subsequently placed, also after the last email, an
   `onPlaceOrder` hook marks the `CartRecovery` **Recovered** with the order value. The `RecoveredCartsReport` shows
   recovered count + value by period — the attribution core's count-only `AbandonedCartReport` lacks.

## Permission (GDPR and ePrivacy)

**By default a reminder only goes to an address that agreed** (`consent_mode: 'require_consent'`). Two ways count:

- **The tick box in the checkout**, right under the email address, unticked until the customer ticks it: "Send me a
  reminder if I don't complete the order" (nl "Stuur me een herinnering als ik de bestelling niet afrond"), with under
  it how many emails at most and that each one has an unsubscribe link. It is in core's one-page checkout, on the
  contact details step of the stepped checkout (on the summary for a member who skips that step; `checkout_step`), and
  in the checkout part of `silvershop-suite/storefront-components`.
- **A newsletter opt-in** (`silvershop-suite/newsletter`, `NewsletterConsent::has()`): a confirmed subscription with
  consent. Turn this off with `newsletter_consent: false`. A sign-up that isn't confirmed yet doesn't count.

What the customer agreed to is kept so the shop can show it: the order keeps when the box was answered, and when it was
ticked with the exact text that was shown (`CartReminderAnsweredAt`, `CartReminderConsentAt`,
`CartReminderConsentText`); the recovery row keeps where the permission came from, when, and that text
(`ConsentSource`, `ConsentAt`, `ConsentText`), also after the cart is cleaned up. In the CMS these are read-only. After
the last email the row is reduced to that (no cart, no link) and kept for `consent_proof_days` (five years) after
sending, then deleted.

**Taking it back:** unticking the box later, or the unsubscribe link in any email. The link records when
(`ConsentWithdrawnAt`), unticks the box of the cart, and suppresses the address for every cart from then on. To let
somebody who asks for it get these emails again, delete the row with the status *Unsubscribed* under **Abandoned carts**
in the CMS.

**Never, in any mode:** an address that unsubscribed from these emails, or that left the newsletter (unsubscribed,
bounced or cleaned there, and not subscribed to any of its lists). Neither after the customer ordered otherwise, and
only one series per customer at a time (see [How it works](#how-it-works)).

**Carts and rows from before this version** have nothing recorded, so under the default they get no reminders: a series
that was running stops at the next scan (`StopReason` *no-consent*).

### The old behaviour: `legitimate_interest`

```yaml
SilverShop\AbandonedCart\Service\CartRecoveryService:
  consent_mode: 'legitimate_interest'
```

As up to 1.0: every address that was entered in the checkout, and every member, gets the reminders, with an
unsubscribe link in each email. The checkout doesn't ask. Only use this after asking a lawyer; the next section is why.

### What the law says

**This is a summary to help you and your lawyer, not legal advice.** No court or regulator has ruled on reminders about
an abandoned cart as far as we know.

- **The Netherlands: Telecommunicatiewet, article 11.7.** Unsolicited electronic messages for commercial purposes need
  the recipient's prior consent, and the sender must be able to show it. The exception (the "soft opt-in"): a business
  may email its own customers about its own similar products or services when it got the address *in the context of a
  sale*, offered a free and easy way to object when collecting it, and offers it again in every message. Whether a
  checkout that was *not* completed is "a sale" is not settled. ([Staatsblad 2021, 103](https://zoek.officielebekendmakingen.nl/stb-2021-103.html);
  check the current text on wetten.overheid.nl.)
- **ACM**, the Dutch regulator, explains the rules in
  [Spam voorkomen in uw reclame](https://www.acm.nl/nl/onderwerpen/telecommunicatie/internet/regels-voor-verzenders-van-e-mailberichten/):
  consent is a deliberate choice (not a ticked-in-advance box or the terms and conditions), the sender must be able to
  prove it for up to five years after sending, and the exception is for existing customers about products related to
  their earlier purchases. Every message needs a quick, free way to unsubscribe.
- **EU Court of Justice, [C-654/23 Inteligo Media](https://curia.europa.eu/juris/liste.jsf?num=C-654/23)
  (13 November 2025)**, on the EU rule behind article 11.7 (article 13(2) of the ePrivacy Directive). The court counted
  an address from a free account that gave access to paid content as obtained "in the context of the sale of a product
  or service", and held that where this exception applies, no separate GDPR legal basis is needed for the email.
  Commentators differ on how far that reaches; it says nothing about carts that were left.
- Other countries differ: France's CNIL, for one, says an account without a purchase is not enough.

So `require_consent` rests on consent, which holds everywhere, and `legitimate_interest` on the exception (or on
legitimate interest), which may hold in one country and not in another.

## Retention / GDPR

The `CartData` snapshot and the recipient email are personal data. When the cart is ordered or emptied, the series
stops early or the customer unsubscribes, the **token is nulled immediately** (killing the live resume link). After the
last email the link keeps working. The row is deleted `retention_days` (default 30) after it ends, except:
- of who unsubscribed the cart is deleted and the address kept, because otherwise they would be emailed again;
- of an email sent on what the address agreed to, the cart and the link are deleted, and the address with what it
  agreed to is kept for `consent_proof_days` (five years) after sending. The recovery email is logged by
`silvershop-suite/notification-log` under the **Marketing** category (key `cart.recovery`), so it participates in that
module's split-retention and data-erasure flows.

## The CartCleanupTask window (now optional)

Core's `CartCleanupTask` hard-deletes `Cart` orders older than `delete_after_mins` (default 2 hours). **Because
recovery is snapshot-based, this is no longer a blocker** — a deleted cart is rebuilt from the snapshot. Raising
`CartCleanupTask.delete_after_mins` above your sequence only keeps the exact live-order fast path available longer; it
is a nice-to-have, not a prerequisite.

## Configuration

```yaml
SilverShop\AbandonedCart\Service\CartRecoveryService:
  steps: [60, 1440, 4320]        # minutes after abandonment per recovery step; your list replaces the default
  consent_mode: 'require_consent' # or 'legitimate_interest' (as up to 1.0); see Permission
  checkout_consent: true         # require_consent: the tick box in the checkout (off: only a newsletter opt-in counts)
  checkout_step: 'auto'          # stepped checkout: 'contactdetails', 'summary', '' (none); auto = contact details
  newsletter_consent: true       # require_consent: a newsletter opt-in counts as agreeing
  consent_proof_days: 1827       # keep what an address agreed to this long after sending
  personal_order_fields: []      # add fields of your orders that hold personal data (the list adds up)
  max_age_mins: 20160            # ignore carts, and emails that should have gone out, older than this; 0 is no limit
  max_per_run: 100               # cap per inline CLI pass
  max_send_attempts: 5           # how often sending one email is tried
  send_retry_mins: 15            # wait after the first failed try; each next wait is three times as long
  retention_days: 30             # delete terminal rows this long after they end
  attribute_on_place_without_click: false
  from_email: ''                 # falls back to store-profile / SiteConfig / admin email

SilverShop\AbandonedCart\Job\ScanAbandonedCartsJob:
  scan_interval_mins: 30         # the recurring scan re-queues itself this far ahead
```

## Soft dependencies

All guarded — the module works standalone and lights these up when present:

- `silvershop-suite/newsletter` — a newsletter opt-in counts as permission; an address that left the newsletter gets no
  reminders (and the v2 ESP-export seam).
- `silvershop-suite/storefront-components` — its checkout part puts the tick box with the contact details.
- `silvershop-suite/notification-log` — logs + categorises each recovery email and provides the erasure seam.
- `silvershop-suite/store-profile` — shop identity for the sender name/address.
- `silvershop-suite/order-confirmation` / `silvershop-suite/order-admin` — shared token idiom + admin surfaces.
- `silvershop/discounts` — v2 incentive coupons.

## Roadmap (v2)

ESP-export delivery seam (push cart-abandoned / cart-recovered events to the newsletter provider registry); a
discount incentive injected into later emails; A/B timing; open-tracking pixel; a core `updateCartCleanupQuery`
extension hook so carts with an active recovery are spared; product thumbnails in the email.

## License

BSD-3-Clause.

## Credits

Built and maintained by **Remy Vaartjes** (<remy@xd.nl>) — part of the **SilverShop-Suite**.
