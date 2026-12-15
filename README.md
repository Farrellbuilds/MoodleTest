# Enrolment Sync

Imports enrolments from a student information system CSV into PostgreSQL.

Work in progress. Setup and usage instructions will follow.

## Performance

Checked with a generated file of 200,000 rows (24 MB), about 8% of them broken in different ways
(invalid emails, missing fields, bad dates, duplicates, role conflicts, blank lines).
Every run used `memory_limit=128M`.

| Run | Time | Peak memory |
|---|---|---|
| `import --dry-run --format=json` on an empty database | 15 s | 10 MB |
| `import --dry-run --format=text` | 15 s | 10 MB |
| `import` into an empty database (183,593 rows written) | 17 s | 10 MB |
| `import` of the same file again (all unchanged) | 16 s | 10 MB |
| MCP `preview_import` | 15 s | 10 MB |
| API upload and preview (`POST /imports`) | 17 s | under 128 MB |
| API page of 50 rows (`GET /imports/{id}/rows`) | 0.3 s | |

Memory stays flat because rows are never all in PHP at once: they are read one at a time,
kept in a temporary PostgreSQL table, and written out page by page.

Measured in Docker Desktop on Windows (PHP 8.4, PostgreSQL 16). To repeat it:

```sh
docker compose exec api sh -c "php scripts/generate-csv.php 200000 > var/large.csv"
docker compose exec api php -d memory_limit=128M -d auto_prepend_file=scripts/peak-memory.php \
    bin/sync import --file var/large.csv --dry-run --format=json > /dev/null
```

The generator always writes the same file for the same row count and seed (`generate-csv.php <rows> <seed>`).

Built by Farrell Ionwyn Eduardo ([github.com/farrellion](https://github.com/farrellion)).
