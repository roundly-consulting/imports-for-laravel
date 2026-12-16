# Changelog

All notable changes to `imports-for-laravel` are documented in this file. The format
follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 1.3.1 - 2026-12-16

### Fixed

- An undo whose job batch cannot be dispatched fails at once (`dispatch_failed`) instead of staying `rolling_back` until the sweep.
- A file-batch preview writes under the session lock and refuses a session a commit took meanwhile, instead of setting it back to `previewed`.
- A commit resumed after the sweeper abandoned it, or an undo retried after it was abandoned, is no longer closed as
  `cancelled` (or its undo finished early) by the late callbacks of the job batch it replaced.
- An XLSX serial date past 9999-12-31 in a 1904 workbook is refused like one in a 1900 workbook.
- The XLSX error report cuts every cell to the 32,767 characters a cell holds instead of failing on a row with long
  messages (or a long cell when `imports.limits.cell_length` allows more); the XLSX writer strips U+FFFE and U+FFFF,
  which Excel refuses.
- A huge `page` on the rows endpoint answers an empty page instead of a 500.
- A failing `ImportRollbackStarted` listener is reported and the undo goes on, instead of leaving the session in
  `rolling_back` until the sweep fails it.

## 1.3.0 - 2026-11-25

### Added

- The XLSX writer is public API: `Xlsx\XlsxWriter`, `Xlsx\SheetLayout` and `Xlsx\InputMessage` are no longer
  `@internal` and follow semver. Export any data as `.xlsx` with no third-party library: several sheets, a bold and
  frozen header, column widths, `text` / `date` / `datetime` / `decimal:<scale>` formats, dropdowns and input
  messages, hidden sheets. Rows stream from any iterable, so a generator is never held in memory.
- `Imports::xlsx(string $path, bool $sharedStrings = false, bool $date1904 = false): XlsxWriter` (and
  `XlsxWriter::temporary()`) — a writer with its own temp work directory, removed by `close()`.
- Formula safety is documented and pinned: every string cell is written as text, never as a formula, including
  values starting with `=`, `+`, `-` or `@`.

### Changed

- `XlsxWriter::close()` on a writer with no sheet writes an empty `Sheet1` (a workbook needs one sheet), and a
  failed write throws the writer's `RuntimeException` instead of a PHP warning. Templates and error reports are
  unchanged.

## 1.2.0 - 2026-11-15

### Added

- `Importer::uniqueInFile(): ?FileKey`: what makes a row unique within one file, without matching existing records.
  `FileKey::by('email')->caseInsensitive()`, with more candidates through `->then(...)`, normalised like a natural
  key (trimmed, lower-cased when asked, a reference by the record it resolves to). The first row holding a key is
  evaluated as usual. Every later row with that key becomes `duplicate_in_file`, is skipped at commit and counted
  under `duplicates`. Its message names the earlier row: "Same as row 3" (`imports::validation.same_as_row`, en and
  sk). Existing records, active or soft-deleted, are never looked up. A blank key cell never makes a duplicate.
  The check carries across preview windows like the natural key's. An importer may declare both; a row that is
  already a natural-key duplicate keeps that reason. The default `null` changes nothing.
- A row's label falls back to the file key after the natural key.
- A file key naming a field that is not one, or a reference without `storeAs()`, is refused when the importer
  registers, as a natural key is.

## 1.1.0 - 2026-11-15

### Added

- Every preview row has a label: `RowResult::$label` (and `label` in the rows endpoint) is the importer's new `labelField()` cell, else the natural key as the row wrote it (the candidate it matched by, else the first one it fills; parts joined with ` · `), else `Row N` (`imports::preview.row_label`, in the session locale — English and Slovak). It covers error rows whose key cell is blank. Labels are read from the file per page and never stored, so the row results still hold no row values.
- `Importer::labelField(): ?string` — the field whose cell labels a row; a name that is not a field is refused when the importer registers.
- `RowFilter::flagged()` (HTTP: `status=flagged`) lists every stored row — invalid, failed, a duplicate in the file, a match — which is what `RowFilter::all()` listed for a row import before. `RowFilter::listsValidRows()`.
- A natural key can hold reference fields: `NaturalKey::by('product', 'vendor', 'plan_id')` names a reference by its field or by its `storeAs()` column. The reference is resolved inside the owner first and compared by the referenced record's key in that column (exactly, also under `caseInsensitive()`), so `Acme` and its VAT id are one key. An unresolvable reference is the usual `unknown_reference` / `ambiguous_reference` row error and never matches.

### Changed

