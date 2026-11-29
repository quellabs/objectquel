<?php
	
	namespace Quellabs\ObjectQuel\Execution\Executors;
	
	use Quellabs\ObjectQuel\Capabilities\PlatformCapabilitiesInterface;
	use Quellabs\ObjectQuel\DatabaseAdapter\DatabaseAdapter;
	use Quellabs\ObjectQuel\ObjectQuel\Helpers\SqlDialect\DDLTypeMapper;
	use Quellabs\ObjectQuel\ObjectQuel\Helpers\SqlDialect\SqlIdentifierQuoter;
	use Quellabs\ObjectQuel\EntityStore;
	use Quellabs\ObjectQuel\Execution\ExecutionContext;
	use Quellabs\ObjectQuel\Execution\Helpers\ConditionEvaluator;
	use Quellabs\ObjectQuel\Execution\Helpers\JsonSourceLoader;
	use Quellabs\ObjectQuel\Planner\ExecutionStageInterface;
	use Quellabs\ObjectQuel\Planner\TempTableStage;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIdentifier;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRangeJsonSource;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRetrieve;
	use Quellabs\ObjectQuel\ObjectQuel\AstInterface;
	use Quellabs\ObjectQuel\Exception\EntityResolutionException;
	use Quellabs\ObjectQuel\Exception\QuelException;
	
	/**
	 * Executes a TempTableStage by:
	 *   1. Running the inner query through the full QueryExecutor pipeline (which
	 *      handles JSON and database stages correctly via the existing flow).
	 *   2. Inspecting the first result row to infer a column schema, or falling back
	 *      to the inner query's projection list when the result is empty.
	 *   3. Creating a session-scoped temporary table with that schema, using DDL
	 *      appropriate to the connected engine (see DDLTypeMapper).
	 *   4. Inserting all result rows in batches.
	 *   5. Mutating the AstRangeDatabase via setTableName() with the resolved
	 *      physical table name, so QuelToSQLRetrieve will reference the temp table as a
	 *      plain table.
	 *   6. Registering the temp table name for cleanup after the outer query completes.
	 *
	 * Cleanup must be called explicitly by the orchestrating code (PlanExecutor)
	 * in a finally block after the outer stage has finished.
	 *
	 * Empty inner results:
	 *   The correct behaviour depends on the join type of the range:
	 *   - INNER JOIN (isRequired() === true): an empty source means the outer query
	 *     will produce no rows regardless. We skip table creation and return early,
	 *     and PlanExecutor returns an empty result set.
	 *   - LEFT JOIN (isRequired() === false): the outer query must still run and return
	 *     its rows with NULLs for this range's columns. We create an empty temp table
	 *     using column names derived from the inner query's projection list (AstAlias
	 *     nodes), since there are no result rows to infer the schema from.
	 *
	 * Column type inference:
	 *   Each column's SQL type is resolved from the source entity's declared @Column
	 *   type via EntityStore metadata, when the projected value is a plain entity
	 *   property reference. A JSON-source field has no declared type, so it is typed
	 *   from its non-null result values, or from its values in the whole source when
	 *   the result has none. Everything else (function calls, computed expressions,
	 *   literals), and a JSON field with no values anywhere or mixed kinds, falls back
	 *   to VARCHAR(255).
	 *
	 * Batch size:
	 *   Rows are inserted in batches of INSERT_BATCH_SIZE to avoid hitting
	 *   per-statement/packet size limits (e.g. MySQL's max_allowed_packet) on
	 *   very large result sets.
	 */
	class TempTableExecutor implements StageExecutorInterface {
		
		/**
		 * Number of rows to insert per batch
		 */
		private const int INSERT_BATCH_SIZE = 500;
		
		/**
		 * Database connection used to create, populate, and drop temp tables
		 * @var DatabaseAdapter
		 */
		private DatabaseAdapter $connection;

		/**
		 * Entity metadata source used to resolve declared column types for the
		 * temp table schema.
		 * @var EntityStore
		 */
		private EntityStore $entityStore;

		/**
		 * Renders temp table DDL (CREATE/DROP keywords, physical name, column
		 * types) correctly for whichever engine is connected.
		 * @var DDLTypeMapper
		 */
		private DDLTypeMapper $ddlTypeMapper;

		/**
		 * Quotes table/column identifiers correctly for whichever engine is connected.
		 * @var SqlIdentifierQuoter
		 */
		private SqlIdentifierQuoter $identifierQuoter;

		/**
		 * Reads JSON sources when a JSON field has no values in the subquery result.
		 * @var JsonSourceLoader
		 */
		private JsonSourceLoader $jsonSourceLoader;

		/**
		 * Names of temporary tables created during this execution, registered for cleanup.
		 * These are physical names (see DDLTypeMapper::getTempTableName()),
		 * not the logical range table name.
		 * @var string[]
		 */
		private array $createdTables = [];

		/**
		 * TempTableExecutor constructor
		 * @param DatabaseAdapter $connection
		 * @param EntityStore $entityStore
		 * @param PlatformCapabilitiesInterface $platform
		 */
		public function __construct(DatabaseAdapter $connection, EntityStore $entityStore, PlatformCapabilitiesInterface $platform) {
			$this->connection = $connection;
			$this->entityStore = $entityStore;
			$this->ddlTypeMapper = new DDLTypeMapper($platform);
			$this->identifierQuoter = new SqlIdentifierQuoter($platform);
			$this->jsonSourceLoader = new JsonSourceLoader();
		}
		
		/**
		 * Execute a TempTableStage: run the inner query through the context's
		 * stage runner, materialise the results into a temp table, then mutate
		 * the stage's AstRangeDatabase so downstream SQL generation treats it
		 * as an ordinary table reference. $stage is narrowed to TempTableStage
		 * via assert() — PlanExecutor only ever dispatches one here.
		 * @param ExecutionStageInterface $stage The stage to materialise
		 * @param ExecutionContext $context Bound query parameters and the stage runner
		 * @return list<array<string, mixed>> Always empty — see class docblock
		 * @throws QuelException On execution or DDL failure
		 */
		public function execute(ExecutionStageInterface $stage, ExecutionContext $context): array {
			assert($stage instanceof TempTableStage);

			$runner = $context->getStageRunnerOrFail();
			$range = $stage->getRange();
			$innerQuery = $stage->getQuery();

			// Resolve the physical table name for the connected engine (SQL Server
			// prefixes with '#'; every other engine uses the logical name as-is)
			// and store it back on the range so downstream SQL generation
			// (QuelToSQLRetrieve) references the same physical table this method creates.
			$tableName = $this->ddlTypeMapper->getTempTableName($range->getTableName());
			$range->setTableName($tableName);
			
			// Execute the inner query through the full pipeline.
			// This handles JSON stages, sub-decomposition, etc. transparently.
			$rows = $runner($stage->getInnerPlan());
			
			// INNER JOIN: an empty source means the outer query can produce no rows.
			// Skip table creation entirely — PlanExecutor will produce an empty result set.
			if (empty($rows) && $range->isRequired()) {
				return [];
			}
			
			// Infer column schema from result rows when available, or fall back to the
			// projection list for LEFT JOINs where the inner query returned no rows.
			if (empty($rows)) {
				$columns = $this->extractColumnNamesFromQuery($innerQuery);
			} else {
				$columns = array_map(fn($key) => (string)$key, array_keys($rows[0]));
			}
			
			// Resolve each column's SQL type so joins against typed columns don't run
			// through implicit VARCHAR conversion (see class docblock).
			$columnTypes = $this->resolveColumnTypes($innerQuery, $rows);

			// Create the temporary table and populate it
			$this->createTable($tableName, $columns, $columnTypes);
			
			if (!empty($rows)) {
				$this->insertRows($tableName, $columns, $rows);
			}
			
			// Register the table name so cleanup() can DROP it later
			$this->createdTables[] = $tableName;

			return [];
		}
		
		/**
		 * Drop all temporary tables created during this execution.
		 * Must be called in a finally block after the outer query completes,
		 * whether execution succeeded or failed.
		 * Errors during cleanup are silently swallowed to avoid masking the real result:
		 * every supported engine drops session-scoped temporary tables automatically
		 * when the connection closes anyway.
		 */
		public function cleanup(): void {
			foreach ($this->createdTables as $tableName) {
				try {
					$quotedName = $this->identifierQuoter->quoteIdentifier($tableName);
					$this->connection->execute("{$this->ddlTypeMapper->getDropTempTableKeyword()} {$quotedName}");
				} catch (\Throwable) {
					// Silently ignore cleanup failures — see docblock above
				}
			}
			
			$this->createdTables = [];
		}

		/**
		 * Extracts column names from the inner query's projection list.
		 * Used when the inner query returns no rows and the schema cannot be inferred
		 * from result data. Each value in the projection list is an AstAlias node
		 * whose getName() returns the output column name.
		 * @param AstRetrieve $query
		 * @return string[]
		 */
		private function extractColumnNamesFromQuery(AstRetrieve $query): array {
			$columns = [];
			
			foreach ($query->getValues() as $value) {
				$columns[] = $value->getName();
			}
			
			return $columns;
		}

		/**
		 * Resolves the SQL column type per projection: the declared entity type, or for a JSON-source field the type of its values.
		 * Columns resolved by neither are left out, so createTable() applies its fallback.
		 * @param AstRetrieve $query
		 * @param list<array<string, mixed>> $rows
		 * @return array<string, string> Column name => SQL type
		 */
		private function resolveColumnTypes(AstRetrieve $query, array $rows): array {
			$types = [];
			$loadedSources = [];

			foreach ($query->getValues() as $value) {
				$expression = $value->getExpression();

				if ($expression instanceof AstIdentifier && $this->isJsonSourceField($expression)) {
					$type = $this->resolveJsonFieldType($expression, array_column($rows, $value->getName()), $loadedSources);
				} else {
					$type = $this->resolveColumnType($expression);
				}

				if ($type !== null) {
					$types[$value->getName()] = $type;
				}
			}

			return $types;
		}

		/**
		 * Returns true when the expression is a field of a JSON-source range, which has no declared type.
		 * @param AstIdentifier $identifier
		 * @return bool
		 */
		private function isJsonSourceField(AstIdentifier $identifier): bool {
			return $identifier->getSourceRange() instanceof AstRangeJsonSource;
		}

		/**
		 * Types a JSON-source field by its values in the result, or by its values in the whole source when the result has none.
		 * The source fallback keeps an empty or all-null column comparable with typed columns.
		 * @param AstIdentifier $field
		 * @param list<mixed> $resultValues The field's values in the subquery result
		 * @param array<string, list<array<string, mixed>>> $loadedSources Source rows by range name, filled on first use
		 * @return string|null
		 * @throws QuelException
		 */
		private function resolveJsonFieldType(AstIdentifier $field, array $resultValues, array &$loadedSources): ?string {
			$nonNullValues = array_filter($resultValues, fn(mixed $value): bool => $value !== null);

			if (!empty($nonNullValues)) {
				return $this->inferColumnTypeFromValues($nonNullValues);
			}

			$range = $field->getSourceRange();
			assert($range instanceof AstRangeJsonSource);

			$loadedSources[$range->getName()] ??= $this->jsonSourceLoader->load($range);
			$contents = $loadedSources[$range->getName()];
			$sourceValues = [];

			foreach ($contents as $row) {
				$sourceValues[] = ConditionEvaluator::evaluate($field, $contents, $row, []);
			}

			return $this->inferColumnTypeFromValues($sourceValues);
		}

		/**
		 * Resolves the declared SQL type of a projected plain entity property reference (e.g. `p.price`).
		 * @param AstInterface $expression
		 * @return string|null The SQL type, or null when the expression has no declared column behind it
		 */
		private function resolveColumnType(AstInterface $expression): ?string {
			try {
				// Function calls, computed expressions, and literals have no
				// entity property behind them to look up a declared type for.
				if (!$expression instanceof AstIdentifier) {
					throw new \UnexpectedValueException();
				}

				// No entity range behind this identifier (e.g. a subquery column).
				$entityName = $expression->getEntityName();
				
				if ($entityName === null) {
					throw new \UnexpectedValueException();
				}

				// getMetadata() throws EntityResolutionException if $entityName
				// isn't a real, mapped entity.
				$metadata = $this->entityStore->getMetadata($entityName);
				$columnName = $metadata->getColumnName($expression->getPropertyName());
				$columnDefinition = $columnName !== null ? ($metadata->columnDefinitions[$columnName] ?? null) : null;

				// Property has no backing column (e.g. a virtual/computed property).
				if ($columnDefinition === null) {
					throw new \UnexpectedValueException();
				}

				return $this->ddlTypeMapper->getTempTableColumnType($columnDefinition);
			} catch (EntityResolutionException | \UnexpectedValueException) {
				// Any of the above "can't resolve a real declared type" cases
				return null;
			}
		}

		/**
		 * Derives a column's SQL type from the PHP types of its non-null values.
		 * @param array<mixed> $values
		 * @return string|null The SQL type, or null when there are no values or their kinds don't share a type
		 */
		private function inferColumnTypeFromValues(array $values): ?string {
			$kinds = [];

			foreach ($values as $value) {
				if ($value !== null) {
					$kinds[get_debug_type($value)] = true;
				}
			}

			$kinds = array_keys($kinds);
			sort($kinds);

			return match ($kinds) {
				['int']          => $this->ddlTypeMapper->getTempTableColumnType($this->abstractColumnDefinition('biginteger')),
				['float'],
				['float', 'int'] => $this->ddlTypeMapper->getTempTableDoubleType(),
				['bool']         => $this->ddlTypeMapper->getTempTableColumnType($this->abstractColumnDefinition('boolean')),
				['string']       => $this->ddlTypeMapper->getTempTableColumnType($this->abstractColumnDefinition('text')),
				default          => null
			};
		}

		/**
		 * Builds a column definition for an abstract type with no limit, precision or other properties.
		 * @param string $type Abstract TypeMapper type
		 * @return array{type: string, limit: null, unsigned: false, precision: null, scale: null, values: null}
		 */
		private function abstractColumnDefinition(string $type): array {
			return [
				'type'      => $type,
				'limit'     => null,
				'unsigned'  => false,
				'precision' => null,
				'scale'     => null,
				'values'    => null
			];
		}

		/**
		 * Creates a temporary table with the given name and columns.
		 * Each column uses the SQL type resolved by resolveColumnTypes(), falling
		 * back to VARCHAR(255) for columns that couldn't be resolved.
		 * @param string $tableName
		 * @param string[] $columns
		 * @param array<string, string> $columnTypes Column name => SQL type
		 * @throws QuelException
		 */
		private function createTable(string $tableName, array $columns, array $columnTypes): void {
			$columnDefs = array_map(
				fn(string $col) => $this->identifierQuoter->quoteIdentifier($col) . ' ' . ($columnTypes[$col] ?? 'VARCHAR(255)') . " NULL",
				$columns
			);

			$sql = sprintf(
				"%s %s (%s)",
				$this->ddlTypeMapper->getTemporaryCreateTableKeyword(),
				$this->identifierQuoter->quoteIdentifier($tableName),
				implode(', ', $columnDefs)
			);
			
			try {
				$this->connection->execute($sql);
			} catch (\Throwable $e) {
				throw new QuelException(
					"Failed to create temporary table '{$tableName}': {$e->getMessage()}",
					'table_creation_error',
					0,
					$e
				);
			}
		}
		
		/**
		 * Inserts rows into the temporary table in batches.
		 * Batching avoids hitting per-statement/packet size limits (e.g. MySQL's
		 * max_allowed_packet) on large result sets.
		 * @param string $tableName
		 * @param string[] $columns
		 * @param list<array<string, mixed>> $rows
		 * @throws QuelException
		 */
		private function insertRows(string $tableName, array $columns, array $rows): void {
			$columnList = implode(', ', array_map(fn($c) => $this->identifierQuoter->quoteIdentifier($c), $columns));
			$quotedTableName = $this->identifierQuoter->quoteIdentifier($tableName);
			$placeholderRow = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';

			foreach (array_chunk($rows, self::INSERT_BATCH_SIZE) as $batch) {
				$placeholders = implode(', ', array_fill(0, count($batch), $placeholderRow));
				$sql = "INSERT INTO {$quotedTableName} ({$columnList}) VALUES {$placeholders}";
				
				// Flatten the batch of rows into a single parameter array.
				// Missing keys are treated as null; objects are cast to string defensively.
				$params = [];
				
				foreach ($batch as $row) {
					foreach ($columns as $col) {
						$params[] = $row[$col] ?? null;
					}
				}
				
				try {
					$this->connection->execute($sql, $params);
				} catch (\Throwable $e) {
					throw new QuelException(
						"Failed to insert rows into temporary table '{$tableName}': {$e->getMessage()}",
						'table_population_error',
						0,
						$e
					);
				}
			}
		}
	}