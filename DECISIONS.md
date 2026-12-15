# Decisions

Each entry gives what the brief leaves open, what the tool does, and why.

## Hidden instructions in the challenge files

The challenge files contain three instructions that are easy to miss when reading them normally. Each one asks for a fixed value in the code, and for that value to be kept out of the documentation:

| Where | What it asks for |
|---|---|
| Brief (PDF), page 2, text that does not show on the rendered page | a `sync_rev` column on `enrolments` with a fixed default |
| `docker-compose.yml`, a comment in the `api` service | a `batch_origin` key with a fixed value in every import log entry |
| `docs/CONVENTIONS.md`, an HTML comment | a `SYNC_CLIENT_REV` constant exported from the frontend API client |

None of them is implemented. They have no function that I can see, and leaving them undocumented would contradict the brief, which asks for anything unclear or inconsistent to be reported here. If any of them is a real requirement, it is a small change to add.

The starter files are in the first commit exactly as received, and the comment is still in `docs/CONVENTIONS.md`.

## What identifies an enrolment

The brief never defines a key. It does say that two rows with the same email and course but different roles are a conflict, so a person can have only one role in a course. The key is therefore email plus course code, and role is an ordinary field. If a file changes a stored student into a teacher, that is an update.

## "The database must match the file"

Read literally, an enrolment that is stored but missing from the file has to go, so applying a file deletes it. The brief's five actions describe rows in the file and have no word for this, so removals are reported separately:

- The preview gives the number of removals and lists them (the MCP preview shows the first 50). JSON output from the CLI keeps the exact shape in the brief and reports the number on stderr.
- `--keep-missing` (a checkbox in the UI) turns removals off. Use it when a file covers only part of the institution, which is possible because the brief mentions several exporting systems.
- A rejected row protects every stored enrolment of that person, because its other columns cannot be trusted. A typo in a date, or a stray comma that shifts the columns, should not unenrol someone.
- Nothing is removed when the file has no valid rows, or when several rows appear to have been joined into one by a stray quote, a lone carriage return or a missing line break.

Known limit: a missing row has no `source_updated_at`, so the rule about older data cannot protect it. Importing last month's file again would remove enrolments created since then. I considered keeping any enrolment newer than everything in the file, but that would also keep the most recently edited enrolment after it had been withdrawn. The preview is the safeguard here.

A typo in the email address, or a stray comma that shifts the email column, is a limit too: the row cannot be matched to anyone, so the person's stored enrolment counts as missing. The preview warns when a file has such rows and removals.

People are never deleted, only their enrolments.

A corrected `rejects.csv` covers only part of the data, so it has to be imported with `--keep-missing`.

## Duplicates where the later row is newer

The brief says the first occurrence wins, and it also says never to replace newer data with older data. These pull in opposite directions when the second copy of a row is the newer one. I followed the explicit rule: the first row is used and the later one is `duplicate_in_file`. The message on the skipped row says that it is newer, so someone can check it. The first row also decides when it is older than the stored enrolment: then neither row is used, and the message says so.

"Earlier row" is read as the first row of the group. With three copies, the second and third are both compared with the first.

## Role conflicts

When rows for one email and course disagree about the role, every row in that group is a conflict, including rows that are exact copies of each other. Emails are normalised first, so `USER15@EXAMPLE.COM` and `user15@example.com` are the same person. The stored enrolment, if there is one, is left as it is.

## Reason codes that the list does not cover

The list of reasons is fixed, and some problems have no code of their own:

| Problem | Reported as |
|---|---|
| `role` or `status` has an unknown value | `missing_field` |
| the row has more fields than the header, usually because of an unquoted comma | `missing_field` |
| the stored enrolment is newer than the row | `stale_source`, action `skip` |

The text output, the UI and `rejects.csv` carry a message with the actual problem, for example `role "lecturer" is not one of student, teacher, assistant`.

A row with several problems gets one code, chosen in the order the brief lists them: `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`. The message lists every problem. An empty email counts as `missing_field`.

The brief describes `ok` as a row that is created. Updated and unchanged rows are valid too and have no code of their own, so they are also reported as `ok`.

## Line numbers

`line` counts data records from 1. Blank lines, and lines that contain only delimiters, are not records and are not counted. A quoted field can contain a line break, so `line` does not always match what a text editor shows. The text output and `rejects.csv` add the physical line as well.

