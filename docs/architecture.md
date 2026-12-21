# Architecture

This document describes how the server is structured, how a request flows through it, where state lives, and how to extend it (including the documented, not-yet-implemented database module path).

## Design principles

1. **Framework-free PHP 8.3+.** Only core PHP plus `ext-json` and `ext-zip` are required at runtime. There is no Composer dependency, build step, database, or shell execution.
2. **Single workspace, single boundary.** Every tool path is resolved through `PathGuard`, which canonicalizes paths, rejects escapes, and checks protected/denied patterns before any filesystem call.
3. **One protocol endpoint, two eras.** `StreamableHttpTransport` speaks modern stateless MCP (`2026-07-28`) and legacy session-based MCP (`2025-11-25`, `2025-06-18`, `2025-03-26`) on the same `POST /mcp` URI.
4. **Tools are declarative and thin.** Each tool has a JSON input schema, a required-scope list, and delegates to a service (`FileReader`, `FileWriter`, `DirectoryManager`, `FileManager`, `FileSearcher`, `ZipManager`).
5. **Fail closed.** Authentication and `permissions.read` cannot be disabled. Plaintext token config is rejected. Unknown tool arguments are rejected. Protected paths cannot be read, written, moved, or deleted.
6. **No secret or content leakage.** Request bodies, file contents and bearer tokens are never written to logs; argument summaries and logger redaction are described in [security.md](security.md).

## Directory layout

```
public/index.php            HTTP front controller (the only web-exposed PHP file)
router.php                  Router for `php -S` (sets ASSISTANT_BASE_PATH=/)
bin/assistant.php           CLI: token:generate, doctor, tools:list, logs:prune, help
src/
  autoload.php              Autoloader for the Assistant\ namespace
  Bootstrap.php             Builds the service container from Config
  App/Application.php       Routes /mcp, /health, / and 404s; base-path guard
  Core/
    Config.php              Strict JSON config: interpolation, validation, defaults
    Container.php           Minimal lazy service container
    Http/HttpRequest.php    Method, path, headers, body, client IP, secure flag
    Http/HttpResponse.php   JSON/empty responses; header handling and send()
  Exception/Exceptions.php  ConfigException, HttpException, SecurityException hierarchy,
                            ToolException, NotFoundException, RateLimitException, ...
  Security/
    PathGuard.php           Workspace confinement, protected paths, symlink policy
    Authentication.php      Bearer token -> SHA-256 lookup (timing-independent loop)
    Authorization.php       Effective scopes = token scopes ∩ permissions.*
    RateLimiter.php         Fixed-window per-key limiter stored as JSON files
    SessionStore.php        Legacy MCP sessions stored as hashed JSON files
    SecurityValidator.php   HTTPS, Host allow-list, Origin allow-list, client IP
  Filesystem/
    PathResolver.php        Lexical normalization, Windows/device-name/control-char checks
    PathFilter.php          Glob include/exclude filtering
    TextFile.php            UTF-8 validation, line-ending handling, ISO timestamps
    FileReader.php          read_file, read_file_lines, read_file_chunk
    FileWriter.php          create/write/append/replace/insert line operations
    DirectoryScanner.php    Bounded recursive scan skipping excluded dirs/symlinks
    DirectoryManager.php    list, recursive list, tree, stats, find, create, delete
    FileManager.php         copy, move, rename, delete file, chmod, info
    FileSearcher.php        Literal and regex line search with limits
  Archive/ZipManager.php    Safe ZIP create/add/list/inspect/extract/delete
  Logging/
    Logger.php              JSON-lines channels, rotation, pruning, redaction, levels
    AuditLogger.php         Audit events and argument summarization
  Mcp/
    JsonRpc.php             JSON-RPC 2.0 constants/helpers and app error codes
    McpException.php        Exception carrying HTTP status, JSON-RPC code, data, headers
    McpServer.php           Protocol methods for modern and legacy eras
    StreamableHttpTransport.php  HTTP transport: era detection, validation, auth,
                                 rate limit, sessions, response hardening
    Tool/
      ToolInterface.php     name(), definition(), requiredScopes(), execute()
      ClosureTool.php       Closure-backed tool implementation
      ToolRegistry.php      Registration, deterministic sorted listing
      Schema.php            JSON-schema builders
      Input.php             Runtime argument validation helpers
      ToolDispatcher.php    Authorization, execution, error mapping, audit hooks
      FilesystemTools.php   10 discovery/read tools
      EditTools.php         13 create/edit/directory/mutation tools
      SearchTools.php       2 search tools
      ArchiveTools.php      6 ZIP tools
tests/                      Self-contained test harness and suites
storage/                    Runtime cache/state and logs (not web-accessible)
```

