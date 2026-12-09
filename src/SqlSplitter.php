<?php

declare(strict_types=1);

namespace AzizBaig\SqlSplitter;

use Generator;
use PDO;
use RuntimeException;

/**
 * Splits a MySQL / MariaDB script into individual statements, the way the
 * `mysql` command-line client and phpMyAdmin do.
 *
 * Handles:
 *  - `DELIMITER $$` / `DELIMITER //` blocks (triggers, procedures, functions, events)
 *  - single-quoted, double-quoted and backtick-quoted text, with backslash
 *    escapes and doubled quotes ('it''s')
 *  - `-- ` line comments, `#` line comments and C-style comments
 *  - MySQL executable comments (`/*!40101 SET ... *\/`) and optimizer hints
 *    (`/*+ ... *\/`), which are always kept because the server runs them
 *  - Windows (CRLF) and Unix line endings
 *
 * No dependencies, no regex soup: one pass over the input.
 */
final class SqlSplitter
{
    /** @var bool */
    private $keepComments;

    /**
     * @param bool $keepComments Keep ordinary comments inside statements.
     *                           Executable comments and optimizer hints are
     *                           always kept.
     */
    public function __construct(bool $keepComments = false)
    {
        $this->keepComments = $keepComments;
    }

    /**
     * Split a SQL script into a list of statements (without delimiters).
     *
     * @return list<string>
     */
    public static function split(string $sql, bool $keepComments = false): array
    {
        return array_values(iterator_to_array((new self($keepComments))->iterate($sql), false));
    }

    /**
     * Split a .sql file into a list of statements.
     *
     * @return list<string>
     */
    public static function splitFile(string $path, bool $keepComments = false): array
    {
        return self::split(self::readFile($path), $keepComments);
    }

    /**
     * Run every statement of a SQL script on a PDO connection.
     *
     * @return int Number of statements executed.
     */
    public static function run(PDO $pdo, string $sql): int
    {
        $count = 0;
        foreach ((new self())->iterate($sql) as $line => $statement) {
            try {
                $pdo->exec($statement);
            } catch (\PDOException $e) {
                throw new RuntimeException(
                    sprintf('SQL error in statement starting on line %d: %s', $line, $e->getMessage()),
                    0,
                    $e
                );
            }
            $count++;
        }

        return $count;
    }

    /**
     * Run every statement of a .sql file on a PDO connection.
     *
     * @return int Number of statements executed.
     */
    public static function runFile(PDO $pdo, string $path): int
    {
        return self::run($pdo, self::readFile($path));
    }

    /**
     * Lazily yield statements. The key is the 1-based line number on which
     * the statement starts, which is handy for error messages.
     *
     * @return Generator<int, string>
     */
    public function iterate(string $sql): Generator
    {
        // Strip a UTF-8 byte order mark.
        if (strncmp($sql, "\xEF\xBB\xBF", 3) === 0) {
            $sql = substr($sql, 3);
        }

        $n = strlen($sql);
        $i = 0;
        $delimiter = ';';
        $buffer = '';
        $start = 0;      // offset where the current statement starts
        $line = 1;       // line number at offset $lineAt
        $lineAt = 0;

        while ($i < $n) {
            $c = $sql[$i];

            // Between statements: skip whitespace and look for DELIMITER.
            if ($buffer === '') {
                if ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r") {
                    $i++;
                    continue;
                }
                if (($c === 'd' || $c === 'D')
                    && preg_match('/\GDELIMITER[ \t]+(\S+)[^\n]*(?:\n|$)/i', $sql, $m, 0, $i)
                ) {
                    $delimiter = $m[1];
                    $i += strlen($m[0]);
                    continue;
                }
                if (!$this->startsComment($sql, $i, $n)) {
                    $start = $i;
                }
            }

            // Quoted text: copy verbatim up to the closing quote.
            if ($c === "'" || $c === '"' || $c === '`') {
                $j = $this->findQuoteEnd($sql, $i, $n, $c);
                $buffer .= substr($sql, $i, $j - $i);
                $i = $j;
                continue;
            }

            // Comments.
            $next = $i + 1 < $n ? $sql[$i + 1] : '';
            $isDashComment = $c === '-' && $next === '-'
                && ($i + 2 >= $n || ctype_space($sql[$i + 2]) || ctype_cntrl($sql[$i + 2]));
            if ($isDashComment || $c === '#') {
                $end = strpos($sql, "\n", $i);
                $end = $end === false ? $n : $end;
                if ($this->keepComments && $buffer !== '') {
                    $buffer .= substr($sql, $i, $end - $i);
                }
                $i = $end;
                continue;
            }
            if ($c === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $end = $end === false ? $n : $end + 2;
                $third = $i + 2 < $n ? $sql[$i + 2] : '';
                if ($third === '!' || $third === '+') {
                    // Executable comment or optimizer hint: part of the statement.
                    if ($buffer === '') {
                        $start = $i;
                    }
                    $buffer .= substr($sql, $i, $end - $i);
                } elseif ($this->keepComments && $buffer !== '') {
                    $buffer .= substr($sql, $i, $end - $i);
                } elseif ($buffer !== '') {
                    $buffer .= ' ';
                }
                $i = $end;
                continue;
            }

            // End of statement.
            if ($c === $delimiter[0] && substr($sql, $i, strlen($delimiter)) === $delimiter) {
                $statement = trim($buffer);
                if ($statement !== '') {
                    $line += substr_count($sql, "\n", $lineAt, $start - $lineAt);
                    $lineAt = $start;
                    yield $line => $statement;
                }
                $buffer = '';
                $i += strlen($delimiter);
                continue;
            }

            $buffer .= $c;
            $i++;
        }

        // A last statement without a trailing delimiter.
        $statement = trim($buffer);
        if ($statement !== '') {
            $line += substr_count($sql, "\n", $lineAt, $start - $lineAt);
            yield $line => $statement;
        }
    }

    private function startsComment(string $sql, int $i, int $n): bool
    {
        $c = $sql[$i];
        $next = $i + 1 < $n ? $sql[$i + 1] : '';

        if ($c === '#') {
            return true;
        }
        if ($c === '-' && $next === '-') {
            return $i + 2 >= $n || ctype_space($sql[$i + 2]) || ctype_cntrl($sql[$i + 2]);
        }
        if ($c === '/' && $next === '*') {
            $third = $i + 2 < $n ? $sql[$i + 2] : '';

            return $third !== '!' && $third !== '+';
        }

        return false;
    }

    /**
     * Returns the offset just past the closing quote (or the end of input
     * if the quote is never closed).
     */
    private function findQuoteEnd(string $sql, int $i, int $n, string $quote): int
    {
        $j = $i + 1;
        while ($j < $n) {
            $c = $sql[$j];
            if ($c === '\\' && $quote !== '`') {
                $j += 2;
                continue;
            }
            if ($c === $quote) {
                if ($j + 1 < $n && $sql[$j + 1] === $quote) {
                    $j += 2; // doubled quote: 'it''s'
                    continue;
                }

                return $j + 1;
            }
            $j++;
        }

        return $n;
    }

    private static function readFile(string $path): string
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException(sprintf('Cannot read SQL file: %s', $path));
        }
        $sql = file_get_contents($path);
        if ($sql === false) {
            throw new RuntimeException(sprintf('Cannot read SQL file: %s', $path));
        }

        return $sql;
    }
}
