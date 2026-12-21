# PHP AI Assistant — MCP File-Management Server

A production-oriented, framework-free **PHP 8.3+** server that exposes a single isolated workspace to AI agents through the **Model Context Protocol (MCP)** over **Streamable HTTP**.

It is designed for Linux shared hosting: plain PHP files, no Composer install, no Node/Python/Docker/Redis, no database, and no shell execution. Every filesystem operation is validated centrally and confined to one configured workspace directory.

- **31 MCP tools** for discovery, reading, searching, editing, directories, permissions and ZIP archives.
- **Dual-era MCP protocol** on one `POST /mcp` endpoint:
  - Modern `2026-07-28`: stateless, `server/discover`, strict header/body agreement, `resultType` on every result.
  - Legacy `2025-11-25`, `2025-06-18`, `2025-03-26`: `initialize` + `Mcp-Session-Id` sessions, `DELETE` termination.
- **Bearer-token authentication** with SHA-256 hashes only (plaintext tokens are rejected by configuration validation).
- **Layered authorization**: token scopes ∩ server-wide `permissions.*`; tools the caller cannot use are hidden from `tools/list` and rejected as unknown.
- **Central workspace isolation** (`PathGuard`): traversal, absolute paths, symlinks, control characters, device names, protected configuration/log/cache paths and denied filename patterns.
- **Hardened ZIP handling**: Zip Slip, symlink entries, encrypted entries, entry-count/size/ratio limits (zip-bomb protection), streaming byte caps, no overwrite by default, rollback of partial extraction.
- **Structured JSON-lines logging** (`app.log`, `audit.log`) with size-based rotation, retention pruning and secret/content redaction.
- **File-backed rate limiting** and **file-backed legacy sessions** with sliding expiry.
- Tested with an automated suite (`php tests/run.php`, 51 tests) and live-tested against a real OpenCode `2.6.4` client (discovery, `tools/list`, `tools/call` through Code Mode).