## Request lifecycle

### HTTP routing

```
Client
  │  POST /mcp  (or DELETE /mcp)
  ▼
public/index.php
  │  Bootstrap::create()  -> Config::load(), Container wiring
  │  HttpRequest::fromGlobals()
  ▼
Application::handle(request, basePath)
  │  base-path guard -> 404 if path is outside configured base
  │  route: mcp.endpoint -> transport
  │         health_endpoint -> health
  │         / -> service metadata
  ▼
StreamableHttpTransport::handle(request)
```

`public/index.php` computes the base path from `SCRIPT_NAME` (the directory containing `index.php`) or from the `ASSISTANT_BASE_PATH` environment variable when set (for example `router.php` sets `/`). Responses are emitted through `HttpResponse::send()`.

### MCP transport pipeline

For `/mcp` requests, the transport applies steps in this order:

1. **Request security validation** (`SecurityValidator`):
   - Host allow-list (`security.allowed_hosts`; empty means no Host restriction).
   - Origin allow-list (`mcp.allowed_origins`; any request with an `Origin` header must match an exact entry; requests without `Origin` are allowed).
   - HTTPS enforcement (`security.require_https`; honors `X-Forwarded-Proto` only when `security.trust_proxy_headers=true`).
   - Failures return `400`/`403` with JSON-RPC error code `1006` (bad request) or `1002` (forbidden), and are logged as security violations where applicable.
2. **Bearer authentication** (`Authentication`): requires `Authorization: Bearer <token>`. Tokens shorter than 16 or longer than 512 characters are rejected. The SHA-256 of the presented token is compared with every configured `token_sha256` using `hash_equals`, and all entries are scanned so timing does not reveal token position. Failures return `401` with code `1001`, `WWW-Authenticate: Bearer realm="mcp", error="invalid_token"`, and an `auth.failure` audit record with a reason (`missing_authorization`, `malformed_authorization`, `invalid_token_length`, `invalid_token`).
3. **Rate limiting** (`RateLimiter`): fixed-window counter keyed by `token:<token-id>`. Exceeding the quota returns `429` with code `1003` and a `Retry-After` header.
4. **Method dispatch**:
   - `POST` → parse and handle the JSON-RPC message (both eras).
   - `DELETE` → terminate a legacy session (`204`).
   - Anything else → `405` code `1008` with `Allow: POST, DELETE`.
5. **Response finalization**: every transport response receives `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`, and a random 16-hex-character `X-Request-Id`.

### Era detection (POST)

After JSON parsing and JSON-RPC envelope checks, the transport selects modern or legacy semantics:

| Condition | Era |
|---|---|
| No `Mcp-Session-Id` header and method is `server/discover` | Modern |
| No `Mcp-Session-Id` header and `MCP-Protocol-Version` header is present and not one of the configured legacy versions | Modern (even for legacy-only method names such as `initialize`, which then returns `404` / `-32601`) |
| No `Mcp-Session-Id` header, no version header, method is not `initialize`, body `_meta["io.modelcontextprotocol/protocolVersion"]` is present and not a legacy version | Modern |
| Otherwise | Legacy |

In practice: a legacy `initialize` without modern headers is legacy; any request carrying `Mcp-Session-Id` is handled by the legacy session branch; modern clients must send the `MCP-Protocol-Version` header.

### Modern era (`2026-07-28`)

Stateless — no session is created or read. The transport validates:

- `MCP-Protocol-Version` header is present, supported by the server, and equal to `params._meta["io.modelcontextprotocol/protocolVersion"]`.
- `params._meta["io.modelcontextprotocol/clientCapabilities"]` exists and is an object.
- `Mcp-Method` header equals the body `method`.
- For `tools/call`: `Mcp-Name` header is present and matches body `params.name`. `Mcp-Name` supports RFC 2047-style Base64 encoding: `=?base64?<base64>?=` (for names containing spaces or non-ASCII characters).
- Notifications (messages without `id`) are acknowledged with `202` and an empty body after header validation.

