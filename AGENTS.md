# AGENTS.md

Guidance for AI agents (and humans) working on this repository, and for agents using the deployed MCP server.

## What this project is

A framework-free **PHP 8.3+** MCP (Model Context Protocol) file-management server for Linux shared hosting. It exposes one isolated workspace to AI agents over Streamable HTTP (`POST /mcp`, `DELETE /mcp`) with dual-era MCP support (modern `2026-07-28` stateless, plus legacy session-based `2025-11-25` / `2025-06-18` / `2025-03-26`), bearer authentication, permission-scoped tools, workspace isolation, hardened ZIP handling, rate limiting, structured logging, and audit trails.

There is no framework, no Composer dependency, no database, and no shell execution. See [docs/architecture.md](docs/architecture.md).

## Working in this codebase

- **Language / runtime:** PHP 8.3+ only. Every file starts with `declare(strict_types=1);` and lives in the `Assistant\` namespace (`src/autoload.php` registers a PSR-4-style autoloader).
- **No new external dependencies.** Do not add Composer packages, Node, Python, Docker, Redis, or shell commands. Runtime requires `ext-json` and `ext-zip`; `ext-mbstring`, `ext-fileinfo`, `ext-zlib` are recommended.
- **Exception hierarchy lives in `src/Exception/Exceptions.php`.** Tools and services throw domain exceptions; `ToolDispatcher` converts them into MCP tool results (`isError: true`) without leaking stack traces.
- **Tool schema + runtime validation.** Each tool declares a strict JSON Schema (`additionalProperties: false` via `Schema`) and re-checks keys with `Input::assertKnown(...)` inside `execute()`. If you add an argument, update both the schema and the runtime check, and keep defaults aligned with `limits.*` / `archive.*` configuration.
- **Scopes are declared per tool.** Tools that mutate need `write`; deletes need `delete`; ZIP creation/extraction needs `write` + `archive`; `delete_archive` needs `delete` + `archive`. Read/discovery/search tools need only `read`. `ToolDispatcher` hides tools whose required scopes are not all effective.
- **Audit hooks.** `ToolDispatcher` calls `AuditLogger::toolCall()` and `AuditLogger::mutation()` automatically for non-`readOnlyHint` tools. Do not bypass the dispatcher for new tools; register them through a `ToolRegistry` provider instead.
- **Redaction.** Never log raw request bodies, file contents, bearer tokens, or `token_sha256` values. `Logger::redact()` already scrubs sensitive keys and `Bearer ...` strings; `AuditLogger::summarizeArguments()` redacts sensitive argument values. If you add a new sensitive argument name, extend `AuditLogger::SENSITIVE_KEYS`.
- **Workspace isolation.** All filesystem access goes through `PathGuard`/`PathResolver`. Do not call `realpath()`/`readfile()` on user-supplied paths outside those helpers. New filesystem features must respect `security.denied_paths`, exclusions, and the symlink policy.
- **Configuration validation is in `Config::normalizeAndValidate()`.** Keep it fail-closed; add validation for any new key with sensible defaults and range checks.

## How to add a tool (pattern)

1. Pick a provider (`src/Mcp/Tool/FilesystemTools.php`, `EditTools.php`, `SearchTools.php`, `ArchiveTools.php`) or add a new provider class in the same directory.
2. In the provider's `register(ToolRegistry $registry)` method, add a `ClosureTool`:
   - name (snake_case, unique), title, description, `inputSchema` (strict, `additionalProperties: false`), `requiredScopes()` list, and optional `readOnlyHint` / `destructiveHint` annotations.
   - Body: validate with `Input` helpers, resolve paths with the injected services, and throw domain exceptions on failure.
3. Register the provider in `Bootstrap.php` (the same place `FilesystemTools`, `EditTools`, `SearchTools`, and `ArchiveTools` are wired).
4. Add tests under `tests/suites/` (a new suite or an existing one) that:
   - assert the tool is visible for the right scopes and hidden otherwise;
   - cover at least one success and one failure/edge case;
   - use the `TestMcp` helpers (`modernOk`, `modern`, `legacy`) for protocol-level checks and `$env->tool()` for direct tool execution.
5. Update `docs/mcp.md` (tool reference) and `README.md` (counts/groups) if the tool list changes.

## Running checks

From the project root:

```bash
php tests/run.php                 # all suites
php tests/run.php security        # filter by substring
TEST_KEEP=1 php tests/run.php     # keep tests/.tmp for inspection
```

- Lint: `find src tests public bin -name '*.php' -exec php -l {} \;`
- The runner creates isolated `tests/.tmp/...` environments; it deletes that tree at the end unless `TEST_KEEP=1`.
- Do not claim a feature is done unless the relevant tests pass and the feature is exercised by at least one test or a verified manual step.

## Using the server as an MCP client (agent-to-agent)

When you are the *caller* of this server's tools, follow these rules:

- **Discover first.** Call `server/discover` (modern) or `initialize` (legacy) and then `tools/list` to see which tools are actually visible for your token. A 401/1001 means the bearer token is wrong or missing; `-32022` means the protocol version is unsupported.
- **Read before writing.** Use `read_file`, `read_file_lines`, or `get_file_info` (which returns `sha256`) before `write_file`, `append_file`, `replace_in_file`, `replace_lines`, `insert_content`. Pass the returned `sha256` as `expected_sha256` to make edits atomic against concurrent changes; if the hash mismatches, re-read instead of retrying blindly.
- **Search before assuming.** Use `search_text` / `search_regex` with `include`/`exclude` globs and `max_results`/`max_files` bounds; results are capped and `truncated` is reported when the limit is hit.
- **ZIP safety order.** Call `zip_inspect` on an archive before `zip_extract`. `safe_to_extract` false, `unsafe_paths` > 0, `symlink_entries` > 0, `encrypted_entries` > 0, or `fits_limits` false means do not extract. Prefer `zip_list` for quick metadata.
- **Destructive tools.** `delete_file`, `delete_directory`, `delete_archive`, and `overwrite=true` variants are irreversible. Prefer reads / non-overwriting operations unless the user explicitly asked for deletion. `delete_directory` only removes non-empty trees when `recursive=true` *and* `security.allow_recursive_delete=true`.
- **Paths are workspace-relative.** Never send absolute paths, `..` segments, backslashes, drive letters, or `~`. Protected paths (`.env`, `*.pem`, `*.key`, `.assistant-config*`, and the server's own logs/cache) will be rejected.
- **Line endings and text only.** The text tools handle UTF-8 with the file's dominant line ending preserved; binary files are refused. `read_file_chunk` is for large files; `offset_bytes` must land on a character boundary.
- **Pagination.** List/find/search/`zip_list` are paged: `page` starts at 1, `limit` is bounded by `limits.pagination.max_limit` (default 500); check `has_more` / `truncated` and page until they are false.
- **Error handling.**
  - `result.isError: true` → a *tool* failure; `content[0].text` is the human message. Retry only after fixing the cause (for example re-read for hash mismatch, or change a path that hit a denied/protected rule).
  - JSON-RPC `error` → *protocol* failure. `-32602` with "Unknown tool" usually means your token lacks the required scopes; `-32020`/`-32022` are header/version problems; `1003` is a rate limit (honor `Retry-After`); `1001` is auth; `1002` is host/origin/HTTPS.
- **No shell, no database, no prompts/resources.** Only the 31 filesystem/ZIP tools exist. Do not attempt `shell`, `db`, `prompts/*`, or `resources/*` methods; they are not implemented and will error.

## Example: safe text-edit loop

```text
read_file(path="notes/a.txt")
  -> content, sha256: "abc..."
replace_in_file(path="notes/a.txt", search="foo", replace="bar",
                expected_sha256="abc...")
  -> replacements=1, new sha256
read_file(path="notes/a.txt")   # verify
  -> content, new sha256
```

If the `expected_sha256` mismatches, stop and re-read instead of forcing the write.

## Documentation and change reports

When you finish a batch of changes:

- Update affected docs (`README.md`, `docs/*.md`) in the same change.
- Run the full test suite and record pass/fail counts in the change report.
- Call out any new configuration keys, tool arguments, error codes, or security invariants you introduced.
- Do not leave `tests/.tmp` behind; use `TEST_KEEP=1` only for debugging.
