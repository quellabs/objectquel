<?php

	namespace Quellabs\ObjectQuel\ObjectQuel\QuelToSQL;

	use Quellabs\ObjectQuel\Capabilities\PlatformCapabilitiesInterface;
	use Quellabs\ObjectQuel\ObjectQuel\Helpers\SqlDialect\DDLTypeMapper;
	use Quellabs\ObjectQuel\ObjectQuel\Helpers\SqlDialect\ForeignKeyActionNormalizer;
	use Quellabs\ObjectQuel\ObjectQuel\Helpers\SqlDialect\SqlIdentifierQuoter;
	use Quellabs\ObjectQuel\ObjectQuel\Schema\DefaultConstraintNamer;
	use Quellabs\ObjectQuel\Exception\QuelException;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterAddColumn;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterAddForeignKey;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterDropColumn;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterDropForeignKey;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterDropPrimaryKey;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterOperation;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterRenameColumn;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterRetypeColumn;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterSetPrimaryKey;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterTable;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstColumnDefinition;
	use Quellabs\ObjectQuel\ObjectQuel\Schema\ForeignKeyConstraintNamer;

	/**
	 * Compiles an AstAlterTable statement's column, primary-key, and
	 * foreign-key sub-operations to dialect-correct DDL. Sibling to
	 * QuelToSQLCreate/QuelToSQLCreateIndex/QuelToSQLDestroy.
	 *
	 * Index sub-operations are sugar assembled into AstCreateIndex/
	 * AstDestroyIndex and run through those compilers instead (see
	 * Execution\Executors\AlterTableExecutor); foreign-key sub-operations
	 * ARE compiled directly here since most dialects support them natively
	 * in one ALTER TABLE statement.
	 *
	 * `retype`, primary-key changes, and foreign-key changes are
	 * unsupported on SQLite (no ALTER COLUMN/ADD/DROP CONSTRAINT), and
	 * adding IDENTITY via `retype` is unsupported on SQL Server. Both
	 * throw QuelException rather than emit wrong or partial SQL.
	 */
	class QuelToSQLAlter {

		private DDLTypeMapper $ddlTypeMapper;
		private SqlIdentifierQuoter $identifierQuoter;
		private PlatformCapabilitiesInterface $platform;

		/**
		 * QuelToSQLAlter constructor
		 * @param PlatformCapabilitiesInterface $platform
		 */
		public function __construct(PlatformCapabilitiesInterface $platform) {
			$this->ddlTypeMapper = new DDLTypeMapper($platform);
			$this->identifierQuoter = new SqlIdentifierQuoter($platform);
			$this->platform = $platform;
		}

		/**
		 * Compiles an `alter` statement's column, primary-key, and foreign-key sub-operations:
		 * `drop foreign key` first, column/primary-key ops in declaration order, `add foreign key`
		 * last. Index sub-operations are skipped; the caller compiles those.
		 * @param AstAlterTable $statement
		 * @param string[] $existingPrimaryKeyColumns Resolved by the caller via schema introspection; only consulted when the statement contains a primary-key sub-operation
		 * @param string|null $existingPrimaryKeyConstraintName Resolved by the caller; required only on pgsql/sqlsrv when a primary-key sub-operation must first drop an existing key
		 * @return list<string>
		 * @throws QuelException If a sub-operation isn't representable on the connected engine (see class docblock)
		 */
		public function convertToSQL(AstAlterTable $statement, array $existingPrimaryKeyColumns = [], ?string $existingPrimaryKeyConstraintName = null): array {
			$tableName = $statement->getTableName();
			$columnOperations = [];
			$dropForeignKeyStatements = [];
			$addForeignKeyStatements = [];

			foreach ($statement->getOperations() as $operation) {
				if ($operation instanceof AstAlterDropForeignKey) {
					$dropForeignKeyStatements[] = $this->compileDropForeignKey($tableName, $operation);
					continue;
				}

				if ($operation instanceof AstAlterAddForeignKey) {
					$addForeignKeyStatements[] = $this->compileAddForeignKey($tableName, $operation);
					continue;
				}

				$columnOperations[] = $operation;
			}

			if ($this->requiresSingleStatementPrimaryKeyChange() && $this->changesPrimaryKey($columnOperations)) {
				$statements = $this->compileMysqlPrimaryKeyChange($tableName, $columnOperations, $existingPrimaryKeyColumns);
			} else {
				$statements = $this->compileColumnOperations($tableName, $columnOperations, $existingPrimaryKeyColumns, $existingPrimaryKeyConstraintName);
			}

			return [...$dropForeignKeyStatements, ...$statements, ...$addForeignKeyStatements];
		}

		/**
		 * Compiles column and primary-key sub-operations to one or more
		 * statements each, in declaration order.
		 * @param string $tableName
		 * @param list<AstAlterOperation> $operations
		 * @param string[] $existingPrimaryKeyColumns
		 * @param string|null $existingPrimaryKeyConstraintName
		 * @return list<string>
		 * @throws QuelException
		 */
		private function compileColumnOperations(string $tableName, array $operations, array $existingPrimaryKeyColumns, ?string $existingPrimaryKeyConstraintName): array {
			$statements = [];

			foreach ($operations as $operation) {
				$statements = [
					...$statements,
					...match (true) {
						$operation instanceof AstAlterAddColumn => $this->compileAddColumn($tableName, $operation),
						$operation instanceof AstAlterDropColumn => [$this->compileDropColumn($tableName, $operation)],
						$operation instanceof AstAlterRenameColumn => [$this->compileRenameColumn($tableName, $operation)],
						$operation instanceof AstAlterRetypeColumn => $this->compileRetypeColumn($tableName, $operation),
						$operation instanceof AstAlterSetPrimaryKey => $this->compileSetPrimaryKey($tableName, $operation, $existingPrimaryKeyColumns, $existingPrimaryKeyConstraintName),
						$operation instanceof AstAlterDropPrimaryKey => $this->compileDropPrimaryKey($tableName, $existingPrimaryKeyColumns, $existingPrimaryKeyConstraintName),
						// Index sub-operations: compiled by the caller instead.
						default => [],
					},
				];
			}

			return $statements;
		}

		/**
		 * Whether any sub-operation sets or drops the primary key.
		 * @param list<AstAlterOperation> $operations
		 * @return bool
		 */
		private function changesPrimaryKey(array $operations): bool {
			foreach ($operations as $operation) {
				if ($operation instanceof AstAlterSetPrimaryKey || $operation instanceof AstAlterDropPrimaryKey) {
					return true;
				}
			}

			return false;
		}

		/**
		 * MySQL/MariaDB: compiles column and primary-key sub-operations in declaration order, folding
		 * consecutive ones into one ALTER TABLE, because an AUTO_INCREMENT column must be a key after
		 * every statement. A backfill's DROP DEFAULT follows its statement (see groupMysqlStatements()).
		 * @param string $tableName
		 * @param list<AstAlterOperation> $operations
		 * @param string[] $existingPrimaryKeyColumns
		 * @return list<string>
		 * @throws QuelException
		 */
		private function compileMysqlPrimaryKeyChange(string $tableName, array $operations, array $existingPrimaryKeyColumns): array {
			$statements = [];
			$hasPrimaryKey = $existingPrimaryKeyColumns !== [];

			foreach ($this->groupMysqlStatements($operations) as $group) {
				$clauses = [];
				$dropDefaultStatements = [];

				foreach ($group as $operation) {
					$clauses = [...$clauses, ...$this->mysqlCombinedClauses($tableName, $operation, $hasPrimaryKey)];

					if ($operation instanceof AstAlterAddColumn && $operation->getBackfillValue() !== null) {
						$dropDefaultStatements[] = $this->dropDefaultStatement($tableName, $operation->getColumn()->getName());
					}

					if ($this->isPrimaryKeyOperation($operation)) {
						$hasPrimaryKey = $operation instanceof AstAlterSetPrimaryKey;
					}
				}

				if ($clauses !== []) {
					$statements[] = sprintf('ALTER TABLE %s %s', $this->quotedTable($tableName), implode(', ', $clauses));
				}

				$statements = [...$statements, ...$dropDefaultStatements];
			}

			return $statements;
		}

		/**
		 * Splits operations, in declaration order, into groups that each compile to one ALTER TABLE.
		 * A group ends before an operation that conflicts with it (see conflictsWithGroup()).
		 * @param list<AstAlterOperation> $operations
		 * @return list<list<AstAlterOperation>>
		 */
		private function groupMysqlStatements(array $operations): array {
			$groups = [];
			$current = [];

			foreach ($operations as $operation) {
				if ($current !== [] && $this->conflictsWithGroup($operation, $current)) {
					$groups[] = $current;
					$current = [];
				}

				$current[] = $operation;
			}

			if ($current !== []) {
				$groups[] = $current;
			}

			return $groups;
		}

		/**
		 * Whether an operation must run after the group's statement: it touches a column the group
		 * already touches, both it and the group change the primary key, or it renames a column
		 * that a key change in the group names (the key would resolve against the new name).
		 * @param AstAlterOperation $operation
		 * @param list<AstAlterOperation> $group
		 * @return bool
		 */
		private function conflictsWithGroup(AstAlterOperation $operation, array $group): bool {
			$columnNames = $this->touchedColumnNames($operation);

			foreach ($group as $grouped) {
				if ($this->isPrimaryKeyOperation($operation) && $this->isPrimaryKeyOperation($grouped)) {
					return true;
				}

				if ($this->namesOverlap($columnNames, $this->touchedColumnNames($grouped))) {
					return true;
				}

				if (
					$operation instanceof AstAlterRenameColumn &&
					$grouped instanceof AstAlterSetPrimaryKey &&
					$this->namesOverlap([$operation->getOldName()], $grouped->getColumns())
				) {
					return true;
				}
			}

			return false;
		}

		/**
		 * The columns an add, drop, retype, or rename operation changes; none for any other operation.
		 * A rename changes both its old and its new name.
		 * @param AstAlterOperation $operation
		 * @return list<string>
		 */
		private function touchedColumnNames(AstAlterOperation $operation): array {
			if ($operation instanceof AstAlterAddColumn || $operation instanceof AstAlterRetypeColumn) {
				return [$operation->getColumn()->getName()];
			}

			if ($operation instanceof AstAlterDropColumn) {
				return [$operation->getColumnName()];
			}

			if ($operation instanceof AstAlterRenameColumn) {
				return [$operation->getOldName(), $operation->getNewName()];
			}

			return [];
		}

		/**
		 * Whether two lists of column names share a name, compared case-insensitively as MySQL does.
		 * @param string[] $names
		 * @param string[] $otherNames
		 * @return bool
		 */
		private function namesOverlap(array $names, array $otherNames): bool {
			foreach ($names as $name) {
				foreach ($otherNames as $otherName) {
					if (strcasecmp($name, $otherName) === 0) {
						return true;
					}
				}
			}

			return false;
		}

		/**
		 * Whether the operation sets or drops the primary key.
		 * @param AstAlterOperation $operation
		 * @return bool
		 */
		private function isPrimaryKeyOperation(AstAlterOperation $operation): bool {
			return $operation instanceof AstAlterSetPrimaryKey || $operation instanceof AstAlterDropPrimaryKey;
		}

		/**
		 * The MySQL/MariaDB ALTER TABLE clauses for one operation in a combined statement.
		 * Index sub-operations yield none; the caller compiles those.
		 * @param string $tableName
		 * @param AstAlterOperation $operation
		 * @param bool $hasPrimaryKey Whether the table has a primary key before this operation
		 * @return list<string>
		 * @throws QuelException
		 */
		private function mysqlCombinedClauses(string $tableName, AstAlterOperation $operation, bool $hasPrimaryKey): array {
			if ($operation instanceof AstAlterAddColumn) {
				$backfillValue = $operation->getBackfillValue();

				if ($backfillValue !== null) {
					return [$this->addColumnWithDefaultClause($operation->getColumn(), $backfillValue)];
				}

				return [$this->addColumnClause($operation->getColumn())];
			}

			if ($operation instanceof AstAlterDropColumn) {
				return [$this->dropColumnClause($operation)];
			}

			if ($operation instanceof AstAlterRetypeColumn) {
				return [$this->modifyColumnClause($operation->getColumn())];
			}

			if ($operation instanceof AstAlterRenameColumn) {
				return [$this->renameColumnClause($operation)];
			}

			if ($operation instanceof AstAlterDropPrimaryKey) {
				$this->assertHasPrimaryKey($tableName, $hasPrimaryKey);

				return ['DROP PRIMARY KEY'];
			}

			if ($operation instanceof AstAlterSetPrimaryKey) {
				$addClause = $this->addPrimaryKeyClause($operation);

				return $hasPrimaryKey ? ['DROP PRIMARY KEY', $addClause] : [$addClause];
			}

			return [];
		}

		/**
		 * Quote a table name
		 * @param string $tableName
		 * @return string
		 */
		private function quotedTable(string $tableName): string {
			return $this->identifierQuoter->quoteIdentifier($tableName);
		}
		
		/**
		 * `add attr = type constraints [backfill 'literal']` — a plain new
		 * column, rendered with the same per-dialect column renderer
		 * `create` uses. With no `backfill` clause, this is one statement;
		 * with one, compileAddColumnWithBackfill() takes over (see its
		 * docblock for the per-dialect statement sequence).
		 * @param string $tableName
		 * @param AstAlterAddColumn $operation
		 * @return list<string>
		 * @throws QuelException
		 */
		private function compileAddColumn(string $tableName, AstAlterAddColumn $operation): array {
			$column = $operation->getColumn();
			$dialect = $this->platform->getDatabaseType();

			if ($dialect === 'sqlite' && $column->isIdentity()) {
				throw new QuelException(
					"Cannot add identity column '{$column->getName()}' to '{$tableName}': SQLite's autoincrement idiom " .
					"(INTEGER PRIMARY KEY AUTOINCREMENT) can only be declared when a table is created, not added afterwards",
					'alter_unsupported'
				);
			}

			$backfillValue = $operation->getBackfillValue();

			if ($backfillValue !== null) {
				return $this->compileAddColumnWithBackfill($tableName, $column, $backfillValue, $dialect);
			}

			return [sprintf('ALTER TABLE %s %s', $this->quotedTable($tableName), $this->addColumnClause($column))];
		}

		/**
		 * The `ADD COLUMN` clause (SQL Server: `ADD`) for a new column.
		 * @param AstColumnDefinition $column
		 * @return string
		 */
		private function addColumnClause(AstColumnDefinition $column): string {
			$keyword = $this->platform->getDatabaseType() === 'sqlsrv' ? 'ADD' : 'ADD COLUMN';

			return $keyword . ' ' . $this->renderColumnDefinition($column);
		}

		/**
		 * `add attr = type constraints backfill 'literal'` — adds the column
		 * with a transient DEFAULT so existing rows get backfilled, then
		 * drops the default again so it isn't a second, persisted source of
		 * truth alongside @Orm\Column(default=...).
		 *
		 * MySQL/MariaDB and PostgreSQL share identical add/cleanup syntax.
		 * SQL Server's `ADD ... DEFAULT` creates a named default-constraint
		 * object that must be dropped by name (DefaultConstraintNamer).
		 * SQLite is a deliberate one-statement carve-out: no ALTER COLUMN at
		 * all, so the default is left in place after backfill — harmless,
		 * since append() never reads a column's DB-level default.
		 * @param string $tableName
		 * @param AstColumnDefinition $column
		 * @param string $backfillValue
		 * @param string $dialect
		 * @return list<string>
		 * @throws QuelException
		 */
		private function compileAddColumnWithBackfill(string $tableName, AstColumnDefinition $column, string $backfillValue, string $dialect): array {
			$table = $this->quotedTable($tableName);

			if ($this->usesNamedDefaultConstraint()) {
				$columnDef = $this->renderColumnDefinition($column);
				$quotedDefault = $this->identifierQuoter->quoteStringLiteral($backfillValue);
				$constraintName = $this->identifierQuoter->quoteIdentifier(
					DefaultConstraintNamer::nameOrThrow($tableName, $column->getName())
				);

				return [
					sprintf('ALTER TABLE %s ADD %s CONSTRAINT %s DEFAULT %s', $table, $columnDef, $constraintName, $quotedDefault),
					sprintf('ALTER TABLE %s DROP CONSTRAINT %s', $table, $constraintName),
				];
			}

			$addStatement = sprintf('ALTER TABLE %s %s', $table, $this->addColumnWithDefaultClause($column, $backfillValue));

			if ($dialect === 'sqlite') {
				return [$addStatement];
			}

			return [$addStatement, $this->dropDefaultStatement($tableName, $column->getName())];
		}

		/**
		 * The `ADD COLUMN ... DEFAULT 'literal'` clause that backfills existing rows.
		 * @param AstColumnDefinition $column
		 * @param string $backfillValue
		 * @return string
		 */
		private function addColumnWithDefaultClause(AstColumnDefinition $column, string $backfillValue): string {
			return sprintf(
				'ADD COLUMN %s DEFAULT %s',
				$this->renderColumnDefinition($column),
				$this->identifierQuoter->quoteStringLiteral($backfillValue)
			);
		}

		/**
		 * The statement that drops a backfilled column's transient default.
		 * @param string $tableName
		 * @param string $columnName
		 * @return string
		 */
		private function dropDefaultStatement(string $tableName, string $columnName): string {
			return sprintf(
				'ALTER TABLE %s ALTER COLUMN %s DROP DEFAULT',
				$this->quotedTable($tableName),
				$this->identifierQuoter->quoteIdentifier($columnName)
			);
		}

		/**
		 * `drop attr` — uniform across every dialect.
		 * @param string $tableName
		 * @param AstAlterDropColumn $operation
		 * @return string
		 */
		private function compileDropColumn(string $tableName, AstAlterDropColumn $operation): string {
			return sprintf('ALTER TABLE %s %s', $this->quotedTable($tableName), $this->dropColumnClause($operation));
		}

		/**
		 * The `DROP COLUMN` clause.
		 * @param AstAlterDropColumn $operation
		 * @return string
		 */
		private function dropColumnClause(AstAlterDropColumn $operation): string {
			return 'DROP COLUMN ' . $this->identifierQuoter->quoteIdentifier($operation->getColumnName());
		}

		/**
		 * `rename oldAttr to newAttr` — every dialect except SQL Server
		 * supports `RENAME COLUMN ... TO ...` directly; SQL Server has no
		 * such ALTER TABLE clause at all and uses `sp_rename` instead.
		 * @param string $tableName
		 * @param AstAlterRenameColumn $operation
		 * @return string
		 */
		private function compileRenameColumn(string $tableName, AstAlterRenameColumn $operation): string {
			if ($this->platform->getDatabaseType() === 'sqlsrv') {
				$target = $this->identifierQuoter->escapeStringLiteral("{$tableName}.{$operation->getOldName()}");
				$newName = $this->identifierQuoter->escapeStringLiteral($operation->getNewName());

				return "EXEC sp_rename N'{$target}', N'{$newName}', N'COLUMN'";
			}

			return sprintf('ALTER TABLE %s %s', $this->quotedTable($tableName), $this->renameColumnClause($operation));
		}

		/**
		 * The `RENAME COLUMN ... TO ...` clause (every dialect except SQL Server).
		 * @param AstAlterRenameColumn $operation
		 * @return string
		 */
		private function renameColumnClause(AstAlterRenameColumn $operation): string {
			return sprintf(
				'RENAME COLUMN %s TO %s',
				$this->identifierQuoter->quoteIdentifier($operation->getOldName()),
				$this->identifierQuoter->quoteIdentifier($operation->getNewName())
			);
		}
		
		/**
		 * `retype attr = type constraints` — replaces the column's type and
		 * constraints outright. See class docblock for the SQLite/SQL
		 * Server carve-outs.
		 * @param string $tableName
		 * @param AstAlterRetypeColumn $operation
		 * @return list<string>
		 * @throws QuelException
		 */
		private function compileRetypeColumn(string $tableName, AstAlterRetypeColumn $operation): array {
			$column = $operation->getColumn();
			$dialect = $this->platform->getDatabaseType();

			if ($dialect === 'sqlite') {
				throw new QuelException(
					"Cannot retype column '{$column->getName()}' on '{$tableName}': SQLite has no ALTER COLUMN — " .
					"changing a column's type or constraints requires rebuilding the table, which 'alter' does not attempt.",
					'alter_unsupported'
				);
			}

			return match ($dialect) {
				'pgsql' => $this->compilePostgresRetype($tableName, $column),
				'sqlsrv' => [$this->compileSqlServerRetype($tableName, $column)],
				default => [$this->compileMysqlRetype($tableName, $column)],
			};
		}

		/**
		 * MySQL/MariaDB: a single `MODIFY COLUMN` clause covers type, NOT
		 * NULL, and AUTO_INCREMENT all at once.
		 * @param string $tableName
		 * @param AstColumnDefinition $column
		 * @return string
		 */
		private function compileMysqlRetype(string $tableName, AstColumnDefinition $column): string {
			return sprintf('ALTER TABLE %s %s', $this->quotedTable($tableName), $this->modifyColumnClause($column));
		}

		/**
		 * MySQL/MariaDB's `MODIFY COLUMN` clause.
		 * @param AstColumnDefinition $column
		 * @return string
		 */
		private function modifyColumnClause(AstColumnDefinition $column): string {
			return 'MODIFY COLUMN ' . $this->renderColumnDefinition($column);
		}

		/**
		 * PostgreSQL: type, nullability, and identity are three
		 * independent `ALTER COLUMN` clauses, unlike MySQL's single
		 * `MODIFY COLUMN`. The type change always carries an explicit
		 * `USING` cast — safe even when the cast is a no-op — since a bare
		 * `TYPE` clause fails whenever Postgres can't derive an implicit
		 * cast on its own. Nullability and identity are always emitted
		 * (never conditionally), matching this op's "replaces outright"
		 * semantics: `DROP IDENTITY IF EXISTS` is a safe no-op when the
		 * column was never an identity column.
		 * @param string $tableName
		 * @param AstColumnDefinition $column
		 * @return list<string>
		 */
		private function compilePostgresRetype(string $tableName, AstColumnDefinition $column): array {
			$table = $this->quotedTable($tableName);
			$quotedColumn = $this->identifierQuoter->quoteIdentifier($column->getName());
			$type = $this->ddlTypeMapper->getTempTableColumnType($column->toColumnDefinitionArray());

			$statements = [
				sprintf('ALTER TABLE %s ALTER COLUMN %s TYPE %s USING %s::%s', $table, $quotedColumn, $type, $quotedColumn, $type),
				sprintf('ALTER TABLE %s ALTER COLUMN %s %s NOT NULL', $table, $quotedColumn, !$column->isNullable() ? 'SET' : 'DROP'),
			];
			
			if ($column->isIdentity()) {
				$statements[] = sprintf('ALTER TABLE %s ALTER COLUMN %s ADD GENERATED BY DEFAULT AS IDENTITY', $table, $quotedColumn);
			} else {
				$statements[] = sprintf('ALTER TABLE %s ALTER COLUMN %s DROP IDENTITY IF EXISTS', $table, $quotedColumn);
			}

			return $statements;
		}

		/**
		 * SQL Server: type and nullability are one `ALTER COLUMN` clause,
		 * always with an explicit trailing NULL/NOT NULL (T-SQL otherwise
		 * silently keeps the existing column's nullability instead of
		 * applying this op's "replaces outright" semantics). Adding
		 * IDENTITY isn't representable via `ALTER COLUMN` at all — the
		 * column would need to be recreated — so that combination is
		 * rejected loudly rather than silently ignored.
		 * @param string $tableName
		 * @param AstColumnDefinition $column
		 * @return string
		 * @throws QuelException
		 */
		private function compileSqlServerRetype(string $tableName, AstColumnDefinition $column): string {
			if ($column->isIdentity()) {
				throw new QuelException(
					"Cannot retype column '{$column->getName()}' on '{$tableName}' to add 'identity': SQL Server's " .
					"ALTER COLUMN cannot add IDENTITY to an existing column — the column would need to be recreated, " .
					"which 'alter' does not attempt",
					'alter_unsupported'
				);
			}

			$type = $this->ddlTypeMapper->getTempTableColumnType($column->toColumnDefinitionArray());
			$nullability = !$column->isNullable() ? 'NOT NULL' : 'NULL';

			return sprintf(
				'ALTER TABLE %s ALTER COLUMN %s %s %s',
				$this->quotedTable($tableName),
				$this->identifierQuoter->quoteIdentifier($column->getName()),
				$type,
				$nullability
			);
		}

		/**
		 * `primary key (col {, col})` — replaces the full primary key
		 * outright (see objectquel-primary-key-design.md, decision 1): an
		 * existing key is dropped first (dialect-specific form), then the
		 * new one is added. No drop is emitted when the table currently has
		 * no primary key.
		 * @param string $tableName
		 * @param AstAlterSetPrimaryKey $operation
		 * @param string[] $existingPrimaryKeyColumns
		 * @param string|null $existingPrimaryKeyConstraintName
		 * @return list<string>
		 * @throws QuelException
		 */
		private function compileSetPrimaryKey(string $tableName, AstAlterSetPrimaryKey $operation, array $existingPrimaryKeyColumns, ?string $existingPrimaryKeyConstraintName): array {
			$this->assertPrimaryKeyChangesSupported($tableName);

			$statements = $existingPrimaryKeyColumns === []
				? []
				: [$this->compileDropExistingPrimaryKey($tableName, $existingPrimaryKeyConstraintName)];

			$statements[] = sprintf('ALTER TABLE %s %s', $this->quotedTable($tableName), $this->addPrimaryKeyClause($operation));

			return $statements;
		}

		/**
		 * The `ADD PRIMARY KEY (...)` clause.
		 * @param AstAlterSetPrimaryKey $operation
		 * @return string
		 */
		private function addPrimaryKeyClause(AstAlterSetPrimaryKey $operation): string {
			return 'ADD PRIMARY KEY (' . $this->identifierQuoter->quoteIdentifierList($operation->getColumns()) . ')';
		}

		/**
		 * `drop primary key` — removes the table's primary key entirely.
		 * Pre-checked against $existingPrimaryKeyColumns (rather than left
		 * to the database, unlike most other DDL failures in this codebase)
		 * because pgsql/sqlsrv need a resolved constraint name to build
		 * valid SQL in the first place — there's no statement to emit at
		 * all when none exists, so the check is made uniform across every
		 * dialect rather than only where it's structurally required.
		 * @param string $tableName
		 * @param string[] $existingPrimaryKeyColumns
		 * @param string|null $existingPrimaryKeyConstraintName
		 * @return list<string>
		 * @throws QuelException
		 */
		private function compileDropPrimaryKey(string $tableName, array $existingPrimaryKeyColumns, ?string $existingPrimaryKeyConstraintName): array {
			$this->assertPrimaryKeyChangesSupported($tableName);
			$this->assertHasPrimaryKey($tableName, $existingPrimaryKeyColumns !== []);

			return [$this->compileDropExistingPrimaryKey($tableName, $existingPrimaryKeyConstraintName)];
		}

		/**
		 * Rejects dropping a primary key the table does not have.
		 * @param string $tableName
		 * @param bool $hasPrimaryKey
		 * @return void
		 * @throws QuelException
		 */
		private function assertHasPrimaryKey(string $tableName, bool $hasPrimaryKey): void {
			if (!$hasPrimaryKey) {
				throw new QuelException("Cannot drop primary key on '{$tableName}': table has no primary key", 'alter_error');
			}
		}

		/**
		 * Rejects primary-key changes when the target engine cannot apply them.
		 * @param string $tableName
		 * @return void
		 * @throws QuelException
		 */
		private function assertPrimaryKeyChangesSupported(string $tableName): void {
			if ($this->platform->getDatabaseType() === 'sqlite') {
				throw new QuelException(
					"Cannot change the primary key on '{$tableName}': SQLite has no ALTER TABLE support for " .
					"primary-key changes — this requires rebuilding the table, which 'alter' does not attempt " .
					"(see objectquel-alter-table-design.md, 'Multi-engine retype safety')",
					'alter_unsupported'
				);
			}
		}

		/**
		 * MySQL/MariaDB need no constraint name (`DROP PRIMARY KEY` is a
		 * fixed clause); pgsql/sqlsrv name their primary key as an
		 * ordinary named constraint and must `DROP CONSTRAINT` it, using
		 * the name the caller resolved via schema introspection.
		 * @param string $tableName
		 * @param string|null $existingPrimaryKeyConstraintName
		 * @return string
		 * @throws QuelException
		 */
		private function compileDropExistingPrimaryKey(string $tableName, ?string $existingPrimaryKeyConstraintName): string {
			if ($this->usesNativeDropClause()) {
				return sprintf('ALTER TABLE %s DROP PRIMARY KEY', $this->quotedTable($tableName));
			}

			if ($existingPrimaryKeyConstraintName === null) {
				throw new QuelException(
					"Cannot change the primary key on '{$tableName}': the table has a primary key but its constraint name could not be resolved",
					'alter_error'
				);
			}

			return sprintf(
				'ALTER TABLE %s DROP CONSTRAINT %s',
				$this->quotedTable($tableName),
				$this->identifierQuoter->quoteIdentifier($existingPrimaryKeyConstraintName)
			);
		}

		/**
		 * `add foreign key (col {, col}) references Table (col {, col})
		 * [on delete action] [on update action]` — one native `ALTER
		 * TABLE ... ADD CONSTRAINT ... FOREIGN KEY ...` statement, same as
		 * three of the four supported dialects natively support. The
		 * constraint name is always the derived one — never
		 * author-supplied.
		 * @param string $tableName
		 * @param AstAlterAddForeignKey $operation
		 * @return string
		 * @throws \LogicException If the referenced columns were never resolved
		 * @throws QuelException If foreign-key changes aren't supported on the connected engine
		 */
		private function compileAddForeignKey(string $tableName, AstAlterAddForeignKey $operation): string {
			$this->assertForeignKeyChangesSupported($tableName);

			$referencedColumns = $operation->getReferencedColumns();

			if ($referencedColumns === null) {
				throw new \LogicException(
					"Cannot compile foreign key on '{$tableName}.(" . implode(', ', $operation->getColumns()) . ")': " .
					"the referenced columns were never resolved — callers must resolve a column-less 'references Table' via " .
					"ForeignKeyReferenceResolver before compiling"
				);
			}

			$name = ForeignKeyConstraintNamer::nameForColumnsOrThrow($tableName, $operation->getColumns());
			$dialect = $this->platform->getDatabaseType();

			return sprintf(
				'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE %s ON UPDATE %s',
				$this->quotedTable($tableName),
				$this->identifierQuoter->quoteIdentifier($name),
				$this->identifierQuoter->quoteIdentifierList($operation->getColumns()),
				$this->identifierQuoter->quoteIdentifier($operation->getReferencedTable()),
				$this->identifierQuoter->quoteIdentifierList($referencedColumns),
				ForeignKeyActionNormalizer::forDialect($operation->getOnDelete(), $dialect),
				ForeignKeyActionNormalizer::forDialect($operation->getOnUpdate(), $dialect)
			);
		}

		/**
		 * `drop foreign key (col {, col})` — targets by column list,
		 * resolving to the same derived name `add foreign key` would have
		 * used for those columns. MySQL/MariaDB use the dedicated `DROP
		 * FOREIGN KEY` clause; pgsql/sqlsrv use the general-purpose `DROP
		 * CONSTRAINT` (both name their FK as an ordinary named constraint).
		 * @param string $tableName
		 * @param AstAlterDropForeignKey $operation
		 * @return string
		 * @throws QuelException If foreign-key changes aren't supported on the connected engine
		 */
		private function compileDropForeignKey(string $tableName, AstAlterDropForeignKey $operation): string {
			$this->assertForeignKeyChangesSupported($tableName);

			$quotedName = $this->identifierQuoter->quoteIdentifier(
				ForeignKeyConstraintNamer::nameForColumnsOrThrow($tableName, $operation->getColumns())
			);

			if ($this->usesNativeDropClause()) {
				return sprintf('ALTER TABLE %s DROP FOREIGN KEY %s', $this->quotedTable($tableName), $quotedName);
			}

			return sprintf('ALTER TABLE %s DROP CONSTRAINT %s', $this->quotedTable($tableName), $quotedName);
		}

		/**
		 * Whether the connected engine drops a primary or foreign key via a
		 * dedicated clause (`DROP PRIMARY KEY`/`DROP FOREIGN KEY`) rather than
		 * the general-purpose `DROP CONSTRAINT`. True only for MySQL/MariaDB.
		 * @return bool
		 */
		private function usesNativeDropClause(): bool {
			return in_array($this->platform->getDatabaseType(), ['mysql', 'mariadb'], true);
		}

		/**
		 * Whether a primary-key change must share one ALTER TABLE with the
		 * column sub-operations because the engine validates AUTO_INCREMENT
		 * columns after each statement. True only for MySQL/MariaDB.
		 * @return bool
		 */
		private function requiresSingleStatementPrimaryKeyChange(): bool {
			return in_array($this->platform->getDatabaseType(), ['mysql', 'mariadb'], true);
		}

		/**
		 * Whether adding a column with a DEFAULT creates a separate named
		 * constraint object that must be dropped by name (SQL Server only —
		 * MySQL/PostgreSQL drop it by targeting the column directly). A
		 * dialect syntax-form choice, not a capability gate — nothing is
		 * infeasible either way — so it stays a private helper rather than
		 * a PlatformCapabilitiesInterface method.
		 * @return bool
		 */
		private function usesNamedDefaultConstraint(): bool {
			return $this->platform->getDatabaseType() === 'sqlsrv';
		}

		/**
		 * SQLite's ALTER TABLE cannot add or drop a foreign key at all —
		 * FK constraints there can only be declared inline in CREATE TABLE.
		 * Same 'alter_unsupported' treatment retype/primary-key changes get.
		 * @param string $tableName
		 * @return void
		 * @throws QuelException
		 */
		private function assertForeignKeyChangesSupported(string $tableName): void {
			if (!$this->platform->supportsNamedForeignKeys()) {
				throw new QuelException(
					"Cannot change foreign keys on '{$tableName}': SQLite has no ALTER TABLE support for " .
					"adding or dropping foreign keys — they can only be declared inline in CREATE TABLE, " .
					"which 'alter' does not attempt",
					'alter_unsupported'
				);
			}
		}

		/**
		 * Renders a full column definition (type + NOT NULL + identity) via
		 * DDLTypeMapper, the same per-dialect renderer `create` uses. PK
		 * membership never folds into the NOT NULL-ness here the way
		 * QuelToSQLCreate does — `add`/`retype` never implicitly make a
		 * column part of the primary key; that's always a separate, explicit
		 * `primary key (...)` sub-operation.
		 * @param AstColumnDefinition $column
		 * @return string
		 */
		private function renderColumnDefinition(AstColumnDefinition $column): string {
			return $this->ddlTypeMapper->renderColumnDefinition(
				$this->identifierQuoter->quoteIdentifier($column->getName()),
				$column->toColumnDefinitionArray(),
				!$column->isNullable(),
				$column->isIdentity()
			);
		}
	}
