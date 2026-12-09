# Changelog

## 1.0.0 - 2026-12-08

First release.

- Split MySQL / MariaDB scripts into statements.
- `DELIMITER` support for triggers, procedures, functions and events.
- Quote handling for `'`, `"` and backticks, including escapes and doubled quotes.
- Removes `--`, `#` and `/* */` comments; keeps executable comments and optimizer hints.
- `run()` / `runFile()` helpers for PDO, with line numbers in error messages.
- Lazy `iterate()` generator keyed by starting line number.
