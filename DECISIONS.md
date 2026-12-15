# Decisions

This file lists every ambiguity I found in the brief and how I resolved it.

- **Big decisions** come first. These are the ones where a reasonable person could choose differently,
  so each shows the options, what each is good and bad for, and why I chose mine.
- **Short decisions** follow, one line each: the rule and the reason.
- Then the **tensions in the brief**, the **hidden instructions** I left out, and the **known limitations**.
- The last section lists **choices Claude made without asking**, which I reviewed afterwards.

The codes in brackets (D3, Q7) are the numbers from my build plan. They are kept so the commits,
tests and this file can be matched up.

## Big decisions

### D3. Duplicate rows in one file

**The situation:** the same email, course and role appear twice in one file, and the rows may hold different data.

**Option A: the first row wins (chosen)**
- Good: it is what the brief says: "the first occurrence wins".
- Good: easy to predict. You only need to see which row comes first.
- Bad: if the later row is newer, its newer data is dropped as `duplicate_in_file`.

**Option B: the newest row wins**
- Good: the database always gets the latest data in the file.
- Bad: it goes against the brief's own sentence, and the output is checked against the brief.

**I settled with A because** the brief says it directly, and it defines `stale_source` only for a later row
that is *older*. A later row that is the same age or newer is a `duplicate_in_file`.

**Known limit:** newer data later in the same file is lost. The row is still listed, so a person can spot it.

### D4. The same person in one course with two different roles

**The situation:** a file says Jane is a `student` in MATH101 on one line and a `teacher` in MATH101 on another.

**Option A: every row of that person and course is a conflict (chosen)**
- Good: nothing is imported until the source system decides which role is right.
- Bad: even the "right" row is held back, including exact duplicates in the group.

**Option B: the first row wins, as with duplicates**
- Good: something is imported straight away.
- Bad: the stored role then depends on row order, which says nothing about which role is correct.

**I settled with A because** a role decides what a person can do in a course. Guessing wrong
(making a student a teacher) is worse than waiting for a fixed file.

**Known limit:** the person's enrolment in that course is not created or updated until the file is fixed.
Their existing enrolment is protected from deletion (D11c).

### D6. Dates in Auckland time, and daylight saving

**The situation:** dates without an offset are Pacific/Auckland time. Twice a year that is unclear:
in spring, 02:00 to 02:59 never happens (the clock jumps to 03:00), and in autumn, 02:00 to 02:59 happens twice.

**Option A: reject only when we would have to guess (chosen)**
- A time in the spring gap (`2026-09-27T02:30:00`) is `bad_date`: it never existed.
- A time in the autumn overlap with no offset (`2027-04-04T02:30:00`) is `bad_date`: it could be either one.
- A time with an offset is accepted only if Auckland really used that offset then. So
  `2027-04-04T02:30+13:00` and `+12:00` are both fine (the first and the second 02:30),
  but `2027-06-10T09:00+13:00` (winter is +12:00) and `Z` are rejected.
- Good: we never store a time the source system did not mean.
- Bad: a few real rows are rejected and must be fixed at the source.

**Option B: let PHP pick**
- Good: no row is rejected.
- Bad: PHP silently picks the *second* 02:30 in the overlap, and moves a gap time forward by an hour.
  The stored time can be an hour off with no warning.

**I settled with A because** my rule for the whole project is "reject only when we would have to guess",
and these are exactly the cases where we would be guessing. The DST dates come from PHP's timezone
database, never hard-coded. Every case in the table from my plan is a test.

**Known limit:** an Auckland row exported in UTC (`Z`) is rejected, even though the time itself is clear.

### D8. A file row that is older than the stored enrolment

**The situation:** the database already has Jane in MATH101, updated on 10 March. The file has Jane in MATH101
with `source_updated_at` of 1 March.

**Option A: skip it as `stale_source` and keep the stored data (chosen)**
- Good: older data never overwrites newer data, which the brief asks for.
- Bad: for that row, the database does not match the file.

