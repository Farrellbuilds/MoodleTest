# Enrolment Sync

Imports enrolments from a student information system's CSV export into PostgreSQL.

Every row of the file gets an action (`create`, `update`, `unchanged`, `skip`, `conflict`) and a reason.
Enrolments that are in the database but no longer in the file are removed, only in the courses the file mentions.
A broken row pauses removals in its course, so one typo can never empty a course.

The same import code is used from four places:

- a **CLI** (`bin/sync`) with a dry run, JSON or text output, and an optional `rejects.csv`
- an **HTTP API** that saves an upload as a preview, and applies it later
- a **web page** (React + TypeScript) to upload a file, filter the preview and apply it
- an **MCP server** (`bin/mcp`), so an AI assistant can preview and apply an import

The rules for every unclear case are in [DECISIONS.md](DECISIONS.md). How AI was used is in [AI_USAGE.md](AI_USAGE.md).

## Setup

You need Docker with Docker Compose. Nothing else has to be installed on your machine.

```sh
docker compose up
```

This starts three containers:

| Service | What it runs | Address |
|---|---|---|
| `db` | PostgreSQL 16 | `localhost:5432` |
| `api` | PHP 8.4: the HTTP API, and where the CLI and MCP server run | http://localhost:8000 |
| `web` | The web page (Vite dev server) | http://localhost:5173 |

The first start takes a few minutes, because it installs the PHP and Node packages.
The `api` container creates the tables when it starts (`create-schema` is safe to run again).

To change a port or a setting, copy `.env.example` to `.env` and edit it (see [Configuration](#configuration)).

## Web page

Open http://localhost:5173.

1. Choose a CSV file and upload it. The page shows the counts per action.
2. Filter the rows by action or reason. Each row shows its line, its line in the file, and any errors or changes.
3. Check the removals and the paused courses under the table.
4. Click **Apply** and confirm. The result is shown, with a link to download `rejects.csv`.

## CLI

Run the commands inside the `api` container:

```sh
# Create the tables (the api container already does this when it starts)
docker compose exec api php bin/sync create-schema

# Dry run: show what would happen, change nothing (JSON is the default format)
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run

# The same, readable by a person: each row, changes, removals and pauses
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=text

# Import for real, and write the rows that were not imported to a file
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --rejects var/rejects.csv
```

Options:

| Option | Meaning |
|---|---|
| `--file <csv>` | The file to import (required). The path is inside the container, where the project folder is `/app`. |
| `--dry-run` | Show the result without changing the database. |
| `--format=json` or `--format=text` | JSON is `{"rows":[...]}`, exactly as in the brief. Text adds the summary, changes, removals and pauses. |
| `--rejects <csv>` | Write the skipped and conflict rows, with their line numbers and reasons. |

The end of the text output for the sample on an empty database:

```text
Summary: 32 create, 0 update, 0 unchanged, 2 skip, 2 conflict
Will remove 0.
Removals in BIO150 paused: 1 row could not be imported (line 10)
Removals in ENG120 paused: 2 rows could not be imported (lines 15, 16)
Removals in MATH200 paused: 1 row could not be imported (line 5)
Dry run: nothing was changed.
```

The exit code is 0 whenever the import ran, even if some rows were skipped. It is 1 when the import could not run:
bad arguments, an unreadable file, a missing column, a database error, or another import still running.

## HTTP API

The API is at http://localhost:8000. Every answer is JSON, and errors have a plain `error` message.

| Route | Purpose |
|---|---|
| `GET /health` | The server is up |
| `POST /imports` | Upload a CSV (form field `file`) and make a preview |
| `GET /imports/{id}` | The preview's summary and pauses |
| `GET /imports/{id}/rows?action=&reason=&page=&per_page=` | Rows with their action and reason, 50 per page (at most 500) |
| `GET /imports/{id}/removals?page=&per_page=` | Stored enrolments that the import would remove |
| `POST /imports/{id}/apply` | Apply the preview |
| `GET /imports/{id}/rejects.csv` | Download the rows that were not imported |

Example:

```sh
curl -F "file=@sample/enrolments_sample.csv" http://localhost:8000/imports
curl "http://localhost:8000/imports/<id>/rows?action=skip"
curl -X POST http://localhost:8000/imports/<id>/apply
```

Apply compares the file with the database again. If anything changed since the preview, it refuses with
409 and asks you to preview again, so you never apply changes you have not seen.

## MCP server

The MCP server talks JSON-RPC over stdin and stdout. It has two tools:

- `preview_import` (`file`): the summary, up to 100 changed or problem rows, up to 100 removals, the pauses,
  and a token.
- `apply_import` (`file`, `token`): applies the import. The token must come from `preview_import` for the same file,
  is valid for 15 minutes and works once. If the database changed since the preview, it refuses.

To add it to an MCP client, run it in the `api` container, from the project folder. For Claude Code:

```sh
claude mcp add enrolment-sync -- docker compose exec -T api php bin/mcp
```

Or in a client's JSON config (set the client to start it in this project's folder):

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

The `file` argument is a path inside the container. Use a path relative to the project folder, such as
`sample/enrolments_sample.csv`. To import a file from somewhere else (for example your Downloads folder),
copy it into the project folder first.

## Tests

```sh
# PHP tests (PHPUnit). They use a separate database, <DB_NAME>_test, which they create if needed.
docker compose exec api composer test

# Web page logic tests (Vitest)
docker compose exec web npm test
```

## Configuration

All settings are environment variables. `docker-compose.yml` has a default for each one;
put a different value in `.env` to change it.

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
| `src/Import` | The import core: reading the CSV, checking rows, Auckland dates, the staging table, applying |
| `src/Cli` | `bin/sync`: options, JSON and text output |
| `src/Api` | The HTTP API and its saved previews (`public/index.php` is the entry point) |
| `src/Mcp` | The MCP server and its preview token (`bin/mcp` is the entry point) |
| `src/Database` | Connection, config and `create-schema` |
| `web/src` | The web page |
| `tests` | PHPUnit tests, by the same folders |
| `scripts` | The 200,000-row file generator and the memory helper |

## Performance

Checked with a generated file of 200,000 rows (24 MB). About 1 row in 10 is broken in some way
(invalid email, missing field, bad date, end before start, duplicate, role conflict, blank line),
and about 3% more are messy but valid. Every run used `memory_limit=128M`.

| Run | Time | Peak memory |
|---|---|---|
| `import --dry-run --format=json` on an empty database | 11 s | 10 MB |
| `import --dry-run --format=text` | 13 s | 10 MB |
| `import` into an empty database (179,336 rows written) | 14 s | 10 MB |
| `import` of the same file again (all unchanged) | 17 s | 10 MB |
| MCP `preview_import` | 17 s | 10 MB |
| API upload and preview (`POST /imports`) | 16 s | under 128 MB |
| API page of 50 rows (`GET /imports/{id}/rows`) | 0.2 s | |

Memory stays flat because rows are never all in PHP at once: they are read one at a time,
kept in a temporary PostgreSQL table, and written out page by page.

Measured in Docker Desktop on Windows (PHP 8.4, PostgreSQL 16). To repeat it:

```sh
docker compose exec api sh -c "php scripts/generate-csv.php 200000 > var/large.csv"
docker compose exec api php -d memory_limit=128M -d auto_prepend_file=scripts/peak-memory.php \
    bin/sync import --file var/large.csv --dry-run --format=json > /dev/null
```

The generator always writes the same file for the same row count and seed (`generate-csv.php <rows> <seed>`).

Built by Farrell Ionwyn Eduardo ([github.com/Farrellbuilds](https://github.com/Farrellbuilds)).