- **Behaviour change:** `RowFilter::all()` — the default of `$session->rows()` and of `GET /sessions/{session}/rows` — lists every data row (new, update, skip and error) in file order with `total` = `counts()->total`, instead of the stored rows only. A row import's plain creates are streamed from the file and merged with the stored rows; a deep page starts at the commit chunk that holds it rather than the file's top. Before a preview and once the file is pruned, `all()` lists the stored rows, and a file batch lists every entry as before. `RowFilter::status(RowStatus::Valid)` now lists the plain creates too.
- Natural-key refusals are narrower and say why: a reference **without** `storeAs()` (every reference was refused before), a reference named twice in one candidate (`vendor` and `vendor_id`), a name that is neither a field nor a reference's `storeAs()` column.
- Reading a page's rows back from the file (labels, an update page's field diff) starts at the commit chunk that holds the page's first row instead of the file's top.

### Upgrade

- No migration and no config change. If you relied on `rows()` / `RowFilter::all()` / the HTTP default listing only flagged rows, use `RowFilter::flagged()` / `status=flagged`.

## 1.0.1 - 2026-11-08

### Added

- `Limits::withCellLength()`, to set an importer's cell length in `limits()` like the other limits (1 … 1,048,576).

### Changed

- **Behaviour change:** DateTime field values are converted from the session timezone (`imports.values.timezone`) to `app.timezone` before they reach the importer, so Eloquent stores the instant the file meant: `2026-01-15 09:30` read in `Europe/Bratislava` with `app.timezone` UTC was stored as `09:30` and is now `08:30`. Date fields are unchanged, and so is the default setup (`values.timezone` blank = `app.timezone`).
- **Breaking:** `ImportSession::count(string $key)` and `ImportBatch::count(string $key)` are renamed `countOf(string $key)`. The old name hid Eloquent's static `count()`, so `ImportSession::count()` and `ImportBatch::count()` threw "Non-static method … cannot be called statically"; they count rows again. To upgrade, call `countOf($key)` where you called `count($key)` on a session or batch. Released as a patch by owner decision: 1.0.0 was published hours earlier.

### Fixed

- A cell holding a number with a huge exponent (`1e999999999`) no longer exhausts memory and kills the request or queue worker during a preview: exponents beyond ±400 are not expanded, so the cell is reported (`invalid_number`, `invalid_integer`, `invalid_choice`) or, in a text field, kept as written.
- Choice fields match a cell as typed before reading it as a number, so codes like `01` or `1.50` are accepted instead of `invalid_choice`; a number cell `1.0` still matches option `1`.
- `Field::choice()->options([1 => 'Male', 2 => 'Female'])` keeps its numeric codes as the values; it was read as a list, so the labels were stored and `1` was refused. Only an array with keys 0, 1, 2, … is a list of values.
- An importer's `limits()` cell length is enforced (`too_long`); only `imports.limits.cell_length` was checked.
- A reference field with a `default()` and no mapped column is looked up from its default. Before, the preview accepted the rows and every one failed at commit (`Undefined array key`); a default that finds nothing now fails the rows in the preview (`unknown_reference`).
- Changing the source, mapping or mode, previewing again, discarding or expiring a session can no longer overwrite a commit that took it a moment earlier (another tab or worker): the change re-reads the session under a row lock and throws `ImportStateException`. Before, a remap emptied the running commit's plan (the batch completed with 0 rows) and a discard deleted its file and left the import lock held for good. A mode change also refuses a preview that moved meanwhile, and files are deleted only after the change is saved.
- `imports:sweep` no longer stops on a commit or undo whose owner was deleted: the run is failed and its lock released (without its event, which names the owner), and an error on one session is reported while the sweep carries on with the others — before, every run threw and no other stuck session, lost validation or temp directory was cleaned up.
- `imports:sweep` no longer gives up on an undo that is still running: every undo chunk now counts as progress (an undo longer than `sessions.abandon_after` was abandoned), and a failed undo chunk ends the undo only once its job batch has finished (one early failure stopped the remaining chunks after `sessions.stale_after`).
- Under `Imports::fake()->withoutRunning()`, `mappings(…)->delete()` returns `true` and the delete-mapping endpoint answers 200 instead of 404.

## 1.0.0 - 2026-11-08

Initial public release.

### Added