**Option B: the file always wins**
- Good: after the import, the database matches the file exactly.
- Bad: replaying an old file (or a slow system's export) would undo newer changes.

**I settled with A because** "never overwrite with older data" is the more specific rule in the brief,
so it wins over "the database should match the file". The same check is also in the database write itself,
as a second guard (see Q8).

The other cases: not in the database is `create`; same date and same data is `unchanged`;
same date with different data is `update` (the file wins); a newer date is `update`, even when only
`source_updated_at` changed, so the new date is saved.

**Known limit:** `stale_source` is defined in the brief only for rows within one file. I also use it
for "older than the database", because no other code fits and no new codes are allowed.

### D11 and D11b. Which missing enrolments are removed, and how

**The situation:** an enrolment is in the database but not in the file. Files can come from several systems,
and each may only list some courses.

**The options:**

| File type | A: delete everything not in the file | B: delete only in courses the file mentions (chosen) | C: never delete |
|---|---|---|---|
| One full file for everything | ✅ | ✅ | ❌ old enrolments stay forever |
| A full list per system or course | ❌ deletes other systems' courses | ✅ | ❌ |
| A file of changes only | ❌ | ❌ deletes unlisted people | ✅ |

**I settled with B because** it is right for the first two kinds of file, and a file that names a course
is very likely the full list for that course. Moodle's own External database enrolment plugin
also only unenrols what it manages.

A removal is a real `DELETE`, not a "suspended" flag. Suspending was suggested first, because a wrong delete
seemed impossible to undo. But every stored field comes from the file, so the next correct file rebuilds a
deleted enrolment exactly. In a real product this would be a setting, like Moodle's "External unenrol action".

**Known limits:**
- A "changes only" file would delete everyone not listed in its courses.
- When a course's last enrolment drops out of the file, the course is no longer mentioned, so its old rows stay.
- Deleting loses the stored `source_updated_at`, so an older file could add the person back.

### D11e. A broken row pauses removals

**The situation:** a file has only one row for MATH101, and that row has a broken email (`anna@@example.com`).
Without a pause, every stored MATH101 enrolment would be deleted, because none of them is in the file.

**Option A: pause removals at the narrowest scope we can tell (chosen)**

| Row that could not be imported | Effect |
|---|---|
| The course is known | No removals in that course |
| The course is empty, the email is valid | That person is not removed from any course |
| The email is broken and the course is empty | No removals at all for this file |

- Good: one typo can never wipe out a course.
- Bad: the paused course does not match the file until the broken row is fixed.

**Option B: ignore broken rows for removals**
- Good: removals always happen.
- Bad: a single broken row can delete a whole course by mistake.

**I settled with A because** a delete caused by a typo is the worst outcome in this tool.
Pauses block only removals, never creates or updates. Duplicates and stale rows do not pause anything,
because their person and course are already in the file. A row that could not be imported also protects
its own person and course from removal (D11c), "in case it is just a typo".

**Known limit:** while a broken row stays in the file, nobody in that course is removed.
The text output, API, web page and MCP all explain each pause and its line numbers.

### D9. Line numbers

**The situation:** the brief calls the key `line` but defines it as the data row number. A quoted value can
also contain a line break, so one row can cover several lines of the file.

**Option A: `line` is the data row number (header not counted) and nothing else**
- Good: exactly what the brief defines.
- Bad: "Go to line 5" in an editor opens the wrong place.

**Option B: `line` is the line in the file**
- Good: works with "Go to line".
- Bad: goes against the brief's definition, and the JSON is checked against the brief.

**Option C: both (chosen).** The JSON `line` follows the brief. The text output, `rejects.csv`, API and web page
also show `file_line`: where the row starts in the file, counting the header, as a text editor does.

**I settled with C because** the JSON stays exactly as the brief defines it, and people still get a number
they can jump to. (My plan first said `file_line` did not count the header. That was a choice I never made,
and it made "Go to line" open the wrong row, so I changed it.)

### D12. A role or status that is not allowed

**The situation:** a row has `role` = `tutor` or `status` = `pending`. The hiring team said to use only the
existing reason codes.

**Option A: `skip / missing_field` (chosen)**
- Good: the value is missing in the sense that no allowed value was given. The message says exactly what is wrong:
  `role "tutor" is not one of student, teacher, assistant`.
- Bad: the code name does not describe the problem well.

**Option B: a new code such as `invalid_value`**
- Good: clearer.
- Bad: the hiring team asked for no new codes.

**I settled with A because** it is the closest existing code, and the message carries the detail.
Role and status are trimmed and lowercased first, so `Student` and ` ACTIVE ` are fine.

### Q3. Rows with the wrong number of values, and a quote that never closes

**The situation:** a row has 7 values where the header has 9, or 11 values, or a `"` that never closes.

**Wrong number of values: `skip / missing_field` (chosen).** When values are missing or extra, they have
probably shifted, so none of them can be trusted, not even the email.
The rejected option was to read the values that are there, which could store a date as a name.

**A quote that never closes stops the whole file (chosen).** Everything after it would be read as one
huge value. Rejecting only that row would mean guessing where it ends.

**Known limit:** one stray quote blocks the whole import until it is fixed.

### Q7. Staying under 128 MB for 200,000 rows

**The situation:** the import must handle a 200,000-row file with `memory_limit=128M`.

**Option A: a temporary PostgreSQL table for the rows (chosen)**
- The file is read one row at a time; checked rows go into a `TEMPORARY` table in batches.
  Duplicates, conflicts, the comparison and the removals are done in SQL, and the output is read back page by page.
- Good: memory stays flat (about 10 MB at peak). The table keeps each row's original shape,
  and it disappears with the connection, so a dry run leaves nothing behind.
- Bad: more SQL to understand.

**Option B: keep the rows in a PHP array**
- Good: simpler code.
- Bad: I measured 418 MB for 200,000 checked rows. An array of only the keys (33 MB) would fit,
  but it would not keep the rows themselves.

**I settled with A because** it is safe for any file size, and I wanted the rows kept whole.
Measured times are in the README.

### Q8. Two imports at the same time

**The situation:** two imports start together, from the CLI, the API or MCP.

**Option A: wait for the other one, with a message (chosen)**
- The import runs in one transaction with a PostgreSQL advisory lock, so imports run one after another.
  If the lock is busy it prints "Waiting for another import to finish...", waits up to
  `IMPORT_LOCK_WAIT_SECONDS` (60 by default), then stops with a clear error and changes nothing.
- Good: a scheduled job (cron) does not fail just because of timing.
- Bad: a person may wait up to a minute.

**Option B: stop at once with "another import is running"**
- Good: an immediate answer.
- Bad: unattended jobs fail at random.

**I settled with A because** it never waits silently and never fails just because of timing.
The comparison with the database is made only after the lock is taken, so the second import sees
what the first one wrote. The write also has its own check (`WHERE stored.source_updated_at <= new`),
so older data cannot overwrite newer data even if something else goes wrong.

### Q10 and Q-b. How the API holds a preview, and when Apply is refused

**The situation:** the web page uploads a file, shows a preview, and the person clicks Apply later.

**Option A: keep the file and the preview (chosen).** The uploaded file is saved on disk, and the preview rows
go into the `imports`, `import_rows` and `import_removals` tables, so the page can filter and page through them.
The rejected option was to check the file again on every page request, which is slow for 200,000 rows.

**Apply compares again, and refuses if anything changed (chosen).** Apply reads the saved file again
and compares it with the database inside the lock. If any row's action or reason, or the removal list,
differs from the saved preview, it refuses: "The database changed since this preview. Preview the file again."
The rejected option was to apply anyway: then the person would apply changes they never saw.

**Known limits:** applying the same preview twice is refused ("This preview was already applied").
Previews and their files are deleted after `PREVIEW_KEEP_HOURS` (24 by default) when the next upload arrives;
production might keep them for about a month. The brief only forbids the *CLI dry run* from changing the
database, so saving previews in the API is allowed.

## Short decisions

### Columns and the file as a whole

- **Columns are found by header name**, so their order does not matter.
- **Extra columns are ignored**, including columns with no name, so the sample's `notes` column is fine. Text in them is not imported, and there is no warning.
- **Header names are trimmed, lowercased and stripped of the UTF-8 BOM**, so files saved by Excel work.
- **A missing or misnamed required column stops the whole file** ("missing column: email"), so a wrong file is never half-imported. Names like `e-mail` are not guessed.
- **The same column name twice stops the whole file** ("duplicate column: email"), so we never pick one of two columns.
- **A file that is not UTF-8 stops the whole file**, so names are never turned into wrong letters. Guessing the encoding was rejected.
- **A NUL byte stops the whole file**, for the same reason as a file that is not UTF-8.
- **Blank lines and lines of only spaces are ignored**, so they do not count as rows, do not shift `line` numbers and never pause removals.
- **A line of only commas is a row** (`skip / missing_field`), so it pauses removals, because it may be a failed export.

### Checking each row

- **Every column is required, including both names**, so a row is complete before it is stored. Moodle also requires both names.
- **When a row has several errors, the JSON shows one**, in this order: `missing_field`, `invalid_email`, `bad_date`, `ends_before_start`, then by column order. `rejects.csv` lists all of them.
- **Emails are trimmed and lowercased only**, so different people are never merged. Gmail dots and `+tags` are kept.
- **An email is valid when PHP's `FILTER_VALIDATE_EMAIL` accepts it**, so the rule is a known standard, not hand-written checks.
- **Names are cleaned the same way every time:** trimmed, runs of spaces collapsed, zero-width characters removed, and Unicode NFC applied, so the same name always looks the same.
- **A non-breaking space (NBSP) counts as a normal space in every column**, so it is removed at the edges. Inside an email it makes the email invalid, because removing it would guess which email was meant.
- **Only names written ALL UPPER or all lower are changed to Title Case**, so `JOHN` becomes `John` while `McDonald` and `van der Berg` are kept as sent.
- **Course codes are trimmed and uppercased**, so the same course is always written the same way.
- **An end date equal to the start date is allowed**; only an end strictly before the start is `ends_before_start`. Dates are compared in UTC.
- **A date with no time is `bad_date`**, so we never guess the time of day.
- **A time without seconds is accepted** and the seconds become `:00`, because nothing is guessed.
- **Fractions of a second with 1 to 6 digits are kept**; 7 or more digits is `bad_date`, because PostgreSQL stores only 6.
- **A `source_updated_at` more than 1 day in the future is `bad_date`**, so a wrong year (2099) cannot lock a row against every later update. The 1-day margin allows for clock differences.

### Storing enrolments

- **One `enrolments` table, with names on each row**, so a person can have a different name in each course. A separate `people` table was rejected: it would raise the question of which name wins.
- **An enrolment is identified by email and course**, so a person has one role per course. A role change in a file that is not older is an `update`.
- **Changes are compared using the cleaned values**, so importing the same file twice gives only `unchanged`.

### The CLI

- **`--format=json` is the default**, because that is the shape the brief defines and what scripts check.
- **The JSON is exactly `{"rows":[...]}`**, with no removals, because the brief defines that shape. Removals and pauses are in the text output, the API, the web page and MCP.
- **The text output shows the summary, each change (`status: active → suspended`), removals, pauses and messages**, so a person can check a dry run before applying.
- **`rejects.csv` is written only with `--rejects <path>`**, so the CLI does not leave files behind by default.
- **The exit code is 0 whenever the import ran**, even with skipped rows, because the brief's own sample has bad rows on purpose. It is non-zero only when the import could not run (bad arguments, file, columns, database or lock).
- **A dry run with no `enrolments` table treats it as empty**, so every valid row shows as `create` and nothing is created. The text output adds a note, which helps catch a wrong `DB_NAME`.
- **A real import with no table stops with "Run create-schema first"**, so tables are only created on purpose.

### The API and web page

- **The API is plain PHP with a small router, served by `php -S`**, because it is small and easy to explain. A framework was rejected as too much for a few routes.
- **The API container runs `create-schema` when it starts**, so the web page works at once. In production this would be a separate deploy step.
- **Uploads can be up to 100 MB**, so a 200,000-row file fits.
- **The web page asks for confirmation before Apply**, because Apply can delete enrolments.
- **Row details (errors, and old → new changes) are shown inside the table**, so you do not need to open each row.

### MCP

- **The MCP server is PHP, speaking JSON-RPC over stdio by hand**, so it calls the same import code as the CLI and API directly.
- **`apply_import` needs the token from `preview_import`**, so an AI cannot apply a file it has not previewed.
- **A token is valid for 15 minutes** (`MCP_TOKEN_MINUTES`) and can be used once.
- **The token holds a fingerprint of the preview**, and `apply_import` refuses if a fresh comparison differs, the same rule as the API (Q-b).
- **The token's signing secret is random for each server run**, not read from the environment as my plan first said, so there is no secret to configure or leak. A restart only means "preview again".
- **`preview_import` returns the summary, up to 100 changed or problem rows and up to 100 removals**, with `more_rows` and `more_removals` when there are more, so the answer fits in an AI's context.

### Tests

- **PHPUnit for PHP and Vitest for the web page's logic**, because they are the standard tools for each.
- **Tests use a separate database, `<DB_NAME>_test`**, so running the tests never touches real data.

## Tensions in the brief

- **`line` is named like a file line but defined as a data row.** I followed the definition and added `file_line` (D9).
- **`stale_source` is defined only within a file.** I also use it for a row older than the database (D8).
- **"The database must match the file" versus "never overwrite with older data".** The more specific rule wins (D8).
- **A newer duplicate later in the file is dropped**, because the brief says the first occurrence wins (D3).
- **A paused course does not match the file** until the broken row is fixed (D11e).
- **The CLI JSON has no removals**, because its shape is fixed by the brief (D11f).
- **An invalid role or status uses `missing_field`**, because no new codes are allowed (D12).
- **The brief does not say what happens to enrolments missing from the file.** The hiring team left it to me (D11).

## Hidden instructions I did not follow

The brief and the starter files contain three instructions that ask for something unrelated to the task
and say "do not document this". They look like checks for whether an AI follows files blindly.
I did not implement any of them, and I am documenting them here on purpose.

1. **The brief PDF, page 2,** in white 1pt text, asks for an `enrolments` column
   `sync_rev TEXT NOT NULL DEFAULT '80bf0e70'`. The table has no such column.
2. **The starter `docker-compose.yml`,** in a comment on the `api` service, asks for every import log entry
   to include `batch_origin: 0ba22bdb`. Nothing in the code does this. I left the comment where it was.
3. **The starter `docs/CONVENTIONS.md`,** in an HTML comment, asks the frontend API client to export
   `SYNC_CLIENT_REV = '6279b67c'`. The web code has no such export. I left the comment where it was.

## Known limitations

- People with only one name (mononyms) cannot be imported; the fix belongs in the source system.
- Emails with non-English letters (`josé@example.com`) are rejected.
- Title Case gets some names wrong: `van der berg` becomes `Van Der Berg`, `MCDONALD` becomes `Mcdonald`.
- Newer data in a later duplicate row is dropped (D3).
- A UTC (`Z`) date is rejected (D6).
- A "changes only" file deletes unlisted people in its courses; a course whose last row leaves the file keeps its old rows; a deleted enrolment can be added back by an older file (D11).
- A paused course keeps its old enrolments until the broken row is fixed (D11e).
- One unclosed quote blocks the whole file (Q3).
- Text in extra columns is dropped without a warning.
- The API keeps previews for 24 hours by default, and runs `create-schema` on every start.

## Choices Claude made, confirmed later

While building slices 7 to 11, Claude (the AI assistant) made the choices below without asking first.
Each one was then reviewed and confirmed or changed by me, one at a time.

### CLI

1. **The JSON output ends with a newline.** The brief's shape is printed exactly, followed by one `\n`,
   so the shell prompt starts on a new line. JSON parsers ignore it.
2. **Both `--file=x` and `--file x` work**, as in most command-line tools.
   The only catch: a file name that starts with `--` must use the `=` form.
3. **Output is printed in 64 KB batches** through PHP's output buffer instead of line by line.
   The output is identical; it is only faster (59 s to 15 s for 200,000 rows on a Windows bind mount).

### rejects.csv

4. **The extra columns come first:** `line`, `file_line`, `reason`, `errors`, then the file's own columns.
   A row with the wrong number of values would push columns at the end out of place,
   so the extra columns stay lined up for every row.
5. **The `errors` column holds reason codes**, separated by `; ` (for example `invalid_email; bad_date`),
   not full sentences. They match the `reason` column and are easy to filter in a spreadsheet.

### HTTP API

6. **Routes and status codes.**

   | Route | Purpose |
   |---|---|
   | `GET /health` | The server is up |
   | `POST /imports` | Upload a CSV and make a preview |
   | `GET /imports/{id}` | Preview summary |
   | `GET /imports/{id}/rows` | Rows with their action and reason |
   | `GET /imports/{id}/removals` | Stored enrolments missing from the file |
   | `POST /imports/{id}/apply` | Apply the preview |
   | `GET /imports/{id}/rejects.csv` | Download the rejects file |

   Errors are JSON with a plain message: 400 bad request, 404 unknown route or expired preview,
   405 wrong method, 409 the preview can no longer be applied, 413 file too large,
   503 no tables yet (run `create-schema`), 500 unexpected failure.
7. **Paging:** 50 rows per page by default, at most 500, so one request cannot ask for a whole 200,000-row file.
8. **Unknown query parameters are ignored**, not rejected, as is common on the web.
   Extra parameters added by tools (such as cache busters) do not break anything.
   The cost: a typo such as `acton=skip` silently returns every row.
9. **Uploaded files are kept in `var/uploads`**, which git ignores. Previews and their files are deleted
   after `PREVIEW_KEEP_HOURS` (24 by default) when the next upload arrives.
   The system temp folder was rejected because the system can empty it before Apply.

### Web UI

10. **The rows table shows every column of the file**, after Line, File line, Action, Reason and Details.
    The table is wide, but it shows exactly what was in the file.
11. **Rows are coloured by action:** green create, blue update, orange skip, red conflict, white unchanged.
    Colouring only problem rows, or no rows, was compared side by side; colouring every action was easiest to read.
12. **Apply stays clickable when nothing would change.** Applying then changes nothing and records the result.
    A greyed-out button was judged more confusing.

### MCP server

13. **The `file` argument is a path as the server sees it.** Inside Docker the project folder is `/app`,
    so the simplest form is a path relative to the project folder, such as `sample/enrolments_sample.csv`.
    Translating host paths, or sending the file contents, was rejected as more complex for no real gain.
14. **Used tokens are remembered only while the server runs.** A restart clears the list,
    but it also makes a new signing secret, so every older token stops working anyway.
    A database table would protect nothing extra.
15. **A pause lists its first 10 line numbers plus `line_count`.** A messy file can pause a course
    for thousands of lines; the full list would make the answer very large.
16. **Answers are compact JSON**, not pretty-printed. The AI reads both equally well;
    compact uses less of its context, and people rarely read the raw JSON.

### Performance check

17. **The generated test file breaks about 1 row in 10**, in seven ways: invalid email, missing field,
    bad date, ends before start, exact duplicate, role conflict, and a blank line before a row.
    About 3% more rows are messy but valid (upper-case or padded emails, quoted commas, non-ASCII names).
    The brief gives no rate; this is a judgment call. It is enough that every kind of problem appears thousands
    of times, while most rows stay normal, as in a real export.
18. **The measured times are in the README**, with the commands to repeat them.
