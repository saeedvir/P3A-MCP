# Configuration Reference

Configuration is a single strict JSON file (object root, no comments, no trailing commas, decoded with a depth limit of 64).

## Loading order

The config path is resolved as:

1. `--config=<path>` on CLI commands (`doctor`, `tools:list`, `logs:prune`), if given.
2. The `ASSISTANT_CONFIG_PATH` environment variable, if set and non-empty.
3. `<projectRoot>/.assistant-config` (the project root is the directory containing `src/` and `public/`).

The config file must exist, be readable, and contain a JSON object. `.assistant-config.example` is a template only and must be copied/edited before use; it contains placeholder values for `workspace.root` and `auth.tokens[].token_sha256`.

## Environment variable interpolation

Any string value in any section may contain `${ENV:NAME}` placeholders. `NAME` must match `[A-Z_][A-Z0-9_]*`. Each placeholder is replaced with the value of `getenv('NAME')`. If the variable is unset or empty, configuration loading fails with `Required environment variable "NAME" is not set.`

Interpolation happens before validation; numbers and booleans cannot be interpolated (JSON numbers/booleans must be literal).

## Path rules

| Setting | Relative paths resolved against |
|---|---|
| `workspace.root` | Directory containing the configuration file |
| `storage.cache_directory` | Project root |
| `logging.directory` | Project root |