Errors use HTTP `400` with `-32020` (header/body mismatch), `-32022` with `data: {supported, requested}` (unsupported version), or `-32602` (missing/invalid params). Unknown modern methods return HTTP `404` with `-32601`.

`McpServer::handleModern` implements `server/discover`, `ping`, `tools/list`, and `tools/call`:

- `server/discover` returns `resultType: "complete"`, `supportedVersions`, `capabilities: {tools: {}}`, `_meta["io.modelcontextprotocol/serverInfo"]`, `instructions`, `ttlMs: 600000`, `cacheScope: "public"`.
- `tools/list` returns `resultType`, `tools`, `ttlMs: 60000`, `cacheScope: "private"` (the visible list depends on token scopes), and `_meta` server info.
- Every result carries `resultType: "complete"` and `_meta["io.modelcontextprotocol/serverInfo"]`.

Modern clients first call `server/discover` and can use the returned `supportedVersions`; older clients that expect the legacy handshake are supported through the legacy branch.

### Legacy era (`2025-11-25`, `2025-06-18`, `2025-03-26`)

- `initialize` must be a request (has an `id`). The requested `params.protocolVersion` is used if it is one of the configured legacy versions; otherwise the first configured legacy version is negotiated (with the example config, `2025-11-25`). A session is created and its id returned in the `Mcp-Session-Id` header. The result has no `resultType` and no caching hints.
- Subsequent requests require `Mcp-Session-Id`. The session must exist, be unexpired, and belong to the authenticating token; otherwise the server returns `404` code `1007` (a missing header returns `400` code `1006`).
- If `MCP-Protocol-Version` is sent on a legacy session request, it must equal the session's negotiated version; otherwise `400` `-32022` with `data.supported = [session version]`.
- Session access refreshes `last_seen` and sliding `expires_at` (TTL = `mcp.session_ttl_seconds`).
- Notifications without `id` return `202` with an empty body.
- `tools/list` and `tools/call` behave as in modern era but without `resultType`/caching metadata; `ping` returns `{}`.
- `DELETE /mcp` with `Mcp-Session-Id` removes the session and returns `204`.
- If `mcp.legacy_sessions=false`, `initialize` returns `400` `-32022` and other legacy requests return `400` code `1006`; `DELETE` returns `405`.

## Tool architecture

```
McpServer::handleModern / handleLegacy
  └─ tools/list ──> ToolDispatcher::definitionsFor(tokenScopes)
  │                    └─ Authorization::effectiveScopes()
  │                    └─ ToolRegistry::visibleFor(effectiveScopes)
  │
  └─ tools/call ──> ToolDispatcher::call(name, arguments, tokenScopes, context)
                       ├─ ToolRegistry::get(name)                 (unknown -> -32602)
                       ├─ scope check: missing scopes -> -32602 "Unknown tool: <name>"
                       ├─ Tool::execute(arguments, context)
                       │    ├─ Input::assertKnown / required / optional validation
                       │    └─ Service call (FileReader, FileWriter, ..., ZipManager)
                       └─ result mapping:
                            success -> {content:[{type:text,text:<json>}],
                                        structuredContent: <data>, isError: false}
                            AssistantException -> {content:[{type:text,text:<message>}],
                                                   isError: true}
```

Key behaviors:

- **Deterministic listing.** `ToolRegistry::all()` sorts tools by name; `tools/list` returns them in that order.
- **Authorization by visibility.** A tool whose required scopes are not all effective is omitted from `tools/list` and returns JSON-RPC `-32602` ("Unknown tool") on `tools/call`; the server does not reveal that the tool exists.
- **Two error layers.**
  - Protocol errors (JSON-RPC `error`) for malformed requests, unknown methods, unknown/unauthorized tools, header/version mismatches, auth/rate-limit failures.
  - Tool execution errors (`result.isError: true`) for validation failures inside a tool (including unknown arguments), missing files, protected paths, limit violations and other domain errors.
