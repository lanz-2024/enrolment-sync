# Enrolment Sync

Loads enrolment CSV exports from a student information system into PostgreSQL. Every import can be previewed first, so you can see what will be created, updated, skipped or removed, and why.

The web UI, the command line, the HTTP API and an MCP server all use the same import code in `src/Import`.

- [DECISIONS.md](DECISIONS.md): the gaps and contradictions in the brief, and how each one was resolved
- [AI_USAGE.md](AI_USAGE.md): how AI tools were used

## Start it

You need Docker.

```
docker compose up
```

The first start takes a few minutes, because it builds the PHP image and installs dependencies. Then open http://localhost:5173. The API listens on http://localhost:8080.

Startup creates the database tables. Ports 5173, 8080 and 5432 must be free, and they are only reachable from your own machine.

To start again with an empty database, run `docker compose down -v`. This deletes everything that was imported, but uploaded files and previews stay in `storage/`.

## Web UI

1. Choose a CSV file and select **Preview import**. Nothing is written yet.
2. Check the counts, filter the rows, and open the list of enrolments that would be deleted.
3. Download `rejects.csv` to get the rows that need fixing.
4. Select **Apply import** and confirm.

Enrolments that are stored but missing from the file are deleted on apply. Tick **Keep enrolments missing from the file** to keep them, for example when importing a corrected `rejects.csv`.

## Command line

```
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv
docker compose exec api php bin/sync create-schema
```

| Option | Meaning |
|---|---|
| `--file <csv>` | the file to import (required) |
| `--dry-run` | show what would happen without writing anything |
| `--format=json\|text` | output format, `text` by default |
| `--keep-missing` | do not delete stored enrolments that are missing from the file |

Files must be inside the project folder to be visible in the container. Results go to stdout, warnings and errors to stderr. The exit code is 0 on success (including when rows are rejected), 1 on failure and 2 for wrong usage.

## HTTP API

| Request | Purpose |
|---|---|
| `POST /api/imports` | upload a CSV as form field `file`, with optional `keepMissing=1`; returns the preview and its token |
| `GET /api/imports/{id}` | the preview, and the result once it has been applied |
| `GET /api/imports/{id}/rows` | rows, with `action`, `reason`, `q`, `offset` and `limit` |
| `GET /api/imports/{id}/removals` | enrolments that would be deleted |
| `GET /api/imports/{id}/rejects.csv` | rows that were not accepted |
| `POST /api/imports/{id}/apply` | apply, with `{"token": "..."}` from the preview |
| `GET /api/health` | whether the API can reach the database |

```
curl -F file=@sample/enrolments_sample.csv http://localhost:8080/api/imports
```

Errors look like `{"error": {"code": "plan_changed", "message": "..."}}`.

## MCP server

`bin/mcp` speaks the Model Context Protocol over stdio and offers two tools, `preview_import` and `apply_import`. Applying needs the token that the preview returned for the same file. Files must be inside the project folder to be visible in the container. A client configuration looks like this:

```json
{
  "mcpServers": {
    "enrolment-sync": {
      "command": "docker",
      "args": ["compose", "-f", "/path/to/enrolment-sync/docker-compose.yml", "exec", "-T", "api", "php", "bin/mcp"]
    }
  }
}
```

## Tests

```
docker compose exec db createdb -U sync sync_test
docker compose exec -e DB_NAME=sync_test api vendor/bin/phpunit
docker compose exec web npm test
```

The PHP tests need a database whose name ends in `_test`, and refuse any other. Each test works in a schema of its own. The suite includes a 200,000 row import with `memory_limit=128M`; add `--exclude-group slow` to leave it out.

## Configuration

All settings are environment variables. `docker compose` also reads them from a `.env` file.

| Variable | Default | Meaning |
|---|---|---|
| `DB_HOST`, `DB_PORT` | `127.0.0.1`, `5432` | PostgreSQL server; set by `docker-compose.yml` for the containers |
| `DB_NAME`, `DB_USER` | `sync`, `sync` | database and user |
| `DB_PASSWORD` | empty (`sync` in Docker) | password |
| `IMPORT_LOCK_TIMEOUT` | `30` | seconds an import waits for another one to finish |
| `PREVIEW_TOKEN_TTL` | `3600` | seconds a preview can be applied |
| `APP_SECRET` | generated | signs preview tokens; kept in `STORAGE_DIR` when generated |
| `ALLOWED_HOSTS` | `localhost,127.0.0.1,[::1],api` | host names the API answers to; keep `api` in the list, because the Docker UI uses that name |
| `STORAGE_DIR` | `storage/` | uploaded files and previews |
| `IMPORT_ROOT` | not set | if set, the only folder the MCP server may read files from |

`STORAGE_DIR` and `IMPORT_ROOT` are not passed through by `docker-compose.yml`.

## Where things are

```
bin/            command line and MCP entry points
public/         HTTP API entry point
src/Csv/        reading files: encodings, delimiters, headers
src/Import/     the import code: validate, stage, plan, apply
src/Cli, Http, Mcp   thin layers on top of src/Import
web/            React and TypeScript UI
tests/          unit tests, and integration tests against PostgreSQL
```

Start with `src/Import/ImportService.php`, which shows a preview and an import from beginning to end. `src/Import/Planner.php` decides what happens to each row.
