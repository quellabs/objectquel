<?php
	
	namespace Quellabs\ObjectQuel\ObjectQuel\QuelToSQL;
	
	use Quellabs\ObjectQuel\EntityStore;
	use Quellabs\ObjectQuel\ObjectQuel\AstInterface;
	use Quellabs\ObjectQuel\ObjectQuel\Helpers\PrimaryKeyInfo;
	use Quellabs\ObjectQuel\Exception\EntityResolutionException;
	use Quellabs\ObjectQuel\Exception\QuelException;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIdentifier;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRangeDatabase;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRangeDatabaseMaterialized;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRangeDatabaseSubquery;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRangeDatabaseTempTable;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRetrieve;
	use Quellabs\ObjectQuel\ObjectQuel\Helpers\EntityRangeTableNameResolver;
	use Quellabs\ObjectQuel\Execution\Visitors\BuildSqlFromAst;
	use Quellabs\ObjectQuel\Execution\Visitors\DetectPrimaryKeyInClause;
	use Quellabs\ObjectQuel\Execution\Visitors\DetectPrimaryKeyInClauseException;
	use Quellabs\ObjectQuel\Capabilities\PlatformCapabilitiesInterface;
	use Quellabs\ObjectQuel\Capabilities\NullPlatformCapabilities;
	use Quellabs\ObjectQuel\ObjectQuel\Helpers\SqlDialect\SqlIdentifierQuoter;

	/**
	 * Compiles an AstRetrieve statement to dialect-correct SELECT SQL.
	 * Sibling to QuelToSQLAppend/QuelToSQLReplace/QuelToSQLDelete/
	 * QuelToSQLCreate, but the oldest and most involved of them: retrieve's
	 * JOIN/subquery/aggregate/sort machinery is why QueryNormalizer/
	 * SemanticAnalyzer/QueryOptimizer exist at all.
	 *
	 * Recursive by design: subquery/materialized ranges are compiled by
	 * calling convertToSQL() again on their nested AstRetrieve and inlining
	 * the result as a derived table, which is why $parameters is bound once
	 * in the constructor and reused across the recursive call tree, rather
	 * than threaded per-call like the write-verb compilers do.
	 */
	class QuelToSQLRetrieve {

		private EntityStore $entityStore;
		private PlatformCapabilitiesInterface $platform;

		/** @var string|null Schema that qualifies routine names, or null for none */
		private ?string $routineSchema;

		/**
		 * Quotes identifiers/aliases for whichever engine $platform describes.
		 * @var SqlIdentifierQuoter
		 */
		private SqlIdentifierQuoter $identifierQuoter;

		/** @var array<string, mixed> */
		private array $parameters;

		/**
		 * QuelToSQLRetrieve constructor
		 * @param EntityStore $entityStore
		 * @param array<string, mixed> $parameters
		 * @param PlatformCapabilitiesInterface $platform Database engine capability descriptor
		 * @param string|null $routineSchema Schema that qualifies routine names, or null for none
		 */
		public function __construct(
			EntityStore $entityStore,
			array &$parameters,
			PlatformCapabilitiesInterface $platform = new NullPlatformCapabilities(),
			?string $routineSchema = null
		) {
			$this->entityStore = $entityStore;
			$this->parameters = &$parameters;
			$this->platform = $platform;
			$this->routineSchema = $routineSchema;
			$this->identifierQuoter = new SqlIdentifierQuoter($platform);
		}
		
		/**
		 * Convert a retrieve statement to SQL
		 * @param AstRetrieve $retrieve
		 * @param string|null $outerRangeName
		 * @return string
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		public function convertToSQL(AstRetrieve $retrieve, ?string $outerRangeName = null): string {
			// Build each clause independently, then join non-empty parts with a single
			// space so the output never contains runs of whitespace when optional clauses
			// are absent. Clause order follows the SQL standard:
			//   SELECT … FROM … JOIN … WHERE … GROUP BY … HAVING … ORDER BY …
			$parts = array_filter([
				"SELECT",
				$this->getUnique($retrieve) . $this->getFieldNames($retrieve, $outerRangeName),
				$this->getFrom($retrieve),
				$this->getJoins($retrieve),
				$this->getWhere($retrieve),
				$this->getGroupBy($retrieve),
				$this->getHaving($retrieve),
				$this->getSort($retrieve),
			], fn(string $p) => $p !== "");
			
			return implode(" ", $parts);
		}
		
		/**
		 * Returns the keyword DISTINCT if the query is unique
		 * @param AstRetrieve $retrieve
		 * @return string
		 */
		private function getUnique(AstRetrieve $retrieve): string {
			return $retrieve->isUnique() ? "DISTINCT " : "";
		}

		/**
		 * Appends " as <quoted-alias>" to a SQL expression. The expression may be
		 * a quoted table identifier, a "(subquery)" fragment, or a column
		 * expression — this is the "X AS alias" shape reused throughout
		 * FROM/JOIN/column-list generation, differing only in what X is.
		 * @param string $expression Already-quoted/complete SQL to alias
		 * @param string $alias Unquoted alias name
		 * @return string
		 */
		private function quoteAsAlias(string $expression, string $alias): string {
			return "{$expression} as " . $this->identifierQuoter->quoteIdentifier($alias);
		}

		/**
		 * Builds a single "<JOIN_TYPE> JOIN <table> as <alias> ON <condition>"
		 * clause. $tableExpression is already-quoted SQL (a quoted table
		 * identifier or a "(subquery)" fragment) — this only assembles the
		 * shared JOIN/alias/ON structure around it.
		 * @param string $joinType "INNER" or "LEFT"
		 * @param string $tableExpression Already-quoted/complete SQL for the joined table
		 * @param string $rangeName Unquoted alias name for the joined table
		 * @param string $joinCondition SQL for the ON condition
		 * @return string
		 */
		private function buildJoinClause(string $joinType, string $tableExpression, string $rangeName, string $joinCondition): string {
			return "{$joinType} JOIN " . $this->quoteAsAlias($tableExpression, $rangeName) . " ON {$joinCondition}";
		}
		
		/**
		 * Returns true if the identifier is an entity, false if not
		 * @param AstInterface $ast
		 * @return bool
		 */
		private function identifierIsEntity(AstInterface $ast): bool {
			return (
				$ast instanceof AstIdentifier &&
				$ast->getRange() instanceof AstRangeDatabase &&
				!$ast->hasNext()
			);
		}
		
		/**
		 * Retrieves the field names from an AstRetrieve object and converts them to a SQL-compatible string.
		 * @param AstRetrieve $retrieve The AstRetrieve object to process.
		 * @param string|null $outerRangeName When emitting as a subquery, the
		 *        outer range name entity column aliases are rewritten to use.
		 * @return string The formatted field names as a single string.
		 */
		private function getFieldNames(AstRetrieve $retrieve, ?string $outerRangeName = null): string {
			// Initialize an empty array to store the result
			$result = [];
			
			// Loop through each value in the AstRetrieve object
			foreach ($retrieve->getValues() as $value) {
				// Create a new QuelToSQLConvertToString converter, passing the outer range name
				// so entity column aliases use the derived table's name (e.g. "x.id" not "y.id")
				$quelToSQLConvertToString = new BuildSqlFromAst($this->entityStore, $this->parameters, "VALUES", $this->platform, $this->routineSchema, $outerRangeName);
				$value->accept($quelToSQLConvertToString);
				$sqlResult = $quelToSQLConvertToString->getResult();
				
				// Check if the alias is not a complete entity
				if (!empty($sqlResult)) {
					if (!$this->identifierIsEntity($value->getExpression())) {
						// Fetch the alias name
						$aliasName = $value->getName();
						
						// When emitting as a subquery, rewrite the alias to use the outer range name (e.g. "id" → "x.id").
						if ($outerRangeName !== null) {
							$aliasName = $outerRangeName . '.' . $aliasName;
						}
						
						// Add the alias to the SQL result. $aliasName may itself contain a
						// literal '.' (see outerRangeName handling above); quoteIdentifier()
						// never splits on '.', so it survives quoting as a single token.
						$sqlResult = $this->quoteAsAlias($sqlResult, $aliasName);
					}
					
					// Add the SQL result to the result array
					if (!$this->isDuplicateField($result, $sqlResult)) {
						$result[] = $sqlResult;
					}
				}
			}

			// A stage that projects nothing (e.g. a database range only joined with a JSON source) still needs
			// one row per match, so it selects a constant.
			if (empty($result)) {
				return "1";
			}

			// array_unique is intentional: buildEntityColumns() can expand a whole entity
			// into a comma-joined column list that may overlap with individually-referenced
			// columns elsewhere in the query. isDuplicateField only guards against adding
			// the same string twice within this loop; array_unique catches cross-expansion
			// duplicates after the fact.
			return implode(",", array_unique($result));
		}
		
		/**
		 * Generate the FROM part of the SQL query based on ranges without JOINS.
		 * @param AstRetrieve $retrieve The retrieve object from which entities are extracted.
		 * @return string The FROM part of the SQL query.
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		private function getFrom(AstRetrieve $retrieve): string {
			// Obtain all entities used in the retrieve query.
			// This includes identifying the tables and their aliases for use in the query.
			$ranges = $retrieve->getRanges();
			
			// Get all entity names that should be in the FROM clause,
			// but without the entities that are connected via JOINs.
			$tableNames = [];
			
			// Loop through all ranges (entities) in the retrieve query.
			foreach ($ranges as $range) {
				// Only use database ranges
				if (
					!$range instanceof AstRangeDatabase &&
					!$range instanceof AstRangeDatabaseSubquery
				) {
					continue;
				}

				// Skip ranges with JOIN properties. These go in the JOIN.
				if ($range->getJoinProperty() !== null) {
					continue;
				}

				// Get the name of the range
				$rangeName = $range->getName();

				// A temp-table-promoted range is already materialized as a real
				// table by the time this runs, so reference it by name like any
				// other table (mirrors getJoin()'s same special-case) — checked
				// before the generic subquery branch since it's a subtype of it.
				// Non-promoted subquery/materialized ranges are inlined as
				// derived tables; regular ranges resolve via the entity store.
				if ($range instanceof AstRangeDatabaseTempTable) {
					$tableName = $range->getTableName();
					$tableNames[] = $this->quoteAsAlias($this->identifierQuoter->quoteIdentifier($tableName), $rangeName);
				} elseif ($range instanceof AstRangeDatabaseSubquery) {
					$subSQL = $this->convertToSQL($range->getQuery(), $rangeName);
					$tableNames[] = $this->quoteAsAlias("({$subSQL})", $rangeName);
				} else {
					// Entity ranges resolve their table name via metadata (see EntityRangeTableNameResolver).
					$tableName = EntityRangeTableNameResolver::resolve($range, $this->entityStore);

					// Add the table name and alias to the list for the FROM clause.
					$tableNames[] = $this->quoteAsAlias($this->identifierQuoter->quoteIdentifier($tableName), $rangeName);
				}
			}
			
			// Return nothing if no tables are referenced
			if (empty($tableNames)) {
				return "";
			}
			
			// Combine the table names with commas to generate the FROM part of the SQL query.
			return "FROM " . implode(",", $tableNames);
		}
		
		/**
		 * Generate the WHERE part of the SQL query for the given retrieve operation.
		 * This function processes the conditions of the retrieve and converts them into a SQL-compliant WHERE clause.
		 * @param AstRetrieve $retrieve The retrieve object from which conditions are extracted.
		 * @return string The WHERE part of the SQL query. Returns an empty string if there are no conditions.
		 */
		private function getWhere(AstRetrieve $retrieve): string {
			// Get the conditions of the retrieve operation.
			$conditions = $retrieve->getConditions();
			
			// Check if there are conditions. If not, return an empty string.
			if ($conditions === null) {
				return "";
			}
			
			$retrieveEntitiesVisitor = new BuildSqlFromAst($this->entityStore, $this->parameters, "WHERE", $this->platform, $this->routineSchema);
			return "WHERE " . $retrieveEntitiesVisitor->visitConditionAndReturnSQL($conditions);
		}

		/**
		 * Generate the HAVING part of the SQL query for the given retrieve operation.
		 * Populated by WhereHavingFilterRewriter from a plain-aggregate WHERE condition.
		 * @param AstRetrieve $retrieve The retrieve object from which conditions are extracted.
		 * @return string The HAVING part of the SQL query. Returns an empty string if there are none.
		 */
		private function getHaving(AstRetrieve $retrieve): string {
			$having = $retrieve->getHaving();

			if ($having === null) {
				return "";
			}

			$visitor = new BuildSqlFromAst($this->entityStore, $this->parameters, "HAVING", $this->platform, $this->routineSchema);
			return "HAVING " . $visitor->visitConditionAndReturnSQL($having);
		}

		/**
		 * Directly manipulate the values in IN() without extra queries
		 *
		 * On MySQL/MariaDB this emits ORDER BY FIELD(col, v1, v2, ...) directly,
		 * since both engines support it natively. On every other target engine
		 * (PostgreSQL, SQLite, SQL Server) FIELD() doesn't exist, so a portable
		 * CASE col WHEN v1 THEN 1 WHEN v2 THEN 2 ... END expression is emitted
		 * instead, which produces the same ordering and is standard SQL.
		 *
		 * @param AstRetrieve $retrieve
		 * @return string
		 * @throws QuelException
		 * @throws EntityResolutionException
		 */
		private function getSortUsingIn(AstRetrieve $retrieve): string {
			// Check and retrieve the primary key information
			$primaryKeyInfo = PrimaryKeyInfo::fromRetrieve($retrieve, $this->entityStore);

			// A composite key can never be expressed as a single-column IN() literal
			// list, so a match against just its first component would only ever
			// reflect that one component, never a complete row identity (two rows
			// sharing the first component but differing in the rest would be
			// treated as the same ordered position). Composite keys therefore
			// always take the validated full-tuple path: the query's own sort
			// order, if any, with the complete PK tuple appended as a deterministic
			// tie-breaker, the same ordering PaginationTransformer's own
			// key-selection pass establishes, so the key query and the final
			// filtered query agree.
			if ($primaryKeyInfo->isComposite()) {
				$sort = $retrieve->getSort();

				foreach ($primaryKeyInfo->createIdentifiers() as $identifier) {
					$sort[] = ['ast' => $identifier, 'order' => 'asc'];
				}

				return $this->compileSort($sort);
			}

			try {
				$visitor = new DetectPrimaryKeyInClause($primaryKeyInfo->range, $primaryKeyInfo->primaryKeys[0]);
				$retrieve->getConditions()?->accept($visitor);
				return $this->getSortDefault($retrieve);
			} catch (DetectPrimaryKeyInClauseException $exception) {
				$astObject = $exception->getAstObject();
				
				// Convert Quel conditions to a SQL string
				$retrieveEntitiesVisitor = new BuildSqlFromAst($this->entityStore, $this->parameters, "SORT", $this->platform, $this->routineSchema);
				$astObject->getIdentifier()->accept($retrieveEntitiesVisitor);
				$column = $retrieveEntitiesVisitor->getResult();
				
				// Process the results into an SQL ORDER BY clause
				$mappedParameters = array_map(function ($e) {
					if (method_exists($e, "getValue")) {
						return $e->getValue();
					} else {
						return "";
					}
				}, $astObject->getParameters());
				
				// Remove empty values and make unique, preserving the original order
				// so both branches below assign positions in the same sequence.
				$uniqueValues = array_unique(array_filter($mappedParameters));
				
				// MySQL/MariaDB support FIELD() natively, so use it directly rather
				// than the portable CASE fallback below.
				if ($this->supportsFieldFunction()) {
					return "ORDER BY FIELD({$column}, " . implode(", ", $uniqueValues) . ")";
				}
				
				// Build "WHEN value THEN position" for each value, 1-indexed to
				// match FIELD()'s convention (FIELD() returns 1 for the first
				// list entry, not 0).
				$whenClauses = [];
				$position = 1;
				
				foreach ($uniqueValues as $value) {
					$whenClauses[] = "WHEN {$value} THEN {$position}";
					$position++;
				}
				
				// Return results.
				// ELSE 0 makes unmatched rows sort before all matched positions on
				// every engine, replicating FIELD()'s behavior exactly. Without it,
				// non-matching rows would be NULL, and NULL's default ordering
				// position in ASC sorts differs by engine — MySQL, SQLite, and SQL
				// Server put NULL first (matching FIELD()'s 0), but PostgreSQL puts
				// NULL last by default, which would silently change result order
				// on that one engine if left implicit.
				return "ORDER BY CASE {$column} " . implode(" ", $whenClauses) . " ELSE 0 END";
			}
		}

		/**
		 * Whether the connected engine supports ORDER BY FIELD(col, v1, v2,
		 * ...) — only MySQL and MariaDB implement FIELD(); every other
		 * engine has no equivalent function and needs the portable CASE
		 * fallback in getSortUsingIn() above instead.
		 * @return bool
		 */
		private function supportsFieldFunction(): bool {
			return in_array($this->platform->getDatabaseType(), ['mysql', 'mariadb'], true);
		}

		/**
		 * Regular sort handler
		 * @param AstRetrieve $retrieve
		 * @return string
		 */
		private function getSortDefault(AstRetrieve $retrieve): string {
			return $this->compileSort($retrieve->getSort());
		}

		/**
		 * Compiles a sort entry list (the same shape AstRetrieve::getSort() returns:
		 * each entry an ['ast' => AstInterface, 'order' => string] pair) into an
		 * ORDER BY clause. Shared by getSortDefault() and getSortUsingIn()'s
		 * composite-key path, which appends extra tie-breaker entries beyond the
		 * query's own sort.
		 * @param array<int, array{ast: AstInterface, order?: string}> $sort
		 * @return string
		 */
		private function compileSort(array $sort): string {
			// Check if there are conditions. If not, return an empty string.
			if (empty($sort)) {
				return "";
			}

			// Convert the sort elements to SQL
			$sqlSort = [];

			foreach ($sort as $s) {
				// Create a new instance of QuelToSQLConvertToString to convert the conditions to a SQL string.
				// This object will process the Quel conditions and convert them into a format that SQL understands.
				$retrieveEntitiesVisitor = new BuildSqlFromAst($this->entityStore, $this->parameters, "SORT", $this->platform, $this->routineSchema);

				// Guide the QUEL through to get a SQL query back
				$s['ast']->accept($retrieveEntitiesVisitor);

				// Save the query result
				$order = $s['order'] ?? '';

				if ($order !== '') {
					$sqlSort[] = $retrieveEntitiesVisitor->getResult() . " " . $order;
				} else {
					$sqlSort[] = $retrieveEntitiesVisitor->getResult();
				}
			}

			// Combine sort expressions into the ORDER BY clause.
			return "ORDER BY " . implode(",", $sqlSort);
		}
		
		/**
		 * Generate the ORDER BY part of the SQL query for the given retrieve operation.
		 * This function processes the conditions of the retrieve and converts them into a SQL-compliant ORDER BY clause.
		 * @param AstRetrieve $retrieve
		 * @return string
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		private function getSort(AstRetrieve $retrieve): string {
			// If the compiler directive @InValuesAreFinal is provided, then we need to sort based on
			// the order within the IN() list
			if ($retrieve->getDirective('InValuesAreFinal') === true) {
				return $this->getSortUsingIn($retrieve);
			} elseif (!$retrieve->getSortInApplicationLogic()) {
				return $this->getSortDefault($retrieve);
			} else {
				return "";
			}
		}
		
		/**
		 * Compiles the retrieve's GROUP BY expressions to SQL.
		 * @param AstRetrieve $retrieve
		 * @return string
		 */
		private function getGroupBy(AstRetrieve $retrieve): string {
			$groupBy = $retrieve->getGroupBy();
			
			if (empty($groupBy)) {
				return "";
			}
			
			$groupSQL = [];
			
			foreach ($groupBy as $group) {
				$visitor = new BuildSqlFromAst($this->entityStore, $this->parameters, "CONDITION", $this->platform, $this->routineSchema);
				$group->accept($visitor);
				$groupSQL[] = $visitor->getResult();
			}
			
			return "GROUP BY " . implode(",", $groupSQL);
		}
		
		/**
		 * Generate the JOIN part of the SQL query for the given retrieve operation.
		 * This function analyzes all entities with join properties and converts them
		 * to SQL JOIN instructions.
		 * @param AstRetrieve $retrieve The retrieve object from which entities and their join properties are extracted.
		 * @return string The JOIN part of the SQL query, formatted as a string.
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		private function getJoins(AstRetrieve $retrieve): string {
			$result = [];
			
			// Get the list of entities involved in the retrieve operation.
			$ranges = $retrieve->getRanges();
			
			// Loop through all entities (ranges) and process those with join properties.
			foreach ($ranges as $range) {
				// Only use database ranges. Bare AstRangeDatabaseSubquery is
				// excluded because DatabaseRangePromotor has already resolved
				// every subquery range with a join property to a temp-table or
				// materialized subtype before compilation. A bare Subquery here
				// would otherwise be silently omitted from the JOIN clause.
				if (
					!$range instanceof AstRangeDatabase &&
					!$range instanceof AstRangeDatabaseTempTable &&
					!$range instanceof AstRangeDatabaseMaterialized
				) {
					continue;
				}

				// If the entity has no join property, skip it.
				if ($range->getJoinProperty() === null) {
					continue;
				}
				
				// Skip the range if the includeAsJoin flag is clear
				if (!$range->includeAsJoin()) {
					continue;
				}
				
				// Get the name and join property of the entity.
				$rangeName = $range->getName();
				$joinProperty = $range->getJoinProperty();
				
				// Convert the join condition to a SQL string.
				$visitor = new BuildSqlFromAst($this->entityStore, $this->parameters, "CONDITION", $this->platform, $this->routineSchema);
				$joinColumn = $visitor->visitConditionAndReturnSQL($joinProperty);
				
				// Determine join type
				$joinType = $range->isRequired() ? "INNER" : "LEFT";
				
				// Subquery ranges are emitted as derived tables inline in the JOIN clause.
				// Regular ranges reference a physical table looked up from the entity store.
				if ($range instanceof AstRangeDatabaseMaterialized) {
					$subSQL = $this->convertToSQL($range->getQuery(), $rangeName);
					$result[] = $this->buildJoinClause($joinType, "({$subSQL})", $rangeName, $joinColumn);
				} elseif ($range instanceof AstRangeDatabaseTempTable) {
					$result[] = $this->buildJoinClause($joinType, $this->identifierQuoter->quoteIdentifier($range->getTableName()), $rangeName, $joinColumn);
				} else {
					// $range is AstRangeDatabase here — the earlier guard already
					// excluded every other AstRange subtype.
					$tableName = EntityRangeTableNameResolver::resolve($range, $this->entityStore);
					$result[] = $this->buildJoinClause($joinType, $this->identifierQuoter->quoteIdentifier($tableName), $rangeName, $joinColumn);
				}
			}
			
			// Convert the list of JOIN instructions to a single string.
			// Each JOIN instruction is placed on a new line for better readability.
			return implode("\n", $result);
		}
		
		/**
		 * Checks if a SQL field name is already present in the list of fields.
		 * @param array<string> $existingFields
		 *   Array of existing field names or field groups.
		 *   Some entries may be comma-separated strings produced by buildEntityColumns()
		 *   when a whole entity is expanded (e.g. "`u`.`id`,`u`.`name`,`u`.`email`").
		 * @param string $fieldToCheck Field name to check for duplicates
		 * @return bool True if the field already exists, false otherwise
		 *
		 * @note Case 2 splits entries on literal commas to detect membership inside an
		 *   entity-column group. This works correctly for bare column references but will
		 *   produce false negatives (missed duplicates) or false positives if any column
		 *   expression itself contains a comma — e.g. FIELD(col,1,2), CONCAT(a,b), or
		 *   CASE expressions. The correct long-term fix is to store individual field
		 *   strings in $result rather than joining them in buildEntityColumns(), making
		 *   a plain in_array() check sufficient and eliminating the split entirely.
		 */
		private function isDuplicateField(array $existingFields, string $fieldToCheck): bool {
			// Normalize the field to check (trim whitespace)
			$fieldToCheck = trim($fieldToCheck);
			
			foreach ($existingFields as $existingField) {
				// Case 1: Direct match with an existing field
				if ($existingField === $fieldToCheck) {
					return true;
				}
				
				// Case 2: Field exists in a comma-separated list
				// Split by comma and check each field
				$individualFields = array_map('trim', explode(',', $existingField));
				
				if (in_array($fieldToCheck, $individualFields, true)) {
					return true;
				}
			}
			
			return false;
		}
	}
