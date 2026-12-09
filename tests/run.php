<?php

declare(strict_types=1);

/*
 * Plain-PHP test runner, so the tests run anywhere PHP does:
 *   php tests/run.php
 */

require __DIR__ . '/../src/SqlSplitter.php';

use AzizBaig\SqlSplitter\SqlSplitter;

$failures = 0;
$total = 0;

function check(string $name, $expected, $actual): void
{
    global $failures, $total;
    $total++;
    if ($expected === $actual) {
        echo "  ok   $name\n";
        return;
    }
    $failures++;
    echo "  FAIL $name\n";
    echo '       expected: ' . var_export($expected, true) . "\n";
    echo '       actual:   ' . var_export($actual, true) . "\n";
}

echo "SqlSplitter tests\n";

check('simple statements',
    ['SELECT 1', 'SELECT 2'],
    SqlSplitter::split("SELECT 1; SELECT 2;"));

check('last statement without delimiter',
    ['SELECT 1', 'SELECT 2'],
    SqlSplitter::split("SELECT 1;\nSELECT 2"));

check('empty input',
    [],
    SqlSplitter::split("  \n\n ;; ; \n"));

check('semicolon inside single quotes',
    ["INSERT INTO t VALUES ('a;b')", 'SELECT 1'],
    SqlSplitter::split("INSERT INTO t VALUES ('a;b'); SELECT 1;"));

check('escaped and doubled quotes',
    ["SELECT 'it\\'s; ok'", "SELECT 'it''s; ok'"],
    SqlSplitter::split("SELECT 'it\\'s; ok'; SELECT 'it''s; ok';"));

check('double quotes and backticks',
    ['SELECT "a;b", `we;ird` FROM t'],
    SqlSplitter::split('SELECT "a;b", `we;ird` FROM t;'));

check('backslash is literal inside backticks',
    ['SELECT `a\\` FROM t', 'SELECT 2'],
    SqlSplitter::split('SELECT `a\\` FROM t; SELECT 2;'));

check('line comments are removed',
    ['SELECT 1', 'SELECT 2'],
    SqlSplitter::split("-- first; not a statement\nSELECT 1; # it's a comment; really\nSELECT 2;"));

check('double dash without space is not a comment',
    ['SELECT 5--1'],
    SqlSplitter::split("SELECT 5--1;"));

check('block comments are removed',
    ['SELECT   1'],
    SqlSplitter::split("/* header; with semicolon */ SELECT /* x; */ 1;"));

check('keepComments option',
    ["SELECT 1 -- trailing", "SELECT /* why */ 2"],
    SqlSplitter::split("SELECT 1 -- trailing\n; SELECT /* why */ 2;", true));

check('executable comments are kept',
    ['/*!40101 SET NAMES utf8mb4 */', 'SELECT /*+ MAX_EXECUTION_TIME(1000) */ 1'],
    SqlSplitter::split("/*!40101 SET NAMES utf8mb4 */;\nSELECT /*+ MAX_EXECUTION_TIME(1000) */ 1;"));

$trigger = <<<SQL
DROP TRIGGER IF EXISTS trg;
DELIMITER $$
CREATE TRIGGER trg BEFORE INSERT ON t
FOR EACH ROW
BEGIN
  SET NEW.a = 'x;y';
  SET NEW.b = 2;
END$$
DELIMITER ;
SELECT 1;
SQL;
check('DELIMITER blocks (triggers)',
    [
        'DROP TRIGGER IF EXISTS trg',
        "CREATE TRIGGER trg BEFORE INSERT ON t\nFOR EACH ROW\nBEGIN\n  SET NEW.a = 'x;y';\n  SET NEW.b = 2;\nEND",
        'SELECT 1',
    ],
    SqlSplitter::split($trigger));

check('lowercase delimiter command and // delimiter',
    ['CREATE PROCEDURE p() BEGIN SELECT 1; END', 'CALL p()'],
    SqlSplitter::split("delimiter //\nCREATE PROCEDURE p() BEGIN SELECT 1; END //\ndelimiter ;\nCALL p();"));

check('CRLF line endings',
    ['SELECT 1', 'SELECT 2'],
    SqlSplitter::split("-- c\r\nSELECT 1;\r\nSELECT 2;\r\n"));

check('UTF-8 BOM is ignored',
    ['SELECT 1'],
    SqlSplitter::split("\xEF\xBB\xBFSELECT 1;"));

check('multibyte text survives',
    ["INSERT INTO t VALUES ('café; 東京')"],
    SqlSplitter::split("INSERT INTO t VALUES ('café; 東京');"));

check('unterminated quote does not loop forever',
    ["SELECT 'oops; SELECT 2;"],
    SqlSplitter::split("SELECT 'oops; SELECT 2;"));

$lines = [];
foreach ((new SqlSplitter())->iterate("-- header\n\nSELECT 1;\n\nSELECT\n  2;\n/* c */ SELECT 3;") as $line => $sql) {
    $lines[$line] = $sql;
}
check('keys are starting line numbers',
    [3 => 'SELECT 1', 5 => "SELECT\n  2", 7 => 'SELECT 3'],
    $lines);

if (extension_loaded('pdo_sqlite')) {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $count = SqlSplitter::run($pdo, "CREATE TABLE t (a TEXT);\nINSERT INTO t VALUES ('x;y');\nINSERT INTO t VALUES ('z');");
    check('run() executes every statement', 3, $count);
    check('run() inserted the rows', 2, (int) $pdo->query('SELECT COUNT(*) FROM t')->fetchColumn());

    $message = '';
    try {
        SqlSplitter::run($pdo, "SELECT 1;\n\nSELEKT broken;");
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
    }
    check('run() reports the failing line', true, strpos($message, 'line 3') !== false);
}

echo "\n" . ($total - $failures) . "/$total passed\n";
exit($failures === 0 ? 0 : 1);
