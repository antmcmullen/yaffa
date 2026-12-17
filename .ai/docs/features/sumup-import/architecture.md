# SumUp Import — Architecture

## What This Is

A daily, unattended import of one SumUp merchant account's card sales, refunds and fees into the YAFFA account that stands for the SumUp balance. Each user can have one SumUp connection, set on **User > SumUp import** (`/user/sumup-settings`).

What is recorded:

| SumUp | YAFFA |
|---|---|
| Card sale (`type = PAYMENT`) | Deposit from the *sale payee* into the SumUp account, dated the sale's day. Items are split by category: one item per category when the SumUp products add up to the amount, otherwise one item for the whole amount |
| Refund or chargeback (`type = REFUND / CHARGE_BACK`) | Withdrawal from the SumUp account back to the sale payee |
| SumUp fees | One withdrawal per day to the *fee payee*, in the fee category. A later sale on an already-imported day adds a top-up fee entry |
| Payout to the bank | **Not imported.** It arrives from the bank side as a transfer out of the SumUp account |
| Cash sale recorded in the SumUp app (`payment_type = CASH`) | Skipped: that money never passes through the SumUp balance |

Categories come from the connection's rules: the first rule whose text appears (ignoring case) in a product name or the sale's description wins; anything else goes to the default category. Rules are plain substrings, never regular expressions.

## Pieces

- `App\Services\SumUp\SumUpClient` — read-only REST client, bearer auth with the merchant's own secret API key. Endpoints: `GET /v0.1/me` (connection test), `GET /v2.1/merchants/{code}/transactions/history` (paged via the `next` link), `GET /v2.1/merchants/{code}/transactions?id=` (products and `fee_amount`). Retries 429/5xx.
- `App\Services\SumUp\SumUpImportService` — works out the entries and records them through `TransactionCreationService` (so `TransactionCreated` and the summaries run as for any other transaction). Each entry and its `sumup_imported_items` row are saved in one database transaction.
- `App\Services\SumUp\SumUpSettingsService`, `SumUpSettingsApiController`, `SumUpSettingsRequest`, `resources/js/user/SumUpSettings.vue` — the settings page. The API key is write-only (encrypted cast, `#[Hidden]`, only `has_api_key` is returned). All four API actions are `abilities:settings`.
- `app:sumup:import` (`App\Console\Commands\ImportSumUp`) — scheduled daily at 06:30 (app time zone) for every enabled connection. `--user=<id>` limits it to one user, `--dry-run` fetches and lists the entries without writing anything (works on a connection that is not yet enabled).
- `App\Jobs\ImportSumUpTransactions` — the "Import now" button, queued.
- Tables: `sumup_connections` (one per user) and `sumup_imported_items` (unique per connection, kind and reference).

## Rules That Keep It Safe

- **Whole days only.** A run imports up to midnight of the current day in `services.sumup.timezone` (`SUMUP_TIMEZONE`, default `Europe/London`), so a day's fees are complete. The same zone decides each sale's date.
- **Never twice.** A sale or refund is skipped once its SumUp id is in `sumup_imported_items`. Deleting the YAFFA transaction keeps that row (`transaction_id` becomes null), so a deliberately deleted import does not come back.
- **Pending or fee not known yet** — the sale is left for the next run (counted as `waiting`). Each run looks back 14 days before the last imported sale to pick these up.
- **Other currency** — a sale whose currency differs from the YAFFA account's is skipped and counted.
- One run per connection at a time (cache lock).
- Every SumUp error is stored on the connection (`last_error`) and shown on the settings page; it never contains the API key.

## Known Limits

- SumUp's own docs don't state how per-transaction fees reconcile with payout records. The import uses the transaction's `fee_amount`; a payout that differs from the day's sales less fees shows up as a balance left in the SumUp account.
- Rate limits are not documented by SumUp; the client retries 429 with back-off.
- A fee taken back by SumUp on a refund is not recorded separately.
