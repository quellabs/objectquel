<?php

	namespace Quellabs\ObjectQuel\Execution\Executors;

	use Quellabs\ObjectQuel\Capabilities\PlatformCapabilitiesInterface;
	use Quellabs\ObjectQuel\DatabaseAdapter\DatabaseAdapter;
	use Quellabs\ObjectQuel\Exception\QuelException;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterAddForeignKey;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterAddIndex;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterDropColumn;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterDropForeignKey;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterDropIndex;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterDropPrimaryKey;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterOperation;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterRenameColumn;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterRetypeColumn;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterSetPrimaryKey;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAlterTable;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstCreateIndex;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstDestroyIndex;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstStatement;
	use Quellabs\ObjectQuel\Execution\ExecutionContext;
	use Quellabs\ObjectQuel\ObjectQuel\QuelToSQL\QuelToSQLAlter;

	/**
	 * Executes an AstAlterTable statement: compiles it via QuelToSQLAlter
	 * (column/primary-key sub-operations) plus CreateIndexExecutor/
	 * DestroyIndexExecutor (index sub-operations, reused as sugar rather
	 * than reimplemented — see objectquel-index-clause-design.md, "Sugar,
	 * not reimplementation") and runs the resulting DDL statements directly
	 * against the connection, in order, stopping at the first failure.
	 * Mirrors CreateTableExecutor/CreateIndexExecutor/DestroyIndexExecutor.
	 *
	 * Bypasses the `retrieve` pipeline entirely — none of it applies to a DDL
	 * statement with no rows to return.
	 *
	 * Regardless of their declared order, sub-operations run in five phases:
	 *
	 * 1. `drop foreign key`, so neither the index a foreign key relies on
	 *    nor its column is still needed by it later on;
	 * 2. `drop index` of an index covering a column the statement drops or
	 *    retypes: MySQL removes such an index along with its last column,
	 *    and SQLite and SQL Server refuse to drop or retype a column an
	 *    index still covers;
	 * 3. column and primary-key sub-operations, in declared order (on
	 *    MySQL/MariaDB, a primary-key change shares one statement with the
	 *    adjacent column operations; see QuelToSQLAlter::compileMysqlPrimaryKeyChange());
	 * 4. every other `add index` and `drop index`, in declared order, so an
	 *    index on a column added in phase 3 has something to index (see
	 *    objectquel-index-clause-design.md, decision 3), and an index can be
	 *    added before the one it replaces is dropped: MySQL refuses to drop
	 *    an index a foreign key still needs. On mysql/mariadb an index dropped
	 *    and added again under the same name is one statement, for the same
	 *    reason;
	 * 5. `add foreign key`, so it can reference a column added in phase 3
	 *    and use an index added in phase 4.
	 *
	 * A `primary key (...)`/`drop primary key` sub-operation needs one
	 * piece of schema information QuelToSQLAlter has no connection to look
	 * up itself — the table's current primary-key columns, and (pgsql/
	 * sqlsrv only) its constraint name — resolved here, via the
	 * connection, before compiling. Mirrors CreateIndexExecutor's fulltext
	 * prerequisite resolution.
	 *
	 * Where the platform supports transactional DDL
	 * (PlatformCapabilitiesInterface::supportsTransactionalDDL() —
	 * PostgreSQL, SQLite, SQL Server), the whole statement sequence wraps
	 * in one transaction. Where it doesn't (MySQL/MariaDB — DDL
	 * auto-commits per statement), the sequence runs best-effort,
	 * statement by statement — a failure partway through leaves earlier
	 * statements applied, same as a hand-written migration issuing several
	 * separate `$this->execute()` calls already would (see
	 * objectquel-index-clause-design.md, decision 4).
	 */
	class AlterTableExecutor implements DdlStatementExecutorInterface {

		private DatabaseAdapter $connection;

		private QuelToSQLAlter $compiler;

		private PlatformCapabilitiesInterface $platform;

		private CreateIndexExecutor $createIndexExecutor;

		private DestroyIndexExecutor $destroyIndexExecutor;

		private DdlRunner $ddlRunner;

		/**
		 * AlterTableExecutor constructor
		 * @param DatabaseAdapter $connection
		 * @param PlatformCapabilitiesInterface $platform
		 */
		public function __construct(DatabaseAdapter $connection, PlatformCapabilitiesInterface $platform) {
			$this->connection = $connection;
			$this->platform = $platform;
			$this->compiler = new QuelToSQLAlter($platform);
			$this->createIndexExecutor = new CreateIndexExecutor($connection, $platform);
			$this->destroyIndexExecutor = new DestroyIndexExecutor($connection, $platform);
			$this->ddlRunner = new DdlRunner($connection);
		}

		/**
		 * Compile and execute an `alter Name (op {, op})` statement.
		 * @param AstStatement $statement
		 * @param ExecutionContext $context
		 * @return void
		 * @throws QuelException On DDL failure, or if a sub-operation isn't
		 *                       representable on the connected engine
		 * @throws \Throwable
		 */
		public function execute(AstStatement $statement, ExecutionContext $context): void {
			assert($statement instanceof AstAlterTable);

			$this->assertNoLiveBinding($statement);

			$this->ddlRunner->runTransactionally(
				$this->compileSql($statement),
				$this->platform,
				"Failed to alter table '{$statement->getTableName()}'",
				'table_alteration_error'
			);
		}

		/**
		 * Refuses a column-shape change (drop/rename/retype, or a primary-key change — SQL
		 * Server's UPDATE bindings pair deleted/inserted on the mapped key) while a live
		 * binding still exists on the table: it depends on the table's current columns, and
		 * ObjectQuel never silently rebuilds a binding behind a schema change (see
		 * "Binding dependency discovery" in objectquel-equel-triggers-design.md). Adding a
		 * column, or an index/foreign-key sub-operation, doesn't affect an existing binding's
		 * generated DDL or its routine's already-deployed signature, so neither is checked here.
		 * @param AstAlterTable $statement The statement about to run
		 * @return void
		 * @throws QuelException When a live binding blocks a signature-relevant sub-operation
		 */
		private function assertNoLiveBinding(AstAlterTable $statement): void {
			if (!$this->containsSignatureRelevantOperation($statement->getOperations())) {
				return;
			}

			$bindings = $this->connection->findBindingTriggersOnTable($statement->getTableName());

			if ($bindings !== []) {
				$names = implode("', '", $bindings);
				throw new QuelException(
					"Can't alter '{$statement->getTableName()}': binding trigger(s) '{$names}' depend on its mapped columns. " .
					"Unbind them first ('destroy trigger ...'), then redefine and rebind as needed.",
					'table_alteration_error'
				);
			}
		}

		/**
		 * @param AstAlterOperation[] $operations
		 * @return bool True when any sub-operation can change an existing binding's generated
		 *         column references or its routine's already-deployed native signature
		 */
		private function containsSignatureRelevantOperation(array $operations): bool {
			foreach ($operations as $operation) {
				if (
					$operation instanceof AstAlterDropColumn ||
					$operation instanceof AstAlterRenameColumn ||
					$operation instanceof AstAlterRetypeColumn ||
					$operation instanceof AstAlterSetPrimaryKey ||
					$operation instanceof AstAlterDropPrimaryKey
				) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Compiles an `alter Name (op {, op})` statement to SQL, used by
		 * execute() before running it. Still performs the primary-key
		 * prerequisite lookup (schema introspection — read-only) since that
		 * determines the SQL itself, and delegates index sub-operations to
		 * CreateIndexExecutor/DestroyIndexExecutor's own compileSql(),
		 * which does the same for their own prerequisites (sqlsrv/sqlite
		 * fulltext). Foreign-key reference resolution is skipped on engines
		 * with no named-foreign-key support (SQLite): QuelToSQLAlter rejects
		 * `add foreign key` there regardless of the referenced column, so
		 * resolving it first would be a wasted round trip that can also mask
		 * the real error.
		 * @param AstAlterTable $statement
		 * @return list<string>
		 * @throws QuelException If a sub-operation isn't representable on
		 *         the connected engine
		 */
		public function compileSql(AstAlterTable $statement): array {
			if ($this->needsPrimaryKeyState($statement)) {
				$primaryKeyState = $this->resolvePrimaryKeyState($statement->getTableName());
			} else {
				$primaryKeyState = new AlterTablePrimaryKeyState([], null);
			}
			
			if ($this->platform->supportsNamedForeignKeys()) {
				$operations = $this->resolveForeignKeyOperations($statement->getOperations());
			} else {
				$operations = $statement->getOperations();
			}

			$tableName = $statement->getTableName();
			$dropForeignKeys = array_values(array_filter($operations, static fn (AstAlterOperation $operation): bool => $operation instanceof AstAlterDropForeignKey));
			$addForeignKeys = array_values(array_filter($operations, static fn (AstAlterOperation $operation): bool => $operation instanceof AstAlterAddForeignKey));
			$otherOperations = array_values(array_filter($operations, static fn (AstAlterOperation $operation): bool => !$operation instanceof AstAlterDropForeignKey && !$operation instanceof AstAlterAddForeignKey));
			$earlyDrops = $this->dropsOfIndexesOnChangedColumns($statement);

			return array_merge(
				$this->compiler->convertToSQL(new AstAlterTable($tableName, $dropForeignKeys)),
				$this->compileEarlyIndexDropsSql($statement, $earlyDrops),
				$this->compiler->convertToSQL(new AstAlterTable($tableName, $otherOperations), $primaryKeyState->getColumns(), $primaryKeyState->getConstraintName()),
				$this->compileIndexOperationsSql($statement, $earlyDrops),
				$this->compiler->convertToSQL(new AstAlterTable($tableName, $addForeignKeys))
			);
		}

		/**
		 * The `drop index` sub-operations whose index covers a column this
		 * statement drops or retypes: these have to run before the column
		 * change. Only then is the schema read, to learn each index's columns.
		 * @param AstAlterTable $statement
		 * @return list<string> Names of the indexes to drop first
		 */
		private function dropsOfIndexesOnChangedColumns(AstAlterTable $statement): array {
			$changedColumns = [];
			$droppedIndexes = [];

			foreach ($statement->getOperations() as $operation) {
				if ($operation instanceof AstAlterDropColumn) {
					$changedColumns[] = $operation->getColumnName();
				} elseif ($operation instanceof AstAlterRetypeColumn) {
					$changedColumns[] = $operation->getColumn()->getName();
				} elseif ($operation instanceof AstAlterDropIndex) {
					$droppedIndexes[] = $operation->getIndexName();
				}
			}

			if ($changedColumns === [] || $droppedIndexes === []) {
				return [];
			}

			$indexes = $this->connection->getIndexes($statement->getTableName());
			$earlyDrops = [];

			foreach ($droppedIndexes as $indexName) {
				if (array_intersect($indexes[$indexName]['columns'] ?? [], $changedColumns) !== []) {
					$earlyDrops[] = $indexName;
				}
			}

			return $earlyDrops;
		}

		/**
		 * Compiles the `drop index` sub-operations listed in $earlyDrops, in
		 * declared order, delegating to DestroyIndexExecutor's own compileSql().
		 * @param AstAlterTable $statement
		 * @param list<string> $earlyDrops Names of the indexes dropped before the column changes
		 * @return list<string>
		 * @throws QuelException If a sub-operation isn't representable on
		 *         the connected engine
		 */
		private function compileEarlyIndexDropsSql(AstAlterTable $statement, array $earlyDrops): array {
			$statements = [];

			foreach ($statement->getOperations() as $operation) {
				if ($operation instanceof AstAlterDropIndex && in_array($operation->getIndexName(), $earlyDrops, true)) {
					$statements[] = $this->destroyIndexExecutor->compileSql(new AstDestroyIndex($operation->getIndexName(), $statement->getTableName()));
				}
			}

			return array_merge([], ...$statements);
		}

		/**
		 * Compiles every other `add index` and `drop index` sub-operation, in
		 * declared order, delegating to CreateIndexExecutor/
		 * DestroyIndexExecutor's own compileSql(). On mysql/mariadb an index
		 * dropped and added again under the same name becomes one statement
		 * at the drop's place, so a foreign key relying on it always keeps an
		 * index; MySQL refuses to drop an index a foreign key still needs.
		 * @param AstAlterTable $statement
		 * @param list<string> $earlyDrops Names of the indexes already dropped before the column changes
		 * @return list<string>
		 * @throws QuelException If a sub-operation isn't representable on
		 *         the connected engine
		 */
		private function compileIndexOperationsSql(AstAlterTable $statement, array $earlyDrops): array {
			$tableName = $statement->getTableName();
			$redefinitions = $this->mysqlIndexRedefinitions($statement, $earlyDrops);
			$statements = [];

			foreach ($statement->getOperations() as $operation) {
				if ($operation instanceof AstAlterDropIndex) {
					$indexName = $operation->getIndexName();

					if (isset($redefinitions[$indexName])) {
						$statements[] = [$this->createIndexExecutor->compileMysqlRedefinitionSql(AstCreateIndex::fromEntry($tableName, $redefinitions[$indexName]))];
					} elseif (!in_array($indexName, $earlyDrops, true)) {
						$statements[] = $this->destroyIndexExecutor->compileSql(new AstDestroyIndex($indexName, $tableName));
					}
				} elseif ($operation instanceof AstAlterAddIndex && !isset($redefinitions[$operation->getIndexName()])) {
					$statements[] = $this->createIndexExecutor->compileSql(AstCreateIndex::fromEntry($tableName, $operation));
				}
			}

			return array_merge([], ...$statements);
		}

		/**
		 * On mysql/mariadb, the `add index` sub-operations that re-create an
		 * index this statement drops earlier on, by index name. Elsewhere a
		 * foreign key needs no index of its own, so there is nothing to combine.
		 * @param AstAlterTable $statement
		 * @param list<string> $earlyDrops Names of the indexes dropped before the column changes; never combined
		 * @return array<string, AstAlterAddIndex>
		 */
		private function mysqlIndexRedefinitions(AstAlterTable $statement, array $earlyDrops): array {
			if (!in_array($this->platform->getDatabaseType(), ['mysql', 'mariadb'], true)) {
				return [];
			}

			$dropped = [];
			$redefinitions = [];

			foreach ($statement->getOperations() as $operation) {
				if ($operation instanceof AstAlterDropIndex && !in_array($operation->getIndexName(), $earlyDrops, true)) {
					$dropped[$operation->getIndexName()] = true;
				} elseif ($operation instanceof AstAlterAddIndex && isset($dropped[$operation->getIndexName()])) {
					$redefinitions[$operation->getIndexName()] = $operation;
				}
			}

			return $redefinitions;
		}

		/**
		 * Defaults a column-less `references Table` to the target's primary
		 * key. Only called where the platform supports named foreign keys —
		 * the caller checks.
		 * @param AstAlterOperation[] $operations
		 * @return AstAlterOperation[]
		 * @throws QuelException
		 */
		private function resolveForeignKeyOperations(array $operations): array {
			$resolved = [];

			foreach ($operations as $operation) {
				if ($operation instanceof AstAlterAddForeignKey && $operation->getReferencedColumns() === null) {
					$referencedColumns = ForeignKeyReferenceResolver::resolveReferencedColumns(
						$this->connection,
						$operation->getReferencedTable(),
						count($operation->getColumns())
					);
					$operation = $operation->withReferencedColumns($referencedColumns);
				}

				$resolved[] = $operation;
			}

			return $resolved;
		}

		/**
		 * Whether $statement contains a `primary key (...)`/`drop primary key`
		 * sub-operation, which needs resolvePrimaryKeyState()'s schema lookup.
		 * @param AstAlterTable $statement
		 * @return bool
		 */
		private function needsPrimaryKeyState(AstAlterTable $statement): bool {
			foreach ($statement->getOperations() as $operation) {
				if ($operation instanceof AstAlterSetPrimaryKey || $operation instanceof AstAlterDropPrimaryKey) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Resolves the table's current primary-key columns and, on
		 * pgsql/sqlsrv, the constraint name needed to `DROP CONSTRAINT` it.
		 * MySQL/MariaDB never need a name (`DROP PRIMARY KEY` is a fixed
		 * clause) and SQLite rejects primary-key changes outright in
		 * QuelToSQLAlter before this name is ever used, so it's left null
		 * for both.
		 * @param string $tableName
		 * @return AlterTablePrimaryKeyState
		 */
		private function resolvePrimaryKeyState(string $tableName): AlterTablePrimaryKeyState {
			$columns = $this->connection->getPrimaryKeyColumns($tableName);

			if (!in_array($this->platform->getDatabaseType(), ['pgsql', 'sqlsrv'], true)) {
				return new AlterTablePrimaryKeyState($columns, null);
			}
			if ($this->platform->getDatabaseType() === 'pgsql') {
				$statement = $this->connection->execute(
					"SELECT c.conname FROM pg_constraint c JOIN pg_class t ON t.oid = c.conrelid JOIN pg_namespace n ON n.oid = t.relnamespace WHERE n.nspname = current_schema() AND t.relname = :tableName AND c.contype = 'p'",
					['tableName' => $tableName]
				);
				$row = $statement?->fetch('assoc');
				$name = is_array($row) && isset($row['conname']) && is_string($row['conname'])
					? $row['conname']
					: null;
				return new AlterTablePrimaryKeyState($columns, $name);
			}

			$constraintName = null;

			foreach ($this->connection->getIndexes($tableName) as $indexName => $index) {
				if ($index['type'] === 'primary') {
					$constraintName = $indexName;
					break;
				}
			}

			return new AlterTablePrimaryKeyState($columns, $constraintName);
		}
	}
