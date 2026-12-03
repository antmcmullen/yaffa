# Paperless auditor

Local feature (branch `local/auditor`). The page `/reports/auditor` (`reports.auditor`) checks a client's
YAFFA records against the documents in its Paperless NGX storage path.

## Who gets the page

Each user turns the auditor on and sets it up on **User → Auditor settings** (`/user/auditor-settings`,
`user.auditor-settings`), stored in `auditor_settings` (one row per user, `App\Models\AuditorSetting`):
the Paperless API token (`encrypted` cast, `#[Hidden]`, never returned by the API: only `has_token`), the
storage path, and the document type / custom field ids for each check, plus the bank accounts to audit
(Paperless account label → one of the user's own YAFFA accounts). `AuditorService::clientFor()` builds the
client from that row. A user without an enabled row with a token and a storage path gets a 404 for every
auditor route (closure middleware, before any Form Request validation) and no nav link.

### Full audit or bank statements only

**What to check** (`auditor_settings.statements_only`, default off) limits the audit to the bank statements, for
a user who does not keep a document for every transaction:

- The page shows only the statements section, and the storage path's documents are not read from Paperless.
- The storage path is optional. Without one, a statement in any storage path is fine (never `misfiled`).
- Documents cannot be linked to transactions (404). Existing links are kept.
- The sync only removes the Inbox tag from matched statements. It leaves every YAFFA ids field as it is,
  including the ones an earlier full audit wrote, and does not need the field to exist.
- The settings of the other checks are hidden but kept, so switching back restores the full audit.

Server-wide settings stay in `config/auditor.php`: `PAPERLESS_URL` (one URL for all users, so a user can
never make the server call an arbitrary address), `PAPERLESS_VERIFY_SSL`, the queue name, the cache time
and the date tolerance. No client names, emails or ids are in the code.

The settings API (`AuditorSettingsApiController`, `GET`/`PUT /api/v1/auditor/settings`,
`POST /api/v1/auditor/settings/test`) is `abilities:settings` on every action. "Test connection" uses the
token sent or the stored one, and lists the storage paths, document types, custom fields and Inbox tags the
token can see, so the page offers dropdowns; anything the token cannot list is entered as an id. It also
reports missing Paperless permissions (`view_customfield`, `view_tag`, `change_document`).

The statement title format is `<prefix><account>-<YYYY-MM-DD>`: only the prefix is stored, and it is quoted
with `preg_quote()`, so no user-supplied regular expression is ever run. Account labels must match
`[A-Za-z0-9 _-]+`.

## Dates

The page opens on the user's current [financial year](../financial-year/README.md) up to today, or on the last
12 months when the user has not set one. Buttons select the current financial year and up to four earlier ones,
back to the user's start date.

The statement months are grouped by financial year. A month belongs to the year that contains its last day, so a
year from 6 April lists April to March, and a range that ends on 5 April leaves out the April it ends in.

Paperless is read for the checks; the only writes are the sync below and `paperless_document_links`.

## Checks (`App\Services\Auditor\AuditorService`)

| Check | Rule |
| ----- | ---- |
| Statements | For each account in `statements.accounts` (Paperless account label => YAFFA account id) and each month: an active `AccountBalanceCheckpoint` and a statement-type document. Account comes from the Account custom field, falling back to the number in the title; the month from the title date (Paperless `created` is often the scan date). Statements are fetched from **every** storage path, so a statement filed elsewhere shows as `misfiled` (warning). A `Closing Balance` field that differs from every checkpoint in the month is `balance_mismatch`. |
| Proofs | Each artwork proof dated in the range needs an invoice with the same `AssociatedOrder`, the same cost centre and the same date. An invoice whose cost centre is one of `proofs.split_cost_centre_labels` (default `SPLIT`) covers several cost centres: any proof cost centre matches it (shown as a green "Split invoice" note), but a proof with no cost centre is still a warning. The best invoice is the one with the same cost centre, then a split invoice, then any other; ties go to the smallest date gap. Gap 1..`date_tolerance_days` is a warning; more is a problem. Invoices in the range whose order has no proof are listed separately. |
| Spend | Each standard, non-schedule withdrawal in the range is checked **line by line** (transaction items). A line is covered by its own document (a link with `transaction_item_id`, or a reference number in the line's comment) or by a document for the whole transaction (a link without a line, or a reference number in the transaction comment). Status: `matched` (every line covered), `partial`, `unmatched`. A reference number has 4+ digits, is not a 19xx/20xx year, ignores leading zeros, and is a document's `AssociatedOrder` or appears in its title. Suggestions (up to 3): documents within the tolerance of the payment date, by `created` **or the Late Claim Date custom field** (`late_claim_date_field_id`: when a cost was claimed and repaid), whose text contains the amount (thousands separators ignored) and that no other spend already claims. They are offered for the whole transaction when nothing is covered, and per line for the uncovered lines of a multi-line transaction. Only statements of an audited account (recognised by the Account field or title pattern) are excluded as evidence; other documents filed with the statement type still count. |
| Income | Deposits get the same line-by-line check as spend (`incomeChecks()`, shared `moneyChecks()`): for a deposit the account is the one paid into, the counterparty is the payer, and the amount is `amount_to`. Shown in its own section and summary tile. Documents that support deposits are part of the sync too. |
| Exemptions | "No document needed" rules in the user's settings (`auditor_settings.exemptions`): match a payee/payer or a category (a line's category or its parent), for income, spend or both, with a note. The first matching rule wins. A payee rule covers every line of the transaction; a category rule covers the lines in that category. A line with a document stays covered by the document. A transaction whose lines are all covered only by exemptions is `exempt`: it is left out of "to check" but listed under its section with a count and total per rule (`exemptionTotals()`), so the exempt balance can be reviewed. Rule targets must be the user's own payees and categories (validated on save). |

Fetched Paperless data is cached per client for `cache_minutes`; "Reload from Paperless" clears it.

## Statement balances and checkpoints

Each statement with a Closing Balance is compared with a checkpoint of its account (`compareWithCheckpoint()`).
Candidates are the checkpoints of the statement's month and any within 3 days of its date, because a statement
dated the 1st often closes the previous month. The checkpoint on the statement date wins, then one with the same
balance, then the nearest. The statement shows `equal` (✓), `differs` (✗ with the checkpoint and the difference),
`no_balance` or `no_checkpoint`. A difference makes the month `balance_mismatch`.

A statement with a closing balance and no checkpoint near it is a **candidate**: **Add checkpoint**
(`POST /reports/auditor/checkpoints`, `reports.auditor.checkpoints.store`) creates a `cash` checkpoint through
`AdvancedReconcileService::storeCheckpoint()` on the statement date with its closing balance, `source = paperless`
and `source_document_id` = the Paperless document id. Only the document id comes from the request: the account,
date and balance are read from the statement (`checkpointFromStatement()`), which also refuses a statement that is
not an audited account's, has no closing balance, or already has a checkpoint near it. Adding one queues the
document's Paperless update (it is now a matched statement, so it loses the Inbox tag).

## Links

`POST /reports/auditor/links` links a withdrawal (must be the user's), or one of its lines (`transaction_item_id`, must belong to that withdrawal), to a document (must be in the client's
storage path). `DELETE /reports/auditor/links/{link}` removes the user's own link. Deleting a transaction or a line
deletes its links (FK cascade).

A transaction or line can have several documents (unique per transaction, line and document), e.g. a cost and its
rebate netted into one line, since YAFFA has no negative lines. The page shows the link form with suggestions while a
row or line has no document. Once it has one, a folded **Add another document** form (document id only, no suggestions)
stays under its documents: on a line covered by its own document, and on a matched or partial transaction that is
single-line or has a document of its own. A matched row is listed only with **Show matched** ticked.

## Writing back to Paperless (`App\Services\Auditor\PaperlessSyncService`)

The only writes to Paperless. For every document in the storage path, the ids of the YAFFA withdrawals it
supports (whole transaction or any line, over all dates) go into the text custom field named by
`yaffa_ids_field_name` (default `YAFFA Transactions`), comma-separated and sorted. A document that no longer
supports any withdrawal has the field removed. A document that supports at least one loses the Inbox tag(s)
the token can see (`is_inbox_tag`). Nothing else on a document is changed. Writes use
`POST /api/documents/bulk_edit/` (`modify_custom_fields`, `remove_tag`), grouped by value.

Everything runs on the queue in `App\Jobs\SyncAuditorPaperless`, on its own queue (`auditor.queue`, default
`auditor`), so a worker without this code never takes the jobs. A worker must listen to that queue:
`php artisan queue:work --queue=auditor`. A full plan rebuilds the matches over all dates, and applying it
sends one bulk edit per distinct value (about one per document), so it can take minutes.

- `GET /reports/auditor/sync` (`reports.auditor.sync`) shows the latest job status (cache, 24 h). On the first visit it queues a `preview` job, which plans and stores the changes and writes nothing. The page reloads itself every 5 s while a job is queued or running.
- `POST /reports/auditor/sync/prepare` (`reports.auditor.sync.prepare`) queues a new preview.
- `POST /reports/auditor/sync` (`reports.auditor.sync.apply`) queues an `apply` job: it plans again from fresh data, writes, and reports progress.
- A preview or apply already queued or running in the last 30 minutes is not queued again; an older one counts as lost.
- Linking or unlinking a document queues a `documents` job for just that document. It reports no status.
- A bank statement of an audited account matched to a balance checkpoint (statement status `ok` or `misfiled`) also loses the Inbox tag. Its YAFFA field is not changed, and one filed outside the storage path only loses the tag.
- Values longer than 128 characters (Paperless' string limit) are skipped and flagged in the preview.
- The cached Paperless data is dropped after every write.

## Tests

`tests/Feature/AuditorTest.php` (Pest, Paperless faked with `Http::fake`).
