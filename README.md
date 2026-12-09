# sql-splitter

[![Tests](https://github.com/Mirzaabdulazizbaig/sql-splitter/actions/workflows/tests.yml/badge.svg)](https://github.com/Mirzaabdulazizbaig/sql-splitter/actions/workflows/tests.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

Split a MySQL / MariaDB `.sql` script into individual statements, the same way the `mysql` client and phpMyAdmin do, so you can run it through PDO one statement at a time.

PDO can't run a whole script with triggers or stored procedures in one call, and splitting on `;` breaks as soon as a semicolon appears inside a string, a comment or a `BEGIN ... END` block. This library handles all of those in a single pass, with **zero dependencies** and one small class.

It's useful for:

- Installers and "one-click setup" pages that create a database from `schema.sql`
- Test suites that load fixtures or reset a database
- Migration tools and CLI scripts that import SQL dumps

## Install

```bash
composer require mirzaabdulazizbaig/sql-splitter
```

Requires PHP 7.4 or newer.

## Usage

```php
use AzizBaig\SqlSplitter\SqlSplitter;

// Run a whole file on a PDO connection
$pdo = new PDO('mysql:host=127.0.0.1;dbname=app;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$count = SqlSplitter::runFile($pdo, __DIR__ . '/database/schema.sql');
echo "Ran $count statements";

// Or just split, and do what you like with the statements
$statements = SqlSplitter::split(file_get_contents('dump.sql'));

// Stream large files lazily; the key is the line each statement starts on
foreach ((new SqlSplitter())->iterate($sql) as $line => $statement) {
    echo "line $line: $statement\n";
}
```

If a statement fails, `run()` and `runFile()` throw a `RuntimeException` that names the line the statement starts on, for example `SQL error in statement starting on line 42: ...`. The original `PDOException` is attached as the previous exception.

## What it handles

| Input | Behaviour |
|-------|-----------|
| `DELIMITER $$` … `END$$` … `DELIMITER ;` | Triggers, procedures, functions and events come out as one statement each. Any delimiter works (`$$`, `//`, `;;`), and the command is case-insensitive. |
| `'a;b'`, `"a;b"`, `` `a;b` `` | Semicolons inside quotes are ignored. Supports `\'` escapes and doubled quotes (`'it''s'`). |
| `-- comment`, `# comment`, `/* comment */` | Removed. Pass `true` as the second argument to `split()` to keep them inside statements. `--` only starts a comment when it's followed by a space, matching MySQL, so `5--1` stays intact. |
| `/*!40101 SET NAMES utf8mb4 */`, `/*+ hints */` | Always kept, because MySQL executes them. |
| CRLF line endings, UTF-8 BOM, multibyte text | Handled. |
| Missing final delimiter | The last statement is still returned. |

## API

| Method | Returns |
|--------|---------|
| `SqlSplitter::split(string $sql, bool $keepComments = false)` | `list<string>` |
| `SqlSplitter::splitFile(string $path, bool $keepComments = false)` | `list<string>` |
| `SqlSplitter::run(PDO $pdo, string $sql)` | `int`, the number of statements run |
| `SqlSplitter::runFile(PDO $pdo, string $path)` | `int` |
| `(new SqlSplitter($keepComments))->iterate(string $sql)` | `Generator<int line, string statement>` |

Statements are returned trimmed and without their delimiter.

## Tests

```bash
composer test
```

The tests are plain PHP, so they also run without Composer: `php tests/run.php`.

## Contributing

Bug reports with a small SQL sample that splits wrongly are very welcome, as are pull requests. Please add a test case in `tests/run.php` for anything you fix.

## License

MIT © Mirza Abdul Aziz Baig
