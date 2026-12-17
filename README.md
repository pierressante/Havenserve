# HavenReserve — Billing & Communication

A PHP 8.0+ / MySQL (MariaDB-compatible) module for XAMPP. Scope: requested features 3.1–3.8, with sub-functionalities inside their parent workflows. Based on the supplied FSD and HavenReserve design references. No Node build, Composer installation, or framework is required.

## Run in XAMPP

1. Extract/copy the `havenn` folder to `D:\XAMPP\htdocs\havenn`.
2. Start Apache and MySQL in the XAMPP Control Panel.
3. Open phpMyAdmin and import `schema.sql`. It creates `havenreserve_billing` and a sample reservation. **Upgrading an existing database?** Import `schema.sql` again: it only adds the new `refund_events` table and never touches existing data. Alternatively run `D:\XAMPP\php\php.exe D:\XAMPP\htdocs\havenn\setup.php`.
4. Edit `config.php` to match your MySQL host, port, username and password. Default is `127.0.0.1:3306`, root, blank password. If another MySQL installation occupies port 3306, use the actual XAMPP MySQL port.
5. Open **http://localhost/havenn/**.

The sample guest is Alex Morgan; the Garden Suite costs PHP 3,200 × 3 nights. Total before promo: PHP 11,232, including the sample tax and service charge.

## What works

| Requirement | Where to use it |
| --- | --- |
| 3.1 / 3.1.1–3.1.4 | Payment: card entry, email/country, checksum/expiry/CVC validation, OTP + confirmation, success/decline handling |
| 3.2 | Payment: GCash, Maya, PayPal account name/mobile validation and demo authorization |
| 3.3 / 3.3.1–3.3.2 | Payment: 30% deposit, full balance, custom partial payment, persisted amount paid and balance |
| 3.4 / 3.4.1–3.4.3 | Payment: promo entry, active/expiry/minimum/room eligibility validation, server-side discount/tax calculation |
| 3.5 / 3.5.1–3.5.2 | Receipts: transaction history and real downloadable PDF with itemized charge snapshot and masked method |
| 3.6.1 | Refunds tab: live quote (amount paid × policy rate, non-refundable portion), cancellation request, amount re-checked on confirm |
| 3.6.2 | Refunds tab: progress tracker + status history; `finance.php` CLI transitions; refund status on cancelled receipts and in notifications |
| 3.7 | Notifications: instant dispatch after every action (`lib/dispatcher.php`), per-channel delivery status, retries (3 attempts) with staff alert on failure, channel preferences, mark all read |
| 3.8 | Reminder engine (`lib/reminders.php`, run by `worker.php`): reminder inside the 24 hours before check-in (configurable `reminder_hours`); unique event keys prevent duplicates; a changed arrival date triggers a fresh reminder |

Invalid payment details never create completed transactions. Failed demo payments are recorded as failed and leave the balance unchanged. Pending verification lasts five minutes and expires after three wrong OTP attempts. Once a successful payment is recorded, replaying its confirmation cannot charge again. Database transactions and booking row locks protect balance updates. Promo changes are blocked after the first payment. Each successful receipt stores financial amounts at the time of payment, so later configuration changes do not rewrite those amounts. Cancelled booking receipts have a CANCELLED watermark and current refund status.

## Editable booking & multiple transactions (new)

Every transaction is **stored in MySQL and never deleted**. A fresh install holds only the promo codes and **no reservation at all**: the first visit shows an empty reservation summary (dashes and ₱0.00) and a "Create your first reservation" form; no payment, receipt, refund or notification exists until you make one (`storage/outbox.log` ships empty).

Use the **New / History** tab:

1. **Edit** guest name, email, mobile, room (preset or typed), check-in date, nights and nightly rate. Totals are recalculated. Editing is allowed only before the first payment so receipts stay accurate; saving removes any promo code (apply it again).
2. **Pay** as before: receipts, refunds and notifications are saved against that booking.
3. **Start new transaction**: adds another booking (same guest/room/rate, or the sample booking) and makes it active. Earlier ones are untouched.
4. **History** lists every saved transaction with status, totals and payment count; **Open** switches back to one to view its receipts, refund status or notifications.

A new transaction is blocked while the current booking has no payment attempt yet (edit it instead), so empty bookings do not pile up. New code: `lib/manage.php`, `views/booking.php`; room presets can be changed with a `rooms` array in `config.php`.

## Demo walkthrough

1. Apply `HAVEN10` for 10% off (minimum PHP 5,000 room subtotal), or `WELCOME500` for PHP 500 off. `EXPIRED` demonstrates rejection. Clear the code and apply to remove it before paying.
2. Use test card `4242 4242 4242 4242`, any future `MM/YY` expiry, CVC `123`, and an email address. **Use test data only.**
3. Choose a deposit/full/custom amount. Open Demo test options to simulate a declined transaction.
4. Verify and enter `123456` in both passcode fields. This passcode is deliberately visible because this is a simulator, not bank authentication.
5. View/download your receipt. Pay the remaining balance separately if desired.
6. Request cancellation under Refunds. This cancels the reservation immediately and queues a refund for review. No provider funds move.

## Added modules (3.6–3.8)

