# Enrolment Sync

Enrolment Sync takes the CSV export from a student information system and imports the enrolments into PostgreSQL.

Each row of the file ends up with an action (`create`, `update`, `unchanged`, `skip` or `conflict`) and a reason.
If an enrolment is in the database but no longer in the file, it gets removed, but only in courses that the file mentions.
When a row is broken, removals in that row's course are paused, so one typo can't empty a course.

The same import code is used in four places.

- The CLI (`bin/sync`), which can do a dry run, print JSON or text, and write a `rejects.csv` if you ask for one
- An HTTP API that saves an upload as a preview and applies it later
- A web page (React and TypeScript) for uploading a file, filtering the preview and applying it
- An MCP server (`bin/mcp`) that lets an AI assistant preview and apply an import

I wrote down how I handled each unclear case in [DECISIONS.md](DECISIONS.md), and how I used AI in [AI_USAGE.md](AI_USAGE.md).

## Setup

You only need Docker with Docker Compose installed.

```sh
docker compose up
```

That starts three containers.

| Service | What it runs | Address |
|---|---|---|
| `db` | PostgreSQL 16 | `localhost:5432` |
| `api` | PHP 8.4, serving the HTTP API (the CLI and MCP server also run here) | http://localhost:8000 |
| `web` | The web page (Vite dev server) | http://localhost:5173 |

The first start takes a few minutes because it has to install the PHP and Node packages.
When the `api` container starts, it also creates the tables (running `create-schema` again does no harm).