- **Argument validation.** Each tool declares a strict JSON Schema (`additionalProperties: false`). Inside `execute()`, `Input::assertKnown` also rejects unknown keys at runtime (producing `isError: true`), and `Input` helpers enforce required/optional types and length bounds.
- **Audit hooks.** `ToolDispatcher` records `tool.call` for every executed tool (success or failure) and records a `file.mutation` event for tools whose schema is not marked `readOnlyHint`. Sensitive argument values are summarized/redacted by `AuditLogger`.

The 31 tools are split across four providers: `FilesystemTools` (10 read/discovery tools), `EditTools` (13 create/edit/directory/mutation tools), `SearchTools` (2 search tools), and `ArchiveTools` (6 ZIP tools). See [mcp.md](mcp.md#tool-reference) for the complete list.

## Storage and state

All runtime state lives under `storage/` (paths configured by `storage.cache_directory` and `logging.directory`, resolved relative to the project root unless absolute; `.htaccess`/`.gitignore` files deny or ignore the directory).

| Path | Content | Behavior |
|---|---|---|
| `storage/cache/sessions/<sha256(session-id)>.json` | Legacy session: `id`, `token_id`, `protocol_version`, `client_info`, `created_at`, `last_seen`, `expires_at` | Session id is 48 lowercase hex characters; filename is its SHA-256. Stored session id is validated on read. Expired sessions are deleted when accessed. `SessionStore::cleanup()` removes expired, stale, or corrupt `*.json` session files. |
| `storage/cache/ratelimit/<sha256(key)>.json` | Fixed-window counter: `window_start`, `count` | Key is `token:<token-id>`; only the hash is used in the filename and the raw key is never stored. Window rolls over when elapsed or when the clock moves backwards; blocked requests do not increment the counter. Disabled limiter writes nothing. |
| `storage/logs/app.log` (+ `.1`, `.2`, ...) | Operational events (`debug`/`info`/`warning`/`error`) | JSON lines; size-based rotation (`logging.max_file_bytes`), keeps `logging.max_files` total files (active plus rotations), occasional automatic `prune()` of rotated files older than `logging.retention_days`. |
| `storage/logs/audit.log` (+ rotations) | Security and audit events | Same JSON-lines format and rotation. |

Workspace files are never stored under `storage/`; they remain in `workspace.root`. The server does not cache file contents.

### Log record shape

Every line is one JSON object:

```json
{"timestamp":"2026-01-01T12:00:00+00:00","level":"info","event":"tool.call","context":{...}}
```

- `app.log` events include `mcp.request`, `http.rejected`, `http.unhandled_exception`, `mcp.internal_error`, `tool.internal_error`.
- `audit.log` events include `auth.failure`, `security.violation`, `tool.call`, `file.mutation`, `session.created`, `session.terminated`.

Redaction is applied twice: `AuditLogger::summarizeArguments` replaces sensitive argument values with `[redacted N bytes]`, then `Logger::redact` recursively overwrites keys matching token/authorization/password/secret/content/body regexes with `[redacted]`, replaces `Bearer <value>` strings with `Bearer [redacted]`, and clips long strings to 500 characters plus an ellipsis. See [security.md](security.md#logging-and-redaction).

## Configuration and bootstrapping

`Config::load($path, $projectRoot)`:

1. Resolves the config path: explicit path → `ASSISTANT_CONFIG_PATH` → `<projectRoot>/.assistant-config`.
2. Parses strict JSON (object root only).
3. Interpolates `${ENV:NAME}` placeholders; a missing or empty environment variable is a configuration error.
4. Normalizes and validates each section, filling defaults, resolving relative paths, requiring `workspace.root` to be an existing readable directory that is not a filesystem root, and verifying that cache and log directories are writable (creating them when needed).
5. Returns an immutable-ish `Config` object with dotted-path `get()` access and a non-secret `safeSummary()`.

`Bootstrap::create(?string $configPath)` wires the container: config, logger, audit logger, security services, filesystem services, ZIP manager, tool registry/providers, dispatcher, MCP server, transport and application. Details of every key are in [configuration.md](configuration.md).

## Error model

Three layers of errors are used:

1. **Domain exceptions** (`src/Exception/Exceptions.php`): `ConfigException`, `HttpException`, `AuthenticationException`, `AuthorizationException`, `SecurityException`, `PathException`, `NotFoundException`, `ConflictException`, `LimitException`, `ToolException`, `RateLimitException`, `ToolNotFoundException`, etc. Thrown by services and tools.
2. **Tool layer**: `ToolDispatcher` converts any `AssistantException` thrown by a tool into an MCP tool result with `isError: true` and the exception message as text. Unexpected throwables are logged as `tool.internal_error` and returned as `"Internal tool error."` without stack traces. `ToolNotFoundException` becomes JSON-RPC `-32602`.
3. **Transport layer**: `McpException` carries an HTTP status, JSON-RPC code, optional `data` and headers. Standard codes are `-32700`, `-32600`, `-32601`, `-32602`, `-32603`; MCP codes are `-32020` (header mismatch) and `-32022` (unsupported version). Application codes are positive 1000-series values (`1001` unauthorized, `1002` forbidden, `1003` rate limited, `1004` payload too large, `1005` unsupported media type, `1006` bad request, `1007` not found, `1008` method not allowed, `1009` internal error). Unexpected transport exceptions are logged and returned as HTTP `500` with code `1009`.

Transport error responses include `jsonrpc: "2.0"` and omit `id` when no valid request id could be determined.

## Future database module extension path

> **Status: not implemented in v1.** The `modules` configuration section is accepted and reserved, but the server currently registers no database tools, no database connections, and no dependencies on any database extension. This section only documents the intended extension path so future work can follow the existing boundaries.

The tool layer is deliberately decoupled from transport and protocol:

1. **Configuration.** `modules` is already a free-form JSON object preserved by `Config`. A future module would add a validated subsection such as `modules.database` (DSN pieces or host/port/database/user/password via `${ENV:...}`, allowed operations, row limits, timeouts). Secrets should be provided through environment interpolation and never logged. Validation should fail closed (`Config` is the single place for schema checks and defaults).
2. **Service layer.** Add a service under `src/Database/` (for example `DatabaseManager` / query executor) that owns connections, parameter binding, row limits and timeout enforcement. Use PDO with native prepared statements and `PDO::ATTR_EMULATE_PREPARES = false`; do not add a Composer dependency. Credentials come from config/env, not from tool arguments. Use the same exception hierarchy so failures map to `isError: true` without leaking connection strings.
3. **Tool provider.** Add `src/Mcp/Tool/DatabaseTools.php` implementing a `register(ToolRegistry $registry)` method in the same style as `FilesystemTools`/`ArchiveTools`, returning `ClosureTool` instances with strict `Schema` definitions, `Input` validation, and explicit scope declarations.
4. **New scopes.** Database access is a different capability from filesystem access. Introduce one or more new scope names (for example `database.read`, `database.write`) in `Config::SCOPES`, `Authorization::effectiveScopes`, `permissions`, and the CLI `token:generate` validation. Do not reuse `read`/`write` for SQL access; filesystem and database permissions should be grantable independently. Keep `permissions.read` mandatory for the filesystem server only if the module remains part of this server; alternatively gate the module on `permissions.database=true`.
5. **Wiring.** In `Bootstrap`, only instantiate the module when enabled and configured (`modules.database.enabled === true`), then call `$tools->register($registry)`. `ToolDispatcher`, `McpServer` and the transport need no changes: tool visibility, ordering, auditing and error mapping already work per tool.
6. **Audit and limits.** Feed database tool calls through the existing `ToolDispatcher` hooks. Add redaction rules for SQL text and bound parameters in `AuditLogger::SENSITIVE_KEYS` (and extend `Logger::redact`) before logging any SQL. Enforce row/result-size limits analogous to `limits.max_read_bytes` and `limits.max_search_results`, and apply per-request timeouts via the database driver rather than shell commands.
7. **Tests.** Add a `database` suite that is skipped when the PDO driver or a test database is unavailable, plus unit tests for configuration validation and scope visibility. Keep the same harness (`TestEnvironment`) so the module is exercised through `TestMcp::modern`/`legacy`.

Keeping the module behind a provider + service + new scopes means v1 behavior, security invariants, and existing tests are unaffected when the module is absent.
