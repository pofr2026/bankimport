# Changelog for bankimport module


## Niewydane

- The reconcile screen now has a section **Confirmation in Dolibarr**: it shows how many lines of accepted pairs are already marked as reconciled in Dolibarr ("confirmed in Dolibarr: n of m", read from the bank lines), warns about a line reconciled under another statement number, proposes a statement number (by default year and month of the period end, e.g. `202601`; the format can be changed with the constant `BANKIMPORT_RECONCILE_STATEMENT_FORMAT`, e.g. `{yyyy}{mm}{dd}`, and the proposal respects Dolibarr's own statement number settings) and links to Dolibarr's own reconcile list with the period filtered, the number filled in and the accepted lines ticked. You confirm there with "Reconcile" (it needs Dolibarr's permission to reconcile bank transactions); BankImport itself still never marks lines as reconciled. The link is offered only when no statement fails a blocking check and no conflict or ambiguous group is open; with more than 100 lines in the list, the lines to tick are listed on the reconcile screen instead.
- New screen **Bank → Reconcile statements** for accounts in Reconcile mode: load a camt.053 file (and camt.054 notifications), and see the checks of each statement, the proposed pairs of statement items and Dolibarr lines, ambiguous items, conflicts, items only in the statement or only in Dolibarr, items in transit and the balance bridge, with the counterparty and payment text of each item. Accept a proposed pair (or all of them), reject it, pair or group items manually, or mark an item as explained with a note; every decision can be revoked and its history is kept. Nothing is written to the bank lines: the reconciliation itself is still confirmed on Dolibarr's bank screen. Account numbers are never shown (IBANs in statement ids and payment texts are masked). The screen needs the new permission *Reconcile bank statements*, not granted to new users by default; after updating, deactivate and activate the module once to add the permission and the menu entry.
- Each bank account now has a mode, chosen by an administrator in the module setup (section "Mode of each bank account"): **Import** (the statement import as before), **Reconcile** (BankImport will only compare statements with the lines already in Dolibarr and never writes bank lines there; the reconciliation screen itself comes later) or *not chosen*. The import refuses, with a message, every account that is not in Import mode — also when the account id in a form is tampered with. Only accounts Dolibarr lets you reconcile can be set to Reconcile, and an account that has been in Reconcile mode cannot go back to Import (the import would duplicate lines entered by hand). Every change is logged with user and time. Other modules can read the mode from the new table `llx_bankimport_account_mode`.
- **After updating: nothing is imported until an administrator deactivates and activates the module once (this creates the two new tables; existing bank lines, statement balances and matching keys stay untouched) and chooses Import for each account used.** No account is switched to Import automatically.
- Imported bank lines (CAMT.053 and CSV) no longer write the counterparty's IBAN into the line's private note; the bank reference, collector reference and creditor ID stay. Duplicate detection is unchanged, so re-importing a file already imported creates no duplicate lines. Existing notes are not changed.
- The module now declares its minimum PHP version correctly: PHP 8.0 (it was 7.4, but the code already could not run on PHP 7.4). The module descriptor, the Composer requirement, the setup page and the installation guides all state PHP 8.0 or higher.


## 0.0.18

- Fix the import crashing on a statement row with an empty value date: an absent CSV `Valutadatum` column (or an XML entry without `<ValDt>`) reached the typed entry planner as an empty value and raised a `TypeError`, aborting that row. The value date now falls back to the booking date for both formats, and that fallback lives in one shared place (`EntryPlan::resolveValueDate()`) used by the CSV and XML planners. Covered by two new unit tests (62 tests total).
- Use Dolibarr's native `$user->hasRight('bankimport', 'import')` for the permission check instead of the deprecated `$user->rights->bankimport->import` dynamic-property chain, which emits a warning on PHP 8.2 when the permission branch is unset.
- Harden XML parsing with `LIBXML_NONET` (defense-in-depth for uploaded files; libxml already disables external entities by default).
- Make the 10 MB upload limit a single source of truth: a new `BankImport::MAX_FILE_SIZE` constant backs the upload check, and a `maxFileSizeLabel()` helper renders the "10 MB" text shown in the upload error, the setup page and the import help — previously the value, and its spelling, were hardcoded in three places.
- Documentation and cleanup: state the actually-supported Dolibarr version (23.0) consistently across the README, INSTALL and language files; have the README and INSTALL link to this changelog instead of keeping a drifting copy; mention XML (CAMT.053) import in INSTALL; remove four never-read CSV field-mapping columns, seven unused translation keys and the empty French translation; and correct or clarify several code comments (the Haspa date-format assumption, the `MIN_FEE` vs. amount-tolerance rationale, and a stale tolerance docblock reference).


## 0.0.17

- Add cross-statement continuity checking for XML (CAMT.053) imports: the opening/closing booking balances (`OPBD`/`CLBD`) the bank declares in each imported statement are now persisted per account and currency, and after every import the whole stored chain is re-checked for the ledger invariant `CLBD_N == OPBD_(N+1)`. A break in that chain means a statement file is likely missing between two imported ones — something the running totals in `llx_bank` cannot reveal, because the absent rows simply are not there and the stored total stays internally consistent over whatever was imported. Gaps are surfaced as a warning plus a detail table on the import screen. Implemented as a pure `BankImport\StatementContinuity` helper with 8 unit tests.
- Each currency forms an independent chain (a multi-currency Revolut account emits one statement per currency), statements are ordered by their electronic sequence number rather than import order, and balance comparison uses the existing half-cent tolerance — now extracted into a shared `BankImport\Amount` helper so verification and continuity share one source of truth.
- Persistence is idempotent: re-importing the same statement refreshes its stored balances instead of duplicating them, so the continuity result is stable across re-imports. Statements without a sequence number, currency, or both balances are skipped (they cannot anchor a chain).
- Add a `llx_bankimport_statement` table (created on module activation) and the continuity strings to the English and German language files.
- **Scope note:** this catches missing statement *files*, not transactions added to the account by other means (e.g. manual entries) — a manual row does not change the bank-declared balances, so the chain still reads as continuous. Catching out-of-band entries needs a separate "declared closing balance vs. actual ledger balance" check, planned as its own feature.


## 0.0.16

- Add an import preview: uploading a statement now shows every line that would be imported — with a per-line new/duplicate status and any embedded-fee splits highlighted — and writes nothing until you press **Confirm**; **Cancel** discards it. This removes the "imported into the wrong account, now delete it all by hand" trap. Implemented as a two-step preview→commit flow that parks the upload server-side and re-parses it on confirm, so what you preview is exactly what gets written.
- Add a per-import **Split fees** checkbox on the import form that overrides the global `BANKIMPORT_SPLIT_FEES` setting for that single import (the global stays the default).
- Duplicate detection in the preview matches the commit exactly: a line is flagged as duplicate against both already-imported rows and earlier rows within the same file, so the preview counts equal what the import will actually write and skip. Split entries show the principal and the broken-out fee line grouped with a colour accent.
- Internals: the per-entry line-building logic (amount, label, counterparty, note, fee split and import key) is extracted into a new pure `BankImport\EntryPlan` helper covered by 7 unit tests, now shared by both the import and the preview so they cannot drift apart. The `import_key` derivation is byte-identical to previous versions, so duplicate detection and re-imports are unaffected. Uploaded files left unconfirmed are garbage-collected after an hour.


## 0.0.15

- Fix the module configuration page being unreachable: `config_page_url` was empty, so Dolibarr showed no configure (gear) icon for the module on the Modules list and `admin/setup.php` could not be opened. This left the `BANKIMPORT_SPLIT_FEES` toggle added in 0.0.14 inaccessible from the UI (it could only be changed directly in the database). The setup page is now linked again so the toggle is reachable.


## 0.0.14

- Add optional splitting of embedded fees on XML (CAMT.053) import: an entry whose `<Chrgs>` records a charge in the account's own currency is posted as two bank lines — the principal and the fee — that sum to the original amount, so bank fees (e.g. Revolut FX charges) appear and can be booked on their own line. Implemented as a pure `BankImport\FeeSplitter` helper with 7 unit tests.
- Never split a cross-currency fee: when an FX transfer between the user's own accounts charges the fee in the target currency, the source-currency leg advertises that fee in a different currency than its own amount. Splitting it there would double-count the fee (the other leg already carries it) and invent a charge that never hit this account, so such entries stay a single line. Verification cannot catch this (the two sub-lines still net to the original amount), so the guard lives in `FeeSplitter` and is covered by tests.
- Keep verification green after a split: both lines carry the same `num_chq` (`AcctSvcrRef`), so `StatementSummary::aggregate()` folds them back into one logical entry equal to the bank's reported amount; the lines are told apart by distinct import keys (the fee line's reference is salted with `:fee`) so duplicate detection keeps working and re-imports stay idempotent even if the setting is toggled.
- Add a `BANKIMPORT_SPLIT_FEES` setting (disabled by default — opt-in) with an on/off toggle on the module setup page; enabling it turns on the fee splitting described above. Existing imports are untouched, and splitting only applies to entries that carry an `AcctSvcrRef` (required so the two lines share a stable reference for verification and duplicate detection).
- Add `FeeLineLabel` and the new setup strings to the English and German language files.


## 0.0.13

- Add post-import statement verification for XML (CAMT.053): the bank's own `<Bal>` / `<TxsSummry>` blocks are compared against what actually landed in `llx_bank`, and the import screen shows a per-check result table (count, credit/debit sums, net, per-entry, unaddressable). Catches dropped entries, wrong signs and false-skips that unit tests cannot. Implemented as a pure `BankImport\StatementSummary` helper (parse / aggregate / verify) with 30 unit tests.
- Store the CAMT.053 `<Stmt><Id>` as `num_releve` and the `AcctSvcrRef` as `num_chq` on each imported line, enabling the verification scoping above and Dolibarr's native bank reconciliation views.
- Harden the verification read-back so an empty actual-state can no longer masquerade as a storm of "entry missing" mismatches. A `StatementSummary::verificationPrecondition()` gate now classifies three runtime conditions before per-check comparison: a failed read-back query surfaces a single `error` row (the DB error was previously swallowed and silently turned into mismatches), a statement that cannot be scoped because it lacks `<Stmt><Id>` (empty `num_releve`, which would otherwise match unrelated rows) is reported as `skipped`, and a statement matching zero stored rows is reported as `skipped` instead of one mismatch per expected entry. Per-entry false-skip detection is unchanged whenever at least one row is present. Adds 6 unit tests and a new `error` status to the result table.
- Fix duplicate detection that ignored the bank account: a Revolut FX swap between the user's own accounts emits the same `AcctSvcrRef` on both legs (debit in one currency, credit in the other), so the second leg was silently dropped. Duplicate detection is now scoped per account (affects both XML and CSV imports).
- Fix the counterparty IBAN being passed into `addline()`'s accountancy-code argument (a pre-existing slot mismatch) on both the XML and CSV paths; the IBAN is now preserved in the line's private note as `CounterpartyIBAN=`.
- Fix `BankImportHelper::getEnv()` returning `getenv()`'s `false` instead of the supplied default when a variable is unset (`??` only falls through on null). On a clean install without a `.env` or CI-provided `VERSION`, the module now correctly falls back to the bundled default version.
- **Note:** verification compares against rows scoped by `num_releve`, which earlier versions did not write. Re-importing a statement whose lines were imported before v0.0.13 (no `num_releve`) finds zero rows under the new scope and is now reported as `skipped` (not as missing entries). Fresh imports from v0.0.13 onward verify correctly.


## 0.0.12

- Fix PHP 8.2 warnings ("Attempt to read property X on null") when CAMT.053 entries omit optional branches (`RltdPties`, `RltdAgts`); introduced a safe `xmlText()` accessor for nested SimpleXML paths.
- Fix CSV duplicate detection for recurring identical transactions: the booking date is now part of the `import_key` hash, so two identical fees on different days no longer collide. **Note:** existing CSV `import_key` values from earlier versions used a date-less algorithm; re-importing an already-imported CSV file may produce duplicates one time after the upgrade.
- Extract `BankImport\ImportKey` as a pure helper class for the import-key derivation. Both the CSV and XML paths now route through `ImportKey::build()`; the legacy private `generateImportKey()` method has been removed.
- Fix a latent dedup-breakage for any row routed through the `transaction_id` branch: the legacy `generateImportKey()` returned the raw value (typically 32+ chars), which exceeded the `import_key varchar(14)` column. MariaDB silently truncated on INSERT, so the key held in memory never matched the stored one and dedup was broken for affected rows. `ImportKey::build()` now SHA-1 hashes the value to fit. The XML path used to mitigate this inline (that inline workaround is now gone); the CSV branch was dead until this consolidation but is now safe for future CSV formats that carry a transaction id.
- Add PHPUnit 10.5 as a dev dependency plus a unit test suite (`tests/Unit/ImportKeyTest`) covering the dedup logic; run with `composer test` (or `vendor/bin/phpunit`).


## 0.0.11

- Added support for XML import in CAMT.053 format (e.g. Revolut Business statements).
- Automatic format detection (CSV vs. XML) based on file content (BOM-tolerant sniffing of leading bytes).
- Duplicate detection for XML entries via `AcctSvcrRef` (SHA-1 hashed to 14 chars to fit the `import_key` column); falls back to the CSV-style composite hash if `AcctSvcrRef` is absent.
- Correct amount sign handling for XML (`CdtDbtInd` DBIT → negative, CRDT → positive).
- Direction-aware counterparty resolution: debtor (`Dbtr`/`DbtrAcct`/`DbtrAgt`) for incoming, creditor (`Cdtr`/`CdtrAcct`/`CdtrAgt`) for outgoing transactions, with `InitgPty` as a name fallback.
- File upload validation extended to accept `.xml` and XML MIME types alongside CSV.
- UI: file input `accept` attribute and help text updated; English and German language files reflect the new format support.


## 0.0.10

Initial public version