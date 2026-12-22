<?php

declare(strict_types=1);

namespace Assistant\Database\Query;

use Assistant\Exception\DatabaseException;

/**
 * Classifies SQL statements and enforces single-statement execution.
 *
 * This is a lexical pre-filter (leading keyword detection + top-level semicolon
 * counting outside quotes and comments). It is NOT the security boundary: the
 * executor additionally refuses multi-statement execution at the PDO driver
 * level and the database account's own grants limit what any statement can do.
 */
final class QueryClassifier
{
    public const KINDS = [
        'select', 'show', 'describe', 'explain',
        'insert', 'update', 'delete', 'replace',
        'create', 'alter', 'drop', 'truncate',
        'call', 'grant', 'set', 'use', 'lock', 'transaction', 'other',
    ];

    /**
     * @return array{kind: string, statement: string}
     *
     * @throws DatabaseException when the input contains more than one statement
     */
    public function classify(string $sql): array
    {
        $trimmed = trim($sql);
        if ($trimmed === '') {
            throw new DatabaseException('An SQL statement is required.');
        }
        $this->assertSingleStatement($trimmed);
        return ['kind' => $this->kindOf($trimmed), 'statement' => $this->normalize($trimmed)];
    }

    /**
     * @throws DatabaseException
     */
    public function assertSingleStatement(string $sql): void
    {
        $depth = 0;
        $inSingle = $inDouble = $inBacktick = $inLine = false;
        $inBlock = false;
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $ch = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';
            if ($inLine) {
                if ($ch === "\n") {
                    $inLine = false;
                }
                continue;
            }
            if ($inBlock) {
                if ($ch === '*' && $next === '/') {
                    $inBlock = false;
                    $i++;
                }
                continue;
            }
            if ($inSingle) {
                if ($ch === '\\' && $next !== '') {
                    $i++; // escaped character (\' \\ \" ...) — skip both.
                } elseif ($ch === "'") {
                    if ($next === "'") {
                        $i++; // doubled quote ("''") stays inside the string.
                    } else {
                        $inSingle = false;
                    }
                }
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\' && $next !== '') {
                    $i++;
                } elseif ($ch === '"') {
                    if ($next === '"') {
                        $i++;
                    } else {
                        $inDouble = false;
                    }
                }
                continue;
            }
            if ($inBacktick) {
                if ($ch === '`') {
                    $inBacktick = false;
                }
                continue;
            }
            switch (true) {
                case $ch === '#' || ($ch === '-' && $next === '-'):
                    $inLine = true;
                    break;
                case $ch === '/' && $next === '*':
                    $inBlock = true;
                    $i++;
                    break;
                case $ch === "'":
                    $inSingle = true;
                    break;
                case $ch === '"':
                    $inDouble = true;
                    break;
                case $ch === '`':
                    $inBacktick = true;
                    break;
                case $ch === '(':
                    $depth++;
                    break;
                case $ch === ')':
                    $depth--;
                    break;
                case $ch === ';' && $depth === 0:
                    $rest = $this->stripTrailingComments(substr($sql, $i + 1));
                    if (trim($rest) !== '') {
                        throw new DatabaseException('Only a single SQL statement is allowed.');
                    }
                    break;
            }
        }
        if ($inBlock || $inSingle || $inDouble || $inBacktick) {
            throw new DatabaseException('Unbalanced quotes or comments in the SQL statement.');
        }
        if ($depth !== 0) {
            throw new DatabaseException('Unbalanced parentheses in the SQL statement.');
        }
    }

    private function kindOf(string $sql): string
    {
        $stmt = $this->stripLeadingComments($sql);
        if (!preg_match('/^([A-Za-z_]+)/', $stmt, $m)) {
            return 'other';
        }
        switch (strtoupper($m[1])) {
            case 'SELECT':
            case 'WITH':
                return 'select';
            case 'SHOW':
                return 'show';
            case 'DESCRIBE':
            case 'DESC':
                return 'describe';
            case 'EXPLAIN':
                return 'explain';
            case 'INSERT':
                return 'insert';
            case 'UPDATE':
                return 'update';
            case 'DELETE':
                return 'delete';
            case 'REPLACE':
                return 'replace';
            case 'CREATE':
                return 'create';
            case 'ALTER':
                return 'alter';
            case 'DROP':
                return 'drop';
            case 'TRUNCATE':
                return 'truncate';
            case 'CALL':
                return 'call';
            case 'GRANT':
            case 'REVOKE':
                return 'grant';
            case 'SET':
                return 'set';
            case 'USE':
                return 'use';
            case 'LOCK':
            case 'UNLOCK':
                return 'lock';
            case 'BEGIN':
            case 'COMMIT':
            case 'ROLLBACK':
                return 'transaction';
            default:
                return 'other';
        }
    }

    private function stripLeadingComments(string $sql): string
    {
        $s = $sql;
        while (true) {
            $s = ltrim($s);
            if (str_starts_with($s, '#') || str_starts_with($s, '--')) {
                $nl = strpos($s, "\n");
                if ($nl === false) {
                    return '';
                }
                $s = substr($s, $nl + 1);
                continue;
            }
            if (str_starts_with($s, '/*')) {
                $end = strpos($s, '*/');
                if ($end === false) {
                    return '';
                }
                $s = substr($s, $end + 2);
                continue;
            }
            return $s;
        }
    }

    /** Normalize: collapse inner whitespace for a stable display/summary form. */
    private function normalize(string $sql): string
    {
        $out = preg_replace('/\s+/', ' ', trim($sql));
        return $out === '' ? '' : $out;
    }

    /**
     * Remove trailing whitespace and trailing comments (line or block) one at a time,
     * so that only a genuine second statement counts as a violation.
     */
    private function stripTrailingComments(string $sql): string
    {
        while (true) {
            $s = rtrim($sql);
            if ($s === '') {
                return '';
            }
            if (preg_match('/^(.*?)(--[^\n]*|#[^\n]*|\/\*.*?\*\/)\s*$/s', $s, $m)) {
                $sql = $m[1];
                continue;
            }
            return $s;
        }
    }
}