New logic lives in separate files so the original payment, promo and receipt code is untouched: `lib/refunds.php`, `lib/dispatcher.php`, `lib/reminders.php`, `views/refunds.php`, `views/preferences.php`. They are loaded by one line at the end of `app.php`. `index.php` only gained: the Refunds tab, two POST actions (`refund_request`, `prefs`), an instant-dispatch call after each committed request, and the delivery-status line under notifications. Optional keys in `config.php`: `refund_full_hours` (48), `refund_partial_hours` (24), `refund_partial_percent` (50), `reminder_hours` ([24]; e.g. `[72, 24]` sends one reminder per window), `dispatch_max_attempts` (3), `mail_enabled` / `mail_from`.

Delivery statuses: `delivered` (in-app), `sent` (accepted by a mail server when `mail_enabled` is true), `simulated` (demo mode: written to `storage/outbox.log`, no real message sent), `queued` (awaiting a retry), `failed` (gave up after the maximum attempts; staff alert created) and `skipped` (the guest switched that channel off). SMS and push have no provider, so outside demo mode they fail and are escalated to staff; the in-app copy always exists.

## Reminder scheduling and refund review

Run reminders manually:

```powershell
& 'D:\XAMPP\php\php.exe' 'D:\XAMPP\htdocs\havenn\worker.php'
```

Create a Windows Task Scheduler task to run this command every minute, with the PHP executable as Program and the quoted worker path as Arguments. The database and PHP process should use the same Philippine time zone. In-app notifications are delivered immediately. The worker also sends any queued email/SMS/push messages, retries failures, and reports what it did.

For a demo finance workflow, find the refund ID in phpMyAdmin's `refunds` table and run the following in order:

```powershell
& 'D:\XAMPP\php\php.exe' 'D:\XAMPP\htdocs\havenn\finance.php' 1 reviewing
& 'D:\XAMPP\php\php.exe' 'D:\XAMPP\htdocs\havenn\finance.php' 1 processing
& 'D:\XAMPP\php\php.exe' 'D:\XAMPP\htdocs\havenn\finance.php' 1 refunded
```

The refund reference (e.g. `RF-1A2B3C4D5E`) works in place of the ID. Rejecting needs a reason: `finance.php 1 rejected "Reason shown to the guest"`.

Review can also reject a request. Only the allowed state transitions are accepted. The booking remains cancelled even if a refund request is rejected. Paid history is retained for audit, while refund amounts/status are tracked separately.

## Policies to confirm with your hotel

The FSD does not specify numerical deposit, tax, service-charge or cancellation rules. Configurable sample defaults: 30% deposit; 12% tax and 5% service charge calculated on the discounted room subtotal; 100% refund ≥48 hours before arrival, 50% at 24–48 hours, no refund below 24 hours. No statutory senior discount is assumed or automatically granted: add your hotel's verified eligibility process before enabling it. Notifications use Asia/Manila time.

## Integration with the rest of your system

`app.php::booking()` currently binds the standalone demo to reservation ID 1. Replace it with your authenticated session's guest/reservation mapping, and enforce reservation ownership for every page and POST. Do not take an arbitrary booking ID from a URL. Adapt the `bookings` table or write a mapping layer to your existing reservation schema. The sample shell is a guest billing page, not a replacement for your reservation/admin module.

For booking edits made by the reservation module, invoke `notify()` with a unique event key and the updated reservation details inside the same database transaction. Ensure changed arrival dates get their own reminder event key. The separate `staff_alerts` table holds failed/high-value payment alerts for your authenticated staff UI.

**External integrations still required:** actual card/GCash/Maya/PayPal charging and refunds, provider webhooks, email/SMS/push delivery, email PDF attachments, external-delivery retry/escalation, and existing guest/staff login integration. No credentials or gateway were provided, so these are not represented as live functionality. The demo does not store full card numbers, CVC or OTP in the database. Switching `demo_mode` to false blocks simulator charging and finance transitions until you implement provider adapters; it does not enable live payments.

For live card processing, replace local card/OTP collection with the provider's hosted/tokenized checkout. Verify provider-signed webhooks, amount/currency and unique provider transaction IDs before updating payment records. Send refunds through the provider and mark them refunded only on verified confirmation. For email, attach the generated receipt PDF and use the saved guest contact information. Implement delivery retries with attempt limits and alternate-channel escalation; do not mark queued messages as delivered without provider acceptance.

## Design

Shared colors match the supplied guide: sage `#A3B18A`, olive `#5B8A5A`, wood `#A86B43`, ivory `#F8F7F2`, charcoal `#2F3430`; 18px cards and 10px buttons. Syne headings and Montserrat UI text load through Google Fonts, with local sans-serif fallbacks when offline. The room illustration is rendered in CSS and needs no external image. Responsive layout supports phone/tablet/desktop.

## Verification

Run `php tests/extras.php` for the 3.6–3.8 logic checks (no database needed). Run `php tests/core.php` for calculation, card/wallet validation, refund-window and PDF checks. All PHP files were syntax-checked using the installed XAMPP PHP 8.0.30 runtime. The existing local MySQL service rejected default credentials, and an isolated test service was not reachable in the execution sandbox. End-to-end database/browser behavior therefore requires local validation with your configured XAMPP credentials. No existing system files or database records were modified.

Manual acceptance checklist: apply valid/invalid/expired codes; verify deposit/full/partial amounts; submit invalid card/expiry/CVC/mobile; confirm wrong OTP and expired verification; simulate decline and confirm balance unchanged; complete payment and replay confirmation; download and open PDF; request refund and review status transitions; run reminder worker twice and verify one notification; change preferences and mark read. Feature 3.9 feedback is outside the requested scope.
