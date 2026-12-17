# Bakong KHQR Verification & AC Bank Scan Test Procedure

## Implemented server-side guarantees

- Every fixed-amount dynamic KHQR is valid for **exactly 5 minutes (300 seconds)** server-side (checkout session `expires_at`, transaction `expires_at`, and KHQR Tag 99 timestamp `0013` created / `0113` expiry).
- Payload is dynamic (`Tag 01 = 12`) and includes a fixed amount (`Tag 54`) in the correct currency (`Tag 53`: `840` for USD, `116` for KHR). Amount is calculated only from authoritative server-side order data and locked after generation.
- Bakong verification compares the paid amount, currency, destination account, and returned reference/bill fields (`externalRef`, `billNumber`, or a Kova reference token in `description`) when present.
- Overdue pending payments are expired lazily on status polling and by the scheduled `bakong:expire-pending` command (every minute). Successful payments are never modified.
- A genuinely completed payment whose transaction was already marked `expired` can still be recovered within `BAKONG_LATE_PAYMENT_RECOVERY_WINDOW_MINUTES` (default 60) when Bakong verifies matching details; otherwise status polling returns `410` and the transaction stays expired.

## Scheduler setup

Run Laravel's scheduler every minute in production:

```cron
* * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1
```

Manual sweep / test:

```bash
php artisan bakong:expire-pending
# Optional bounded batch:
php artisan bakong:expire-pending --limit=200
```

Expected behavior: overdue pending transactions become `expired`; pending overdue checkout sessions are materialized (order saved as awaiting payment) and transition to `timed_out`; successful payments and unexpired pending payments are untouched.

## AC Bank (ACLEDA) manual scan acceptance test

1. Configure the test store with a real/sandbox AC Bank Bakong merchant account and a valid platform Bakong Open API token. Set `BAKONG_ENVIRONMENT` / `BAKONG_API_URL` for the target environment.
2. Add a product/order, go to checkout, select **Bakong KHQR**, and open the QR modal.
3. Confirm the modal shows the exact server-calculated total, currency (USD or KHR), and a 5:00 countdown.
4. Scan the QR using the **AC Bank mobile app**.
   - Confirm merchant name, receiving account, currency, and **exact amount** are displayed.
   - On the AC Bank app the amount must not be editable for this dynamic fixed-amount QR. Do not edit the amount if another app allows it.
5. When complete payment in the AC Bank app, within ~4 seconds the Kova modal polling should receive success, display the receipt, and the child/parent orders should become `paid` / `processing`.
6. Expiry test: create another KHQR and do not pay for 5 minutes. The countdown reaches 00:00 and the modal shows the expired state with **Try Again — New KHQR** and **View Order**. Attempting to pay the old QR should be rejected by the bank app/expiry check. Clicking retry generates a new QR with a new bill number, new expiry timestamp, and the same authoritative amount.
7. Late-payment test (sandbox/SIT): if the bank still allows payment after the app/QR expiry, pay while inside `BAKONG_LATE_PAYMENT_RECOVERY_WINDOW_MINUTES`. Polling (or webhook) should verify with Bakong and move `expired -> successful`. If paid after the recovery window, polling returns `410` and the payment remains `expired` for manual support/reconciliation.

## Receiving-bank limitations

- Backend validation enforces the exact destination account, exact minor-unit amount (exact cent for USD / exact riel for KHR — even a `$0.01` or `1 KHR` difference is rejected), currency, and returned reference/bill fields. Therefore, even if a receiving-bank app allows editing the amount on screen, a changed amount will **not** be accepted or mark the order paid.
- Some receiving-bank or wallet apps may still allow amount editing, may ignore KHQR Tag 99 expiry, or may omit `externalRef`/bill fields in the Bakong API response. Reference validation is enforced only when Bakong returns a reference/bill field or a Kova-style reference in the description; a mismatch is always rejected.
- AC Bank is the primary scan acceptance target for fixed-amount/non-editable behavior. Other KHQR member banks/wallets must be tested individually because their scan screens and expiry enforcement are controlled by the receiving app, not by Kova.
- Always reconcile any bank-side edited/delayed payment against Bakong's `/v1/check_transaction_by_md5` response; never fulfill an order from an unverified client claim.