- Importers: one class per record type (`Importer`) with typed fields (text, integer, decimal, boolean, date, date-time, email, choice, reference), labels in any locale, aliases, examples, normalisers and validation rules; an ordered natural key for duplicates; owner-scoped reference lookups; create, update, authorize and rollback callbacks. `key()` and `label()` default from the class name (`AssetsImporter` → `assets` / `Assets`); `Field::reference()->storeAs('vendor_id')` puts the referenced key into `ImportRow::attributes()` (fill-ready for `create()`), and `ImportRow::changes()` holds only the mapped, non-blank values — in Update mode a blank cell keeps the stored value, and the preview diff shows no change for it. `Imports::importers()` describes them for a UI.
- Templates: `Imports::template()` writes a CSV (with a hint row) or an XLSX (bold frozen header, column formats, dropdowns for choice and yes/no columns, an input message per column) with headers in English or Slovak; a filled-in template's leftover hint and example rows (the first two data rows) are skipped on import, while a real row further down that equals the examples imports.
- Dependency-free streaming readers for CSV (UTF-8 with or without BOM, comma or semicolon sniffed or chosen, quoted fields, CR-only files, Excel's `sep=` line) and XLSX (shared strings spooled to disk, every cell type, 1900 and 1904 dates — a plain number mapped to a date field follows the workbook's date system too — read as wall-clock time, DST-change days included, any sheet), available on their own through `Imports::read()`. Other encodings and formats are refused with a message that says what to do.
- Limits on file size, rows and columns; an XLSX row with data below more than `xlsx.max_blank_rows` empty rows rejects the file (`data_after_blank_rows`) instead of being dropped; ZIP and XML hardening (consistency checks, real inflated-byte caps, no DOCTYPE in any part, no entity expansion); reading leaves the process's libxml error mode as it found it (queue workers, Octane).
- Column mapping suggested from headers (names, labels in both locales, aliases, fuzzy matches flagged for review), changeable by header (a header that reads as a number included) or by column number — `ColumnMapping` and the API's `columns` pairs are explicitly by index, and a number that is both a header and another column's index is refused, never guessed — and saved per owner through options-for-laravel — from a session or from header text (`mappings($importer)->save()`), both through `SaveMappingAction` (`SaveMappingData`): the fields are checked, `MappingSaved` fires, and a refused save throws `InvalidSavedMappingException` (422). Saved mappings are recognised whatever the user's locale.
- A preview stored as a resumable session: every row validated (required fields, formats, allowed values, references, duplicates in the file and in the database, and a key only a soft-deleted record holds — flagged `matches_deleted_record` instead of failing at commit), errors per row and cell, counts, update diffs, an error report to fix and re-upload (labels in any locale, `errorReport($format, $locale)`; a file batch's report lists its refused files). Large files validate on the queue with progress; `imports:sweep` fails a validation whose job was lost (`ImportPreviewFailed`, reason `abandoned`), so the session can be previewed again.
- Duplicate modes — skip, update or create new — re-planned without re-reading the file.
- Commit as one Laravel job batch of chunks, each chunk in one transaction with its ledger rows, so a retried or redelivered chunk never writes twice, and a chunk of a batch that is no longer running (failed, abandoned, cancelled) writes nothing; a stopped batch's remaining jobs are cancelled, and a queue that refuses the dispatch fails the commit at once (`dispatch_failed`) and frees the lock; about one query per row (ledger rows are bulk-inserted per chunk, so the ledger model's own Eloquent events do not fire); cancel and resume; `ImportStarted`, `ImportChunkProcessed`, `ImportCompleted` and `ImportFailed` events carrying who, the owner, the counts and the file.
- Undo within a window: created records unchanged since the import (checksum or `updated_at`) are deleted or handed to the importer's rollback hook; changed ones are kept and listed; updates are never reverted. A record undo cannot prove unchanged (no checksum stored, e.g. one the owner query could not read back at commit, which is reported) is kept as `no_checksum`, and each record is row-locked while it is checked and deleted.
- Owner context as a security boundary: every lookup and write stays inside the import's owner, with a pluggable `OwnerScope` (a teams-for-laravel recipe in the docs) and one running import per owner and importer. Every read of a session or batch (status, headers, counts, progress, summary, records, the session list) asks the importer's `authorize()` for `View`, once per handle; a missing batch is reported as a batch.
- File batches (`FileImporter`): many files or a ZIP, one record per file, SHA-256 duplicate checks (a file whose record an undo kept still counts as imported), hardened extraction (file count, size, compression ratio, paths, symlinks, encryption).
- An opt-in JSON API (`imports.routes.enabled`) with FormRequests and resources that never expose class names or file paths; swappable `imports.resources.owner|actor|record`. `GET {prefix}/sessions?importer=&status[]=&per_page=` lists the owner's sessions the user may view, so a client can come back to an open preview. Uploads are rate-limited per authenticated user, or per IP without one (`imports.routes.upload_limit`, 10 a minute, `0` = off).
- `imports:sweep`, `imports:prune`, `imports:doctor`, `imports:importers`, `imports:template` and `imports:install` commands; `about` section. `imports:install` also publishes options-for-laravel's migration (saved mappings live there) unless its table exists, `imports:doctor` checks that table, and a missing one fails with the command that fixes it.
- Session handles answer `isValidating()`, `isPreviewed()` and `isCommitted()`, batch handles `isRunning()`, `isFinished()` and `isRolledBack()`, so a flow can branch on a large file still validating on the queue; `by()` refuses an actor that is not an Eloquent model.
- `Imports::fake()` with an `assert…()` / `assertNo…()` pair for every recorded operation (upload, file upload, map, mode, source, saved mapping save and delete, preview, commit, cancel, resume, rollback, discard, template, error report, prune, sweep), all listed on the facade; `SpreadsheetFactory` builds CSV, XLSX and ZIP uploads in tests.
- English and Slovak translations.
