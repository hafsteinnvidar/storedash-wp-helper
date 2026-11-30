# Credit module (Rewards credit)

Per-store customer credit ledger. WordPress owns the money; Storedash owns the rules.
Contracts: woo-dash `docs/plans/2026-09-11-store-credit-contracts.md` (frozen for P1).

## Shape

| File | Role |
|---|---|
| `Credit_Manager.php` | Wires everything (constructed by `StoreDash_API`). |
| `Route_Registry.php` | `storedash/v1/credit/*` routes. |
| `Settings.php` | `storedash_credit_settings` option + `storedash_credit_enabled_at`. |
| `Rules_Repository.php` | `{prefix}storedash_credit_rules` full-replace mirror (`supabase_id`). |
| `Ledger.php` | `{prefix}storedash_credit_ledger` — FIFO consume/release/reverse/expire, idempotent via `idem_key`. |
| `Payment_Fee_Pass.php` | Shared with gift cards: one `woocommerce_cart_totals_get_fees_from_cart_taxes` finaliser so negative payment fees carry no VAT split and take off exactly the claimed amount (WC otherwise splits VAT onto negative fees and clamps them ex-tax). |
| `Money.php` | Rounding, decimal strings (REST/webhook), minor-unit strings (Store API), `LedgerRow` formatter. |
| `Credit_Webhook.php` | Signed `credit.*` events → `resolve_webhook_url('storedash_credit_webhook_url', …)`. |
| `Engine/Earn_Handler.php` | Earn on `woocommerce_order_status_{completed\|processing}` / `woocommerce_payment_complete`. |
| `Engine/Spend_Handler.php` | Negative fee (`woocommerce_cart_calculate_fees`:20), reserve on order processed, release on cancel/fail. |
| `Engine/Refund_Handler.php` | `woocommerce_order_refunded`: pro-rata claw-back + refund-as-credit; `woocommerce_order_status_cancelled`: earned-credit claw-back. |
| `Engine/Expiry_Cron.php` | Daily `storedash_credit_expire`. |
| `Engine/Rule_Matcher.php`, `Earn_Calculator.php`, `Fee_Calculator.php`, `Eligibility.php` | Pure math / matching (unit tested). |
| `Checkout/Classic_Checkout.php` | Box on `woocommerce_review_order_before_submit` + `wc_ajax_storedash_credit_apply` + `assets/js/credit-checkout.js`. |
| `Checkout/Blocks_Checkout_Field.php` | Additional Checkout Field `storedash/use-credit` (location `order`). |
| `Blocks/Store_API_Integration.php` | `extensions.storedash_credit` on cart + checkout; update callback namespace `storedash_credit`. |
| `Controllers/*` | sync / balance / ledger / grant+adjust / me. |

## Invariants

- Balance = `SUM(remaining)` of unexpired credit-holding rows (`remaining IS NOT NULL`). Never depends on cron.
- Credit-holding rows: `earn`, `manual`, `migrate`, and **positive** `reverse` rows (refund returned as credit). Everything else has `remaining = NULL` and records what it touched in JSON `meta.allocated` (`{earn_id: amount}`).
- Release of a cancelled/failed order writes a positive `reverse` row (`release:{order_id}`) and restores `remaining` on exactly the rows the spend took from; rows that expired meanwhile are not restored. The row amount = what was actually restored (0 when all of it expired; the row is still written). Release returns at most applied minus credit already returned by refunds (`refund_credit:*`); when refunds already returned it all, no row is written and the order is just marked released.
- A fully credit-paid order (total 0) can only be refunded for 0, so the Refunded status releases its credit (when `refund_credit_as_credit` is on); orders with a positive total go through Refund_Handler.
- Failed → paid again: `spend:{order_id}:{n}` / `release:{order_id}:{n}` for the n-th attempt. Any reserve after a release takes the next `:n` (classic checkout resuming a failed order is set to pending first, like the Store API).
- Recalculate shrinking the credit fee line fires `storedash_credit_fee_adjusted`: the held spend is released and the new fee amount re-reserved (skipped once refund credit exists for the order).
- Refunds made before the earn never earn: the basis is scaled by `1 − refunded ÷ order total` and the refunded amount is stored in `_storedash_credit_earned_refunded_base`; later refunds reverse pro-rata against `order total − that base` (no meta → order total, the old behaviour).
- Cancelled after earning: the earn row's unspent remainder is reversed (`reverse_cancel:{order_id}:{n}`, n = `_storedash_credit_earn_cancels`). If that plus refund reversals claws back the whole earn, the earn meta is cleared and a reopened order earns once more as `earn:{order_id}:{n+1}`; if part was already spent or expired, a reopen does not earn again.
- `first_order_only`: "first" = no earlier-created paid/on-hold order matching the customer id, account email or billing email.
- `Checkout/Account_Prompt`: while credit is on, forces WC "create account at checkout" ON and "generate password" OFF (shopper picks a password; classic/blocks field, Store API `create_account` + `customer_password`), pre-ticks the classic checkbox, prints a hint. Guests earn but only accounts can spend — this is how they get one.
- Customer key = `lower(trim(email))` — account email (`user_email`) for registered customers, billing email for guests; the checkout billing field is never trusted for a logged-in shopper. Guests earn by email; spending requires login (classic/blocks cookie or `X-StoreDash-Customer` on the Store API).
- Fee id `storedash_credit` (visible name translated); the order fee line carries meta `_storedash_credit_fee=1`. The fee carries no tax: VAT stays on the full goods value and the fee total == the amount the ledger consumes.
- Every ledger write sets the row's `revision`: insert = now in UNIX µs; a change to `remaining` / `meta` = `GREATEST(revision + 1, now µs)` in SQL, so it always rises (credit db 1.1.0; old rows backfilled from `created_at`). Webhooks (`row` + each `affected[]` entry) and the feed carry it as a string. storedash-sync applies only newer revisions to its mirror and every 6 h reconciles credit-enabled stores via `GET credit/ledger?since_revision=&after_id=&per_page=500` (keyset on `(revision, id)`; response echoes `since_revision`). `?since=` (created_at) is unchanged for old callers.
- Order meta: `_storedash_credit_earned`, `_storedash_credit_earned_ledger_id`, `_storedash_credit_earned_refunded_base`, `_storedash_credit_earn_cancels`, `_storedash_credit_applied`, `_storedash_credit_spend_ledger_id`, `_storedash_credit_released`. **storedash-sync must preserve `_storedash_credit_*`.**

## P1 limitations

- Block checkout: the `order`-location field value only arrives with the checkout request, so the fee is applied at submit (session flag set in `woocommerce_store_api_checkout_update_order_from_request`, fee lines re-synced from the cart). No live preview and no partial amount in blocks; headless storefronts get both via the update callback.
- `spend_covers_shipping` uses the cart's shipping total: `WC_Cart_Totals` calculates shipping BEFORE fees (since WC 3.2), so it is correct on the first render too.
- "Sale item" = merchant `sale_price` at earn/spend time (same rule as `Discount_Matcher`).
- Earned credit the customer already spent is never clawed back (refund or cancel reverse at most what is left on the earn row).
