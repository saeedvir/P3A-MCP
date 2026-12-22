<?php

declare(strict_types=1);

namespace Assistant\Server;

use Assistant\Core\Config;
use Assistant\Exception\ToolException;

/**
 * Inspects effective PHP configuration without phpinfo(): ini_get/ini_get_all
 * values, the loaded ini file location, and — only when explicitly authorized by
 * permissions.server_info.php_ini_file_read — the raw contents of the file PHP
 * itself reports, with sensitive lines redacted.
 */
final class PhpConfigInspector
{
    private const SENSITIVE_LINE = '/\b(password|passwd|secret|api[_-]?key|token|auth|credential|private[_-]?key|ssl[_-]?cert)\s*=/i';

    private const MAX_FILE_BYTES = 200_000;

    /** @return list<string> */
    private const DIRECTIVES = [
        'memory_limit', 'max_execution_time', 'max_input_vars', 'upload_max_filesize',
        'post_max_size', 'date.timezone', 'display_errors', 'log_errors', 'error_reporting',
        'session.save_path', 'session.cookie_httponly', 'session.cookie_secure',
        'pdo_mysql.default_socket', 'mysqli.default_socket', 'mysqli.default_host',
        'open_basedir', 'disable_functions', 'disable_classes', 'allow_url_fopen',
        'realpath_cache_size', 'file_uploads', 'default_charset',
    ];

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param list<string> $requested specific directives to include when non-empty
     * @return array<string, mixed>
     */
    public function config(array $requested = []): array
    {
        $all = ini_get_all();
        $directives = [];
        foreach ($requested !== [] ? $requested : self::DIRECTIVES as $name) {
            $name = (string) $name;
            $directives[$name] = $this->directive($all, $name);
        }

        return [
            'loaded_file' => $this->loadedFile(),
            'scanned_files' => $this->scannedFiles(),
            'directives' => $directives,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function directiveValue(?string $name): array
    {
        $all = ini_get_all();
        return $this->directive($all, (string) $name);
    }

    /**
     * Read the loaded php.ini file contents with sensitive lines redacted.
     * The file is only ever the one PHP itself reports; agent-supplied paths are
     * never accepted.
     *
     * @return array<string, mixed>
     */
    public function iniFileContents(): array
    {
        if ($this->config->get('permissions.server_info.php_ini_file_read', false) !== true) {
            throw new ToolException('Reading the raw php.ini file is disabled by permissions.server_info.php_ini_file_read.');
        }
        $path = (string) php_ini_loaded_file();
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return ['file' => $path !== '' ? $path : null, 'note' => 'No loaded php.ini file was reported by PHP.'];
        }

        $raw = file_get_contents($path, false, null, 0, self::MAX_FILE_BYTES);
        if ($raw === false) {
            return ['file' => $path, 'note' => 'The php.ini file could not be read.'];
        }

        $lines = explode("\n", rtrim($raw, "\n"));
        $out = [];
        $redacted = 0;
        foreach ($lines as $line) {
            if (preg_match(self::SENSITIVE_LINE, $line) === 1) {
                $key = preg_match('/^\s*([A-Za-z0-9_.\-]+)\s*=/', $line, $m) ? $m[1] : 'value';
                $out[] = $key . ' = [redacted]';
                $redacted++;
                continue;
            }
            $out[] = $line;
        }

        return [
            'file' => $path,
            'line_count' => count($out),
            'redacted_lines' => $redacted,
            'content' => implode("\n", $out),
        ];
    }

    /** @return array<string, mixed> */
    private function directive(array $all, string $name): array
    {
        $value = ini_get($name);
        $sections = $all[$name] ?? [];
        return [
            'value' => $value,
            'runtime_modifiable' => $this->runtimeModifiable($name),
            'source_section' => $sections !== [] ? array_keys($sections) : null,
        ];
    }

    private function runtimeModifiable(string $name): ?bool
    {
        // PHP does not expose a clean "is this directive INI_USER/INI_ALL" flag to
        // userland; report null (unknown) rather than guess.
        return null;
    }

    private function loadedFile(): ?string
    {
        $path = (string) php_ini_loaded_file();
        return $path !== '' ? $path : null;
    }

    /** @return list<string> */
    private function scannedFiles(): array
    {
        $scanned = php_ini_scanned_files();
        return $scanned === false ? [] : array_values($scanned);
    }
}
