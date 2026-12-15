<?php

	namespace Quellabs\ObjectQuel\DatabaseAdapter;

	use Cake\Database\Driver;
	use Cake\Database\Exception\DatabaseException;

	/**
	 * The REGEXP function SQLite lacks, registered per connection with MySQL semantics:
	 * case-insensitive matching, NULL for a NULL operand, 1/0 otherwise, and an error for an invalid pattern.
	 */
	class SqliteRegexpFunction {

		/** Delimiter for the PCRE pattern; a control character no regular expression is expected to contain */
		private const DELIMITER = "\x01";

		/**
		 * Registers regexp() on the SQLite connection behind the given driver.
		 * @param Driver $driver A connected or connectable CakePHP SQLite driver
		 * @return void
		 */
		public static function register(Driver $driver): void {
			// CakePHP exposes no public accessor for the PDO instance, which user-defined functions need
			$pdo = (fn(): \PDO => $this->getPdo())->call($driver);
			$callback = [self::class, 'match'];

			if ($pdo instanceof \Pdo\Sqlite) {
				$pdo->createFunction('regexp', $callback, 2, \Pdo\Sqlite::DETERMINISTIC);
				return;
			}

			$pdo->sqliteCreateFunction('regexp', $callback, 2, \PDO::SQLITE_DETERMINISTIC);
		}

		/**
		 * Evaluates "value REGEXP pattern"; SQLite passes the pattern first.
		 * @param mixed $pattern The regular expression
		 * @param mixed $value The value to test
		 * @return int|null 1 on a match, 0 otherwise, NULL when either operand is NULL
		 * @throws DatabaseException When the pattern is not a valid regular expression
		 */
		public static function match(mixed $pattern, mixed $value): ?int {
			if ($pattern === null || $value === null) {
				return null;
			}

			if (!is_scalar($pattern) || !is_scalar($value)) {
				throw new DatabaseException('REGEXP expects scalar operands');
			}

			$result = @preg_match(self::DELIMITER . $pattern . self::DELIMITER . 'iu', (string)$value);

			if ($result === false) {
				throw new DatabaseException("Invalid regular expression '{$pattern}'");
			}

			return $result;
		}
	}