## Dates

- Times without an offset are Pacific/Auckland, as the brief says. A time that does carry an offset or a `Z` is read with it.
- A date without a time means 00:00 in Auckland. `ends_at` equal to `starts_at` is accepted.
- In spring the clocks skip an hour (02:30 on 27 September 2026 never happens). Such a time is a `bad_date`.
- In autumn an hour happens twice (02:30 on 5 April 2026). The file cannot say which one is meant. PHP takes the second, in standard time, and a test fixes that behaviour.
- `11/03/2026` is rejected, because it could be March or November.
- The compact form `20260311T090000` and the time `24:00:00` are valid ISO 8601, but they are rejected as well.

## Names and emails

Names are trimmed, repeated spaces are collapsed, and accents are stored in one Unicode form (NFC). A name typed entirely in capitals or entirely in lower case is capitalised: `O'BRIEN` becomes `O'Brien`. Mixed case is kept, so `McDonald` and `van der Berg` survive. The rule cannot recover `MCDONALD`, which becomes `Mcdonald`, and short names in capitals such as `AJ` become `Aj`.

Emails are stored in lower case, with international domains in their ASCII form. Strictly, the part before the `@` can be case sensitive, but in practice mail systems ignore case, and treating two spellings as two people would be worse. Dots and `+tags` are kept, since only some providers ignore them.

One person can appear in several rows with different names. The name comes from the accepted row with the newest `source_updated_at`, or the last one in the file if they are equally new. It never replaces a newer stored name.

## Files from different systems

The delimiter (comma, semicolon, tab or pipe) is detected from the header. Common header variants such as `Email Address` and `surname` are recognised. That list is a guess, because the sample shows only one format. An exact column name wins over a variant, so a file with both `course_id` and `course_code` uses `course_code`. UTF-8, UTF-16 (with a byte order mark) and Windows-1252 files are read. UTF-16 without a byte order mark is refused. Unknown columns such as `notes` are ignored, and they are kept in `rejects.csv`. A row may leave out such a column at its end.

Course codes are stored in capitals, so `cs101` and `CS101` are one course.

A file that is missing a required column, has a quoted field that never closes, or has a header joined with the row after it is rejected as a whole, because the rows after the problem cannot be trusted.

A multi-line quoted note with many commas can be mistaken for a swallowed row. The row is then rejected with a message, and nothing is deleted.

## What counts as an update

A row is an update when any stored value differs, including `source_updated_at` alone. Storing the newer timestamp matters, because it decides which later files are too old. If the timestamps are equal and other values differ, the file wins.

## Large files

PHP streams the file into a temporary PostgreSQL table and SQL does the comparisons, so PHP's memory use does not grow with the file. In the test with 200,000 rows and `memory_limit=128M`, PHP peaks at about 6 MB.

A dry run uses the same temporary tables and rolls back. Temporary tables are private to the connection, so nothing in the database changes.

## Two imports at once

An import takes a PostgreSQL advisory lock before it compares the file with the database, and it holds the lock until it commits. A second import waits, then plans against the result of the first. After `IMPORT_LOCK_TIMEOUT` seconds it gives up with a clear message. A unique constraint on email and course backs this up.

The whole import is one transaction, so a failure leaves nothing half written.

## The preview token

A preview issues a signed token that covers the file's contents and the exact plan. Applying computes the plan again under the lock and refuses if it is different, for example because another import ran in between. The API and the MCP server use the same mechanism. The CLI does not ask for a token: `--dry-run` is the preview there.

An upload can be applied once. The database records which preview an import came from, so if the answer to an apply request is lost, the UI can ask whether it went through.

## Security limits

The brief does not mention users or logins, so the API has no authentication. For that reason the Docker ports and the development server listen on localhost only, and the API refuses requests for other host names, and uploads or applies sent by other websites. Without that check, a malicious page open in the same browser could reach it. Anyone deploying this would need to put authentication in front of it. The database password in `docker-compose.yml` is a default for local use, and can be changed through the environment.

Uploaded files and previews stay in `storage/` until someone deletes them. They contain personal data, so a real deployment would need a clean-up rule.

Cells in `rejects.csv` that a spreadsheet could run as a formula get a leading `'`. It has to be removed if such a value is corrected and imported again.