- Absolute paths are used as given (`/...`, `C:\...`, `\\server\share`).
- `workspace.root` must exist, be a directory, be readable (and executable/searchable on Unix), and must not resolve to a filesystem root (`/` or `C:\`). Symlinks in the configured path are canonicalized with `realpath()`. The example's `/home/USERNAME/private/assistant-workspace` is intentionally invalid until replaced.
- Storage/log directories are created if missing and are write-tested at load time. `workspace.root` writability is checked by `doctor` (`workspace.writable`), not at config load.
- Paths are normalized to forward slashes internally.

## Environment interpolation example

```json
{
  "workspace": { "root": "${ENV:ASSISTANT_WORKSPACE}" },
  "auth": {
    "tokens": [
      {
        "id": "agent-a",
        "token_sha256": "${ENV:ASSISTANT_TOKEN_HASH}",
        "scopes": ["read", "write"]
      }
    ]
  }
}
```

## Full reference

All keys are optional unless marked **required**. Defaults shown are what the server uses when the key is omitted (they match `.assistant-config.example` except where noted).

### `app`

| Key | Type | Default | Constraints / notes |
|---|---|---|---|
| `name` | string | `"PHP AI Assistant"` | 1–100 bytes. Shown in `serverInfo`, `/health`, `/`. |
| `version` | string | `"1.0.0"` | 1–32 bytes. Informational. |
| `environment` | string | `"production"` | 1–32 bytes. Informational label. |
| `debug` | boolean | `false` | Reserved; the server never includes stack traces in HTTP responses. |
| `timezone` | string | `"UTC"` | Must be a valid PHP timezone identifier (e.g. `"Asia/Tehran"`). Used for log timestamps. |

### `mcp`

| Key | Type | Default | Constraints / notes |
|---|---|---|---|
| `transport` | string | `"streamable-http"` | Must be exactly `"streamable-http"`. |
| `endpoint` | string | `"/mcp"` | Absolute path, 1–100 chars, matching `^/[A-Za-z0-9_\-./]*$`, no `..` and no `//`. Served relative to the application base path. |
| `supported_versions` | array of strings | `["2026-07-28","2025-11-25","2025-06-18","2025-03-26"]` | Non-empty, no duplicates, only known versions. Must include `"2026-07-28"` and at least one legacy version. Order matters for legacy negotiation: the first legacy entry is the fallback when a client requests an unsupported version. |
| `instructions` | string | Built-in file-management guidance | 0–4000 bytes. Returned by `server/discover` and legacy `initialize`. |
| `max_request_bytes` | integer | `2097152` (2 MiB) | 1024–33554432. Larger `POST /mcp` bodies (declared or actual) get HTTP 413 / code `1004`. |
| `legacy_sessions` | boolean | `true` | When `false`, legacy `initialize` returns 400 / `-32022`, other legacy requests return 400 / `1006`, and `DELETE /mcp` returns 405. Modern era is unaffected. |
| `session_ttl_seconds` | integer | `3600` | 60–86400. Legacy session idle timeout; renewed on each request (sliding expiry). |
| `allowed_origins` | array of strings | `[]` | Exact origins like `"https://app.example.com"` (scheme + host + optional port; regex `^https?://[A-Za-z0-9.\-\[\]:]+$`; no `*`, no path). If any request carries an `Origin` header it must match an entry exactly (case-insensitive, trailing slash ignored); otherwise HTTP 403 / code `1002` and an `origin.rejected` audit event. Empty list therefore rejects every request that has an `Origin` header, while allowing clients that omit it. |

### `auth` (**required**)

| Key | Type | Default | Constraints / notes |
|---|---|---|---|
| `tokens` | array of token objects | — | **Required**, non-empty. |
| `tokens[].id` | string | — | **Required**, `[A-Za-z0-9_-]{1,64}`, unique across tokens. Non-secret identifier used in audit/rate-limit/session ownership. |
| `tokens[].token_sha256` | string | — | **Required**, 64 lowercase hex characters = `hash('sha256', '<plaintext token>')`. Use `php bin/assistant.php token:generate`. |
| `tokens[].scopes` | array of strings | all four scopes | Non-empty subset of `read`, `write`, `delete`, `archive`. Duplicates are removed. |
| `enabled` | — | — | If present it must be `true`; `false` is rejected because bearer authentication is mandatory. |
| `tokens[].token` | — | — | **Forbidden.** A plaintext `token` key in any token entry causes a configuration error. |

Generate a token and its hash:

```bash
php bin/assistant.php token:generate --id=agent-a --scopes=read,write --json
```

The command prints `token` (plaintext, shown once), `id`, `scopes`, `token_sha256`, and a ready-to-paste `config_entry`. Only `config_entry` belongs in the config file; keep the plaintext token in the client's secret store/environment.

### `permissions`

Each key is a boolean. `permissions.<scope>` is AND-ed with the token scopes: even if a token lists `delete`, delete tools remain hidden/unauthorized while `permissions.delete=false`.

| Key | Type | Default | Constraints / notes |
|---|---|---|---|
| `read` | boolean | `true` | Must be `true`; `false` is rejected. |
| `write` | boolean | `true` | Enables `write` scope when also present on the token. |
| `delete` | boolean | `true` | Example config sets `false`. |
| `archive` | boolean | `true` | Example config sets `false`. |

### `workspace` (**required**)

| Key | Type | Default | Constraints / notes |
|---|---|---|---|
| `root` | string | — | **Required.** Existing readable directory, not a filesystem root, no NUL bytes. Relative paths resolve against the config file directory. Keep it outside the web root. |

### `storage`

| Key | Type | Default | Constraints / notes |
|---|---|---|---|
| `cache_directory` | string | `"storage/cache"` | 1–255 bytes. Relative to project root. Created if missing and must be writable (write probe at load). Holds `sessions/` and `ratelimit/`. |

### `logging`

| Key | Type | Default | Constraints / notes |
|---|---|---|---|
| `enabled` | boolean | `true` | When `false`, no log files are written and the log directory is not required to be writable. |
| `level` | string | `"info"` | One of `debug`, `info`, `warning`, `error`. Records below this level are dropped. |
| `directory` | string | `"storage/logs"` | 1–255 bytes. Relative to project root. Created if missing; write-tested when logging is enabled. |
| `max_file_bytes` | integer | `5242880` (5 MiB) | 1024–1073741824. Rotate when the next record would exceed this size. |
| `max_files` | integer | `5` | 1–100. Total files kept per channel: the active log plus `max_files - 1` rotated files (`.1` newest … `.N` oldest). `max_files=1` unlinks the old file instead of rotating. |
| `retention_days` | integer | `30` | 1–3650. Rotated files (`*.log.*`) older than this are removed by `prune()` (called occasionally during logging and by `logs:prune`). The active log is never pruned directly. |

Channels currently used: `app.log` (operational) and `audit.log` (security/audit). Both use the same rotation and redaction rules.

### `limits`

| Key | Type | Default | Constraints / notes |
|---|---|---|---|
| `max_read_bytes` | integer | `1048576` (1 MiB) | 1024–104857600. `read_file`, `read_file_lines`, `get_file_info` hashing and `replace_in_file` read cap. |
| `max_write_bytes` | integer | `2097152` (2 MiB) | 1024–104857600. Maximum resulting file size for create/write/append/replace/insert edits. |
| `max_chunk_bytes` | integer | `262144` (256 KiB) | 1024–16777216. Default/maximum `length_bytes` for `read_file_chunk`. |
| `max_chunked_file_bytes` | integer | `67108864` (64 MiB) | 1024–1073741824; must be ≥ `max_chunk_bytes`. Largest file `read_file_chunk` will serve. |
| `max_search_file_bytes` | integer | `2097152` (2 MiB) | 1024–104857600. Files larger than this are skipped by search. |
| `max_search_files` | integer | `5000` | 1–1000000. Maximum files inspected per search. |
| `max_search_results` | integer | `200` | 1–5000. Default/maximum matches returned per search. |
| `max_tree_depth` | integer | `10` | 1–64. Upper bound for list/tree/find/stats depth arguments. |
| `max_walk_entries` | integer | `20000` | 1–1000000. Scan stops and reports `truncated: true` after this many entries. |
| `pagination.default_limit` | integer | `100` | 1–1000. Default page size when `limit` is omitted (or 0). Must not exceed `pagination.max_limit`. |
| `pagination.max_limit` | integer | `500` | 1–5000. Maximum accepted `limit`. Larger values are rejected by tools. |
| `regex_max_pattern_length` | integer | `500` | 1–4000. Byte limit for `search_regex`/`replace_in_file` regex patterns. |
| `regex_backtrack_limit` | integer | `100000` | 100–10000000. PCRE backtrack limit applied to user regexes. |
| `search_snippet_bytes` | integer | `300` | 40–2000. Snippet length around matches. |
| `max_execution_seconds` | integer | `30` | 0–600. Time budget checked during ZIP extraction; `0` disables the check. |

### `exclude`

| Key | Type | Default | Constraints / notes |
|---|---|---|---|
| `directories` | array of strings | `[".git",".svn",".hg","node_modules","vendor",".cache","cache"]` | Directory names skipped by scans, listings, trees, searches and archive source collection. Entries must be non-empty strings ≤255 bytes without NUL; deduplicated. |
| `files` | array of strings | `["*.log","*.tmp","*.cache"]` | File name glob patterns skipped in listings/scans/searches/archive collection. Same validation rules. |

Exclusions are separate from `security.denied_paths` (which are refused entirely, not merely skipped). Excluded directories are never descended into, which keeps `.git` and vendor trees out of agent context.

### `security`

| Key | Type | Default | Constraints / notes |
|---|---|---|---|
| `require_https` | boolean | `true` | When `true`, `/mcp` requires HTTPS detection (`$_SERVER['HTTPS']` not `off`/empty, or `SERVER_PORT=443`), optionally via `X-Forwarded-Proto` when `trust_proxy_headers=true`. Set `false` only for local development. `doctor` warns when `false`. |
| `trust_proxy_headers` | boolean | `false` | When `true`, honor the first `X-Forwarded-Proto` value for HTTPS detection and the first `X-Forwarded-For` value as client IP (validated as an IP-looking string) for logs/audit. Enable only behind a proxy that overwrites these headers. |
| `allowed_hosts` | array of strings | `[]` | When non-empty, the request `Host` header (lowercased, trimmed) must exactly match one entry (case-insensitive); otherwise 403 (`host.rejected`) or 400 when missing (`host.missing`). Include the port if clients send one (e.g. `"assistant.example.com"` vs `"assistant.example.com:8443"`). |
| `denied_paths` | array of strings | `[".env",".env.*","*.pem","*.key",".assistant-config",".assistant-config.*"]` | Filename/path glob patterns that tools must never read, write, overwrite, move, copy or delete. Applies to files inside the workspace as well as project config files. |
| `allow_recursive_delete` | boolean | `true` | When `false`, `delete_directory` refuses non-empty directories even with `recursive=true`. Empty-directory deletion remains available. |

### `archive`

| Key | Type | Default | Constraints / notes |
|---|---|---|---|
| `max_archive_bytes` | integer | `268435456` (256 MiB) | 1024–4294967296. Maximum resulting archive file size for `zip_create` and `zip_add`. |
| `max_archive_entries` | integer | `10000` | 1–1000000. Maximum entries allowed when creating/adding. |
| `max_extract_bytes` | integer | `134217728` (128 MiB) | 1024–4294967296. Maximum total uncompressed bytes extracted by one `zip_extract`. |
| `max_extract_entries` | integer | `5000` | 1–1000000. Maximum entries accepted for extraction. |
| `max_extract_file_bytes` | integer | `67108864` (64 MiB) | 1024–1073741824; must not exceed `max_extract_bytes`. Per-entry uncompressed cap. |
| `max_compression_ratio` | integer | `200` | 2–100000. Maximum uncompressed/compressed ratio for entries sized at or above `ratio_check_min_bytes` (per-entry and total). |
| `ratio_check_min_bytes` | integer | `1048576` (1 MiB) | 0–1073741824. Entries smaller than this are exempt from the ratio check (small files compress disproportionately). `0` checks everything. |
| `compression_level` | integer | `6` | 0–9. Default ZIP compression level when a tool call omits `compression_level`. |

### `rate_limit`

| Key | Type | Default | Constraints / notes |
|---|---|---|---|
| `enabled` | boolean | `true` | When `false`, no counters are read or written; `consume()` always allows. |
| `max_requests` | integer | `120` | 1–1000000. Requests allowed per token within one fixed window. |
| `window_seconds` | integer | `60` | 1–3600. Window length. |

Limits are per token id, not per IP. Every authenticated `/mcp` request counts, including notifications, `DELETE`, and requests that later fail validation after authentication. Exceeding the limit returns HTTP 429, JSON-RPC `1003`, and `Retry-After` (seconds until window end).

### `diagnostics`

| Key | Type | Default | Constraints / notes |
|---|---|---|---|
| `public_health` | boolean | `true` | When `false`, `GET /health` requires the same bearer token as `/mcp`. |
| `health_endpoint` | string | `"/health"` | Valid endpoint path (same rules as `mcp.endpoint`) and must differ from `mcp.endpoint`. |

### `modules`

| Key | Type | Default | Constraints / notes |
|---|---|---|---|
| `modules` | object | `{}` | Must be a JSON object if present. Reserved for future optional modules; **no module is implemented in v1** and this section currently has no effect. See [architecture.md](architecture.md#future-database-module-extension-path). |

## Minimal configuration

The smallest valid production configuration:

```json
{
  "auth": {
    "tokens": [
      {
        "id": "agent-a",
        "token_sha256": "<64 lowercase hex sha256 of your token>",
        "scopes": ["read"]
      }
    ]
  },
  "workspace": {
    "root": "/home/USERNAME/private/assistant-workspace"
  }
}
```

Everything else takes its default (note that `permissions.write/delete/archive` default to `true`, `rate_limit.enabled` to `true`, `require_https` to `true`, and logging to `storage/logs`). For least-privilege deployments, start from `.assistant-config.example`, which explicitly disables `delete` and `archive` and scopes the sample token to `read` + `write`.

## Example configuration highlights

`.assistant-config.example` is a complete, valid configuration after replacing the two placeholders:

- `workspace.root`: `/home/USERNAME/private/assistant-workspace` → your real workspace directory.
- `auth.tokens[0].token_sha256`: placeholder hash → hash from `token:generate`.

It sets:

- `app.environment: "production"`, `app.debug: false`
- `mcp.supported_versions` with all four versions, legacy sessions enabled, 1 hour sliding TTL
- one token (`primary-agent`) with `["read", "write"]`
- `permissions.delete: false`, `permissions.archive: false`
- `security.require_https: true`, `trust_proxy_headers: false`, default denied paths
- full `limits`, `exclude`, `archive`, and `rate_limit` sections with their defaults
- `modules: {}`

## Common configuration recipes

**Local HTTP development only**

```json
"security": { "require_https": false }
```

Keep this in a separate local config file (for example via `ASSISTANT_CONFIG_PATH`) and never deploy it to production.

**Behind a TLS-terminating reverse proxy**

```json
"security": {
  "require_https": true,
  "trust_proxy_headers": true,
  "allowed_hosts": ["assistant.example.com"]
}
```

**Read-only research agent**

```json
"permissions": { "write": false, "delete": false, "archive": false }
```

and a token with `"scopes": ["read"]`. Only the 14 read tools are visible.

**Archive worker**

Give the token `"scopes": ["read", "write", "archive"]`, keep `permissions.delete: false`, `permissions.archive: true` → 28 tools visible (all except `delete_file`, `delete_directory`, `delete_archive`).

## Validation errors

Invalid configuration fails closed before any request is served:

- CLI commands exit non-zero and print the validation message.
- HTTP requests receive HTTP 500 with `{"error":{"code":1009,"message":"Server is not configured correctly. Check server logs."}}`, while the specific reason is written to the PHP error log (never to the HTTP client or the redacted app log, since config loading precedes logger construction).

Run `php bin/assistant.php doctor --config=<path>` to see detailed check results, including recommended-extension warnings and the HTTPS warning when `require_https=false`.