No database module is implemented in v1. The extension path is documented in [docs/architecture.md](docs/architecture.md#future-database-module-extension-path).

---

## Requirements

| Requirement | Notes |
|---|---|
| PHP **8.3+** | CLI and web SAPI (PHP-FPM, mod_php, LiteSpeed, CGI). |
| `ext-json` | Required. |
| `ext-zip` | Required for archive tools. |
| `ext-mbstring`, `ext-fileinfo`, `ext-zlib` | Recommended (UTF-8 handling, MIME detection, compression). |
| Writable directories | `storage/cache` (sessions + rate-limit state) and `storage/logs` (when logging is enabled). |
| A workspace directory | Must exist, be readable/writable by PHP, outside the public web root. |

`token:generate` uses `random_bytes()` (PHP core CSPRNG); no additional extension is required.

No Composer, no build step, no external services.

---

## Quick start

### 1. Copy and edit the configuration

```bash
cp .assistant-config.example .assistant-config
```

Edit `.assistant-config`:

- Set `workspace.root` to an **existing absolute directory** outside the web root (for example `/home/USERNAME/private/assistant-workspace`). The example uses a placeholder and is intentionally not usable until edited.
- Keep `security.require_https` as `true` in production.
- The example starts least-privilege: one token with `read` + `write` scopes, `permissions.delete=false`, `permissions.archive=false`.

Configuration is strict JSON (no comments, no trailing commas). Strings may reference environment variables with `${ENV:NAME}`.

The config file is read from `.assistant-config` in the project root, or from the path in the `ASSISTANT_CONFIG_PATH` environment variable, or `--config=<path>` for CLI commands.

### 2. Generate a bearer token and store only its hash

```bash
php bin/assistant.php token:generate --id=primary-agent --scopes=read,write --json
```

Copy the generated `config_entry` object into `auth.tokens` in `.assistant-config`, replacing the placeholder entry. The plaintext token is printed once and never stored by the server; add it to the client's secret store or environment.

Plaintext `"token"` keys in the config are rejected. `token_sha256` must be a 64-character lowercase hex SHA-256 hash.

### 3. Check the installation

```bash
php bin/assistant.php doctor
php bin/assistant.php tools:list
```

`doctor` exits non-zero when a required check fails and prints `[WARN]` for recommended items (for example HTTPS disabled during local development).

### 4. Serve the endpoint

**Production (Apache shared hosting, recommended):** point the document root at `public/` and upload the project outside or at the same level. See [docs/deployment.md](docs/deployment.md).

**Local development (PHP built-in server):**

```bash
php -S 127.0.0.1:8080 router.php
```

`router.php` sets `ASSISTANT_BASE_PATH=/` and routes every request through `public/index.php`. The example config requires HTTPS, so for local HTTP testing create a local copy of the config with `"require_https": false` and point `ASSISTANT_CONFIG_PATH` at it:

```bash
ASSISTANT_CONFIG_PATH=/path/to/local-config.json php -S 127.0.0.1:8080 router.php
```

Then:

```bash
curl -s http://127.0.0.1:8080/health
```

### 5. Connect a client

Example OpenCode configuration (`.opencode/opencode.json` or `opencode.json`), using the server's default endpoint:

```json
{
  "$schema": "https://opencode.ai/config.json",
  "mcp": {
    "servers": {
      "p3a": {
        "type": "remote",
        "url": "https://assistant.example.com/mcp",
        "oauth": false,
        "headers": {
          "Authorization": "Bearer {env:P3A_TOKEN}"
        }
      }
    }
  }
}
```

Export `P3A_TOKEN` in the environment where OpenCode runs. OpenCode `2.6.4` was verified to call `server/discover`, `tools/list`, and `tools/call` (through its Code Mode `tools.p3a.*` bridge) against this server.

---

## HTTP endpoints

| Method | Path | Purpose |
|---|---|---|
| `POST` | `/mcp` (configurable) | JSON-RPC request or notification for both protocol eras. |
| `DELETE` | `/mcp` | Terminate a legacy session (`Mcp-Session-Id` header). Returns `204`. |
| `GET` | `/health` (configurable) | Liveness/configuration summary; public by default (`diagnostics.public_health`), otherwise requires bearer auth. |
| `GET` | `/` | Service metadata (name, version, MCP/health paths). |

All other methods on `/mcp` return `405` with `Allow: POST, DELETE`; unknown routes return `404` with `{"error":{"code":1007,...}}`. Responses are always `application/json` (no SSE streams), with `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`, and `X-Request-Id` on MCP transport responses.

All `/mcp` responses are JSON-RPC 2.0 envelopes, including transport-level errors (auth, rate limit, payload size, method not allowed). See [docs/mcp.md](docs/mcp.md) for the full protocol reference.

---

## Tools

Tools are registered by group and sorted deterministically by name. Each tool declares the scopes it requires; the effective scopes are the intersection of the token's scopes and `permissions.<scope>`.

### Read (scope: `read`) — 14 tools

`read_file`, `read_file_lines`, `read_file_chunk`, `list_directory`, `list_directory_recursive`, `get_file_info`, `get_directory_tree`, `get_directory_stats`, `find_files`, `find_empty_directories`, `search_text`, `search_regex`, `zip_list`, `zip_inspect`

### Write (scope: `write`) — 11 tools

`create_file`, `write_file`, `append_file`, `replace_in_file`, `replace_lines`, `insert_content`, `create_directory`, `rename_path`, `move_path`, `copy_path`, `set_permissions`

### Delete (scope: `delete`) — 2 tools

`delete_file`, `delete_directory`

### Archive (scopes: `write` + `archive`, or `delete` + `archive`) — 4 tools

`zip_create`, `zip_add`, `zip_extract` (require `write` + `archive`), `delete_archive` (requires `delete` + `archive`)

### Visible tool counts

| Effective scopes | Visible tools |
|---|---|
| `read` | 14 |
| `read`, `write` | 25 |
| `read`, `write`, `delete` | 27 |
| `read`, `write`, `archive` | 28 |
| `read`, `write`, `delete`, `archive` | 31 |

Full per-tool arguments, behavior and limits are in [docs/mcp.md](docs/mcp.md#tool-reference).

---

## CLI

```bash
php bin/assistant.php help
php bin/assistant.php token:generate [--scopes=read,write,delete,archive] [--id=<id>] [--json]
php bin/assistant.php doctor [--config=<path>] [--json]
php bin/assistant.php tools:list [--config=<path>] [--json]
php bin/assistant.php logs:prune [--config=<path>]
```

- `token:generate` creates a random `mcp_...` bearer token and prints the token, its id, scopes and SHA-256 hash plus a ready-to-paste `auth.tokens` entry.
- `doctor` checks PHP version, extensions, config validity, workspace/storage writability, token setup, HTTPS setting and protocol versions.
- `tools:list` prints registered tools with required scopes.
- `logs:prune` removes rotated log files older than `logging.retention_days`. Rotation also triggers an occasional automatic prune during logging.

---

## Project layout

```
.assistant-config.example   Sample configuration (edit before use; do not deploy as-is)
.htaccess                   Deny-all safety net for project roots that cannot be moved
router.php                  Router for PHP's built-in development server
bin/assistant.php           CLI utility
public/
  index.php                 Front controller (single entry point)
  .htaccess                 Rewrite all non-file requests to index.php; forwards Authorization
src/
  autoload.php              PSR-4-style autoloader for Assistant\*
  Bootstrap.php             Service wiring
  App/Application.php       HTTP routing (MCP, health, root, 404)
  Core/                     Config loader, container, HTTP request/response
  Filesystem/               Path resolver/guard helpers, reader, writer, scanner, searcher
  Archive/ZipManager.php    Safe ZIP create/add/list/inspect/extract/delete
  Security/                 Authentication, authorization, path guard, rate limiter, sessions, request validator
  Logging/                  Logger (JSON lines, rotation, redaction), AuditLogger
  Mcp/                      JSON-RPC helpers, McpServer, StreamableHttpTransport, tool framework
  Mcp/Tool/                 31 tools in FilesystemTools, EditTools, SearchTools, ArchiveTools
  Exception/Exceptions.php  Domain exceptions
storage/
  cache/                    Sessions and rate-limit state (created automatically)
  logs/                     app.log and audit.log (created automatically)
tests/
  bootstrap.php             Test harness (Assert, TestEnvironment, TestMcp)
  run.php                   Test runner (optional substring filter)
  suites/                   config, path_guard, filesystem, zip, mcp_protocol, security
```

---

## Testing

From the project root:

```bash
php tests/run.php
```

- Runs all suites in `tests/suites/`; exits non-zero on failure.
- Pass a substring to filter suites/tests: `php tests/run.php security`.
- Tests run in isolated temporary environments under `tests/.tmp/tests` with their own workspace, storage, logs and config. The directory is removed at the end unless `TEST_KEEP=1` is set.
- Current state: **51 tests passing** across 6 suites (config 12, path_guard 7, filesystem 9, zip 7, mcp_protocol 12, security 4).
- Syntax check all PHP files:

```bash
find src tests public bin -name '*.php' -exec php -l {} \;
```

The live HTTP checks used during development (not part of the automated suite) verified the full modern and legacy request matrix, tool calls, ZIP operations, error codes, and log redaction against a running `php -S` instance, plus a real OpenCode agent session that read `docs/example.txt` and created a new file through the MCP server.

---

## Documentation

- [docs/architecture.md](docs/architecture.md) — request flow, components, storage, security boundaries, and the future database-module extension path.
- [docs/security.md](docs/security.md) — threat model, authentication/authorization, workspace isolation, ZIP safety, logging/redaction, hardening checklist and known limitations.
- [docs/configuration.md](docs/configuration.md) — every configuration key with type, default, constraints and behavior; environment interpolation; token setup.
- [docs/deployment.md](docs/deployment.md) — Apache/LiteSpeed shared hosting, Nginx, permissions, HTTPS/proxy settings, verification and cron.
- [docs/mcp.md](docs/mcp.md) — dual-era protocol details, headers, error codes, session lifecycle, tool reference and client configuration.

---

## License and status

Internal project. No license file is included. Before production use, review [docs/security.md](docs/security.md), replace all placeholder values in `.assistant-config`, enable HTTPS, and confirm `doctor` passes without warnings you have not consciously accepted.