If you want a different port or setting, copy `.env.example` to `.env` and change it there.
The settings are listed under [Configuration](#configuration).

## Web page

Open http://localhost:5173, choose a CSV file and upload it. The page shows how many rows got each action.
You can filter the rows by action or reason, and each row shows its line, its line in the file, and any errors or changes.
The removals and the paused courses are listed under the table. When everything looks right, click **Apply** and confirm,
and the page shows the result with a link to download `rejects.csv`.

## CLI

Run these commands inside the `api` container.

```sh
# Create the tables (the api container already does this when it starts)
docker compose exec api php bin/sync create-schema

# Dry run that changes nothing (prints JSON by default)
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run

# The same dry run as text for a person to read, with changes, removals and pauses
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=text

# Real import, with the rows that were not imported written to var/rejects.csv
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --rejects var/rejects.csv
```

The `import` command takes these options.

| Option | Meaning |
|---|---|
| `--file <csv>` | The file to import (required). The path is inside the container, where the project folder is `/app`. |
| `--dry-run` | Show the result without changing the database. |
| `--format=json` or `--format=text` | JSON gives `{"rows":[...]}` in the shape the brief asks for. Text also shows the summary, changes, removals and pauses. |
| `--rejects <csv>` | Write the skipped and conflict rows to a file, with their line numbers and reasons. |

On an empty database, the text output for the sample ends like this.

```text
Summary: 32 create, 0 update, 0 unchanged, 2 skip, 2 conflict
Will remove 0.
Removals in BIO150 paused: 1 row could not be imported (line 10)
Removals in ENG120 paused: 2 rows could not be imported (lines 15, 16)
Removals in MATH200 paused: 1 row could not be imported (line 5)
Dry run: nothing was changed.
```

If the import ran, the exit code is 0, even when some rows were skipped. It is only 1 when the import
couldn't run at all, for example because an argument is wrong, the file can't be read, a column is missing,
the database fails, or another import is still running.

## HTTP API

The API runs at http://localhost:8000. It always answers in JSON, and when something goes wrong the answer has an `error` message.

| Route | Purpose |
|---|---|
| `GET /health` | Check that the server is up |
| `POST /imports` | Upload a CSV (form field `file`) and make a preview |
| `GET /imports/{id}` | The preview's summary and pauses |
| `GET /imports/{id}/rows?action=&reason=&page=&per_page=` | Rows with their action and reason, 50 per page (at most 500) |
| `GET /imports/{id}/removals?page=&per_page=` | Stored enrolments that the import would remove |
| `POST /imports/{id}/apply` | Apply the preview |
| `GET /imports/{id}/rejects.csv` | Download the rows that were not imported |

A quick example with curl:

```sh
curl -F "file=@sample/enrolments_sample.csv" http://localhost:8000/imports
curl "http://localhost:8000/imports/<id>/rows?action=skip"
curl -X POST http://localhost:8000/imports/<id>/apply
```

When you apply, the file is compared with the database again. If anything changed since the preview, the API answers
409 and asks you to preview again, because otherwise you would be applying changes you never saw.

## MCP server

The MCP server talks JSON-RPC over stdin and stdout, and it has two tools.

- `preview_import` takes a `file` and returns the summary, up to 100 changed or problem rows, up to 100 removals,
  the pauses and a token.
- `apply_import` takes a `file` and a `token` and applies the import. The token has to come from `preview_import`
  for the same file, and it works once, within 15 minutes. It also refuses if the database changed since the preview.

To add it to an MCP client, run it in the `api` container from the project folder. For Claude Code, run this in the project folder:

```sh
claude mcp add enrolment-sync -- docker compose exec -T api php bin/mcp
```

In Windows PowerShell, put the `--` in quotes, because PowerShell removes a bare `--` before Claude Code sees it:

```powershell
claude mcp add enrolment-sync '--' docker compose exec -T api php bin/mcp
```

Then start a new Claude Code session in the same folder, check with `/mcp` that `enrolment-sync` is connected,
and ask it to preview `sample/enrolments_sample.csv`.

Other clients, like Claude Desktop or Cursor, use a JSON config instead. It needs something like this, with the
client set to start the server in this project's folder:

```json
{
  "mcpServers": {
    "enrolment-sync": {
      "command": "docker",
      "args": ["compose", "exec", "-T", "api", "php", "bin/mcp"]
    }
  }
}
```

The `file` argument is a path inside the container, so the easiest is a path relative to the project folder,
like `sample/enrolments_sample.csv`. A file from somewhere else, say your Downloads folder, has to be copied
into the project folder first.

## Tests

```sh
# PHP tests (PHPUnit), which create and use a separate <DB_NAME>_test database
docker compose exec api composer test

# Tests for the web page's logic (Vitest)
docker compose exec web npm test
```

## Configuration

Every setting is an environment variable with a default in `docker-compose.yml`.
To change one, put a different value in `.env`.

| Variable | Default | Meaning |
|---|---|---|
| `DB_USER`, `DB_PASSWORD`, `DB_NAME` | `sync` | PostgreSQL login and database |
| `DB_HOST`, `DB_PORT` | `db`, `5432` | Where the PHP code finds PostgreSQL (set in `docker-compose.yml`) |
| `IMPORT_LOCK_WAIT_SECONDS` | `60` | How long an import waits for another running import before giving up |
| `PREVIEW_KEEP_HOURS` | `24` | How long the API keeps an uploaded file and its preview |
| `MCP_TOKEN_MINUTES` | `15` | How long a `preview_import` token can be used |
| `DB_HOST_PORT`, `API_HOST_PORT`, `WEB_HOST_PORT` | `5432`, `8000`, `5173` | Ports opened on your machine |

## Code layout

| Folder | Contents |
|---|---|
| `src/Import` | The import core, which reads the CSV, checks the rows and the Auckland dates, fills the staging table and applies the import |
| `src/Cli` | `bin/sync`, with its options and its JSON and text output |
| `src/Api` | The HTTP API and its saved previews (`public/index.php` is the entry point) |
| `src/Mcp` | The MCP server and its preview token (`bin/mcp` is the entry point) |
| `src/Database` | The connection, the config and `create-schema` |
| `web/src` | The web page |
| `tests` | PHPUnit tests, in the same folders as the code |
| `scripts` | The 200,000-row file generator and the memory helper |

## Performance

I tested it with a generated file of 200,000 rows (24 MB) where about 1 row in 10 is broken in some way,
like an invalid email, a missing field, a bad date, an end before the start, a duplicate, a role conflict or a blank line.
About 3% more rows are messy but still valid. Every run used `memory_limit=128M`.

| Run | Time | Peak memory |
|---|---|---|
| `import --dry-run --format=json` on an empty database | 11 s | 10 MB |
| `import --dry-run --format=text` | 13 s | 10 MB |
| `import` into an empty database (179,336 rows written) | 14 s | 10 MB |
| `import` of the same file again (all unchanged) | 17 s | 10 MB |
| MCP `preview_import` | 17 s | 10 MB |
| API upload and preview (`POST /imports`) | 16 s | under 128 MB |
| API page of 50 rows (`GET /imports/{id}/rows`) | 0.2 s | |

Memory stays flat because PHP never holds all the rows at once. They are read one at a time, kept in a
temporary PostgreSQL table, and written out page by page.

I measured this in Docker Desktop on Windows, with PHP 8.4 and PostgreSQL 16. To repeat it, first make the test
file, then run a dry run with PHP capped at 128 MB:

```sh
docker compose exec api sh -c "php scripts/generate-csv.php 200000 > var/large.csv"
docker compose exec api sh -c "php -d memory_limit=128M -d auto_prepend_file=scripts/peak-memory.php bin/sync import --file var/large.csv --dry-run --format=text | grep -E '^(Summary|Dry run)'"
```

On an empty database it prints this (the time depends on the machine):

```
peak memory: 10.0 MB, time: 13.6 s
Summary: 179336 create, 0 update, 0 unchanged, 14993 skip, 5671 conflict
Dry run: nothing was changed.
```

`sh -c` runs the whole line inside the container, so `grep` works from any terminal, PowerShell included. The
generator writes the same file every time for the same row count and seed (`generate-csv.php <rows> <seed>`), so the
numbers should match. `peak-memory.php` only prints the memory and time when the run ends, without changing the
import code.

To check that the limit is real, run the same command with `memory_limit=4M`. It stops with "Allowed memory size of
4194304 bytes exhausted". A limit below about 2 MB, like `1M`, doesn't prove anything, because PHP needs that much
just to start, so it refuses the setting with a warning and keeps 128 MB.

Built by Farrell Ionwyn Eduardo ([github.com/Farrellbuilds](https://github.com/Farrellbuilds)).
