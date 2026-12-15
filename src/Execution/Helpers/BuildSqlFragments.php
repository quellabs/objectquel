<?php
	
	namespace Quellabs\ObjectQuel\Execution\Helpers;
	
	use Quellabs\ObjectQuel\Capabilities\NullPlatformCapabilities;
	use Quellabs\ObjectQuel\Capabilities\PlatformCapabilitiesInterface;
	use Quellabs\ObjectQuel\ObjectQuel\Helpers\SqlDialect\SqlIdentifierQuoter;
	use Quellabs\ObjectQuel\EntityStore;
	use Quellabs\ObjectQuel\Exception\EntityResolutionException;
	use Quellabs\ObjectQuel\Execution\SqlGeneratorInterface;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstBool;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstCheckNotNull;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstCheckNull;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstConcat;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIdentifier;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIfNull;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIn;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstNot;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstNull;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstNumber;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstParameter;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRoutineCall;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstString;
	use Quellabs\ObjectQuel\ObjectQuel\AstInterface;
	
	/**
	 * This class serves as a utility for converting ObjectQuel AST nodes into SQL fragments.
	 * It handles column name resolution, join conditions, search conditions, and entity
	 * property mapping to database columns.
	 */
	class BuildSqlFragments {
		
		/** @var EntityStore Stores entity metadata and column mappings */
		private EntityStore $entityStore;
		
		/** @var SqlGeneratorInterface Reference to the main visitor instance for delegating node processing */
		private SqlGeneratorInterface $mainVisitor;
		
		/** @var string|null When set, column aliases in buildEntityColumns use this name instead of the inner range name */
		private ?string $subqueryAliasRangeName;

		/** @var SqlIdentifierQuoter Quotes table/column identifiers correctly for the connected engine */
		private SqlIdentifierQuoter $identifierQuoter;

		/** @var PlatformCapabilitiesInterface Engine whose string literal syntax is rendered */
		private PlatformCapabilitiesInterface $platform;

		/** @var string|null Schema that qualifies routine names, or null for none */
		private ?string $routineSchema;

		/**
		 * Constructor - initializes the SQL builder helper with required dependencies
		 * @param EntityStore $entityStore Entity metadata store
		 * @param SqlGeneratorInterface $mainVisitor Optional reference to main visitor instance
		 * @param string|null $subqueryAliasRangeName When set, buildEntityColumns() aliases columns
		 *        using this name instead of the inner range name, so derived table columns match
		 *        what the outer query expects (e.g. "x.id" instead of "y.id")
		 * @param PlatformCapabilitiesInterface $platform Database engine capability descriptor
		 * @param string|null $routineSchema Schema that qualifies routine names, or null for none
		 */
		public function __construct(
			EntityStore           $entityStore,
			SqlGeneratorInterface $mainVisitor,
			?string               $subqueryAliasRangeName = null,
			PlatformCapabilitiesInterface $platform = new NullPlatformCapabilities(),
			?string               $routineSchema = null
		) {
			$this->entityStore = $entityStore;
			$this->mainVisitor = $mainVisitor;
			$this->subqueryAliasRangeName = $subqueryAliasRangeName;
			$this->identifierQuoter = new SqlIdentifierQuoter($platform);
			$this->platform = $platform;
			$this->routineSchema = $routineSchema;
		}
		
		/**
		 * Get the EntityStore instance
		 * @return EntityStore The entity store containing metadata
		 */
		public function getEntityStore(): EntityStore {
			return $this->entityStore;
		}
		
		/**
		 * Builds the join condition SQL from a join property AST.
		 * Delegates to the main visitor to process join condition AST nodes and
		 * return the appropriate SQL string. Falls back to creating a new visitor
		 * if main visitor is not available.
		 * @param AstInterface $joinCondition The AST node representing the join condition
		 * @return string SQL join condition
		 */
		public function buildJoinCondition(AstInterface $joinCondition): string {
			return $this->mainVisitor->visitConditionAndReturnSQL($joinCondition);
		}
		
		/**
		 * Generates SQL for entity column selections with proper aliasing.
		 * Creates a comma-separated list of all columns for an entity with aliases
		 * in the format "table.column as `alias.property`". This is used in SELECT
		 * clauses when selecting entire entities.
		 * @param AstIdentifier $ast The entity identifier
		 * @return string Comma-separated list of aliased columns
		 * @throws \LogicException
		 * @throws EntityResolutionException
		 */
		public function buildEntityColumns(AstIdentifier $ast): string {
			$result = [];
			$range = $ast->getRange();
			
			if (!$range) {
				throw new \LogicException(
					"buildEntityColumns called with an identifier that has no range"
				);
			}
			
			// Fetch the range name
			$rangeName = $range->getName();
			
			// Alias name for subqueries
			$aliasRangeName = $this->subqueryAliasRangeName ?? $rangeName;
			
			// Get all column mappings for this entity
			$entityName = $ast->getEntityName();
			
			if (empty($entityName)) {
				throw new \LogicException(
					"buildEntityColumns called with an identifier that has no entity name for range '{$rangeName}'"
				);
			}
			
			// Fetch the entity's metadata
			$metadata = $this->entityStore->getMetadata($entityName);
			
			// Build aliased column selections for each property
			foreach ($metadata->columnMap as $item => $value) {
				$columnRef = $this->identifierQuoter->quoteIdentifier($rangeName) . '.' . $this->identifierQuoter->quoteIdentifier($value);
				$alias = $this->identifierQuoter->quoteIdentifier("{$aliasRangeName}.{$item}");
				$result[] = "{$columnRef} as {$alias}";
			}
			
			return implode(",", $result);
		}
		
		/**
		 * Process logical NOT operator
		 * Wraps the child expression in a SQL NOT().
		 * @param AstNot $ast The NOT AST node
		 * @return string SQL NOT expression
		 */
		public function handleNot(AstNot $ast): string {
			return 'NOT(' . $this->mainVisitor->visitConditionAndReturnSQL($ast->getExpression()) . ')';
		}
		
		/**
		 * Process NULL literal values
		 * Converts an AstNull node to the SQL NULL keyword.
		 * @param AstNull $ast The NULL AST node
		 * @return string SQL NULL literal
		 */
		public function handleNull(AstNull $ast): string {
			return 'NULL';
		}
		
		/**
		 * Process boolean literal values
		 * Converts an AstBool node to SQL boolean representation.
		 * @param AstBool $ast The boolean AST node
		 * @return string SQL boolean literal ("true"/"false", or "1"/"0" on engines without boolean literals)
		 */
		public function handleBool(AstBool $ast): string {
			if (!$this->platform->supportsBooleanLiterals()) {
				return $ast->getValue() ? '1' : '0';
			}

			return $ast->getValue() ? 'true' : 'false';
		}
		
		/**
		 * Process numeric literal values
		 * Converts an AstNumber node to its SQL numeric representation.
		 * @param AstNumber $ast The number AST node
		 * @return string SQL numeric literal
		 */
		public function handleNumber(AstNumber $ast): string {
			return $ast->getValue();
		}
		
		/**
		 * Process string literal values
		 * Converts an AstString node to a properly escaped SQL string literal.
		 * @param AstString $ast The string AST node
		 * @return string SQL string literal with proper escaping
		 */
		public function handleString(AstString $ast): string {
			return $this->identifierQuoter->quoteStringLiteral($ast->getValue());
		}
		
		/**
		 * Renders concat() with MySQL semantics: NULL when any argument is NULL.
		 * Other engines' CONCAT() skips NULLs, so there the call is wrapped in a CASE that restores this.
		 * @param AstConcat $concat The concatenation AST node
		 * @return string SQL expression
		 */
		public function handleConcat(AstConcat $concat): string {
			$parts = [];
			$nullChecks = [];

			foreach ($concat->getParameters() as $parameter) {
				$sql = $this->visitNodeAndReturnSQL($parameter);

				// PostgreSQL can't infer a bound parameter's type inside CONCAT() or IS NULL
				if ($parameter instanceof AstParameter && $this->requiresTypedConcatParameters()) {
					$sql = "CAST({$sql} AS TEXT)";
				}

				$parts[] = $sql;

				// String and number literals are never NULL
				if (!$parameter instanceof AstString && !$parameter instanceof AstNumber) {
					$nullChecks[] = "{$sql} IS NULL";
				}
			}

			$concatSql = 'CONCAT(' . implode(', ', $parts) . ')';

			if ($this->concatPropagatesNull() || $nullChecks === []) {
				return $concatSql;
			}

			return 'CASE WHEN ' . implode(' OR ', $nullChecks) . " THEN NULL ELSE {$concatSql} END";
		}

		/**
		 * Renders a stored routine call with its arguments.
		 * @param AstRoutineCall $call The call node
		 * @return string E.g. `"f"(1)` or `[dbo].[f](1)`
		 */
		public function handleRoutineCall(AstRoutineCall $call): string {
			$arguments = array_map(fn(AstInterface $argument) => $this->mainVisitor->visitValueAndReturnSQL($argument), $call->getArguments());
			return $this->identifierQuoter->quoteRoutineName($call->getName(), $this->routineSchema) . '(' . implode(', ', $arguments) . ')';
		}
		
		/**
		 * IFNULL() serves as a simple COALESCE. If the expression returns NULL, use the alt value.
		 * @param AstIfNull $ast
		 * @return string
		 */
		public function handleIfNull(AstIfNull $ast): string {
			return sprintf(
				'COALESCE(%s, %s)',
				$this->visitNodeAndReturnSQL($ast->getExpression()),
				$this->visitNodeAndReturnSQL($ast->getAltValue())
			);
		}
		
		/**
		 * Process parameter placeholders for prepared statements
		 * Converts an AstParameter node to a SQL parameter placeholder.
		 * @param AstParameter $ast The parameter AST node
		 * @return string SQL parameter placeholder (e.g. :paramName)
		 */
		public function handleParameter(AstParameter $ast): string {
			return ':' . $ast->getName();
		}
		
		/**
		 * Process SQL IN clauses
		 * Converts an AstIn node to a SQL IN clause with proper formatting.
		 * @param AstIn $ast The IN clause AST node
		 * @return string Complete SQL IN clause
		 */
		public function handleIn(AstIn $ast): string {
			$identifier = $this->visitNodeAndReturnSQL($ast->getIdentifier());
			
			$values = array_map(
				fn($item) => $this->visitNodeAndReturnSQL($item),
				$ast->getParameters()
			);
			
			return $identifier . ' IN(' . implode(', ', $values) . ')';
		}
		
		/**
		 * Handle NULL checking operations
		 * Converts an AstCheckNull node to a SQL "IS NULL" condition.
		 * @param AstCheckNull $ast The null check AST node
		 * @return string SQL IS NULL condition
		 */
		public function handleCheckNull(AstCheckNull $ast): string {
			return $this->visitNodeAndReturnSQL($ast->getExpression()) . ' IS NULL';
		}
		
		/**
		 * Handle NOT NULL checking operations
		 * Converts an AstCheckNotNull node to a SQL "IS NOT NULL" condition.
		 * @param AstCheckNotNull $ast The not null check AST node
		 * @return string SQL IS NOT NULL condition
		 */
		public function handleCheckNotNull(AstCheckNotNull $ast): string {
			return $this->visitNodeAndReturnSQL($ast->getExpression()) . ' IS NOT NULL';
		}
		
		/**
		 * Returns true when a bound parameter passed to CONCAT() needs an explicit type (PostgreSQL).
		 * @return bool
		 */
		private function requiresTypedConcatParameters(): bool {
			return $this->platform->getDatabaseType() === 'pgsql';
		}
		
		/**
		 * Returns true when the engine's CONCAT() already yields NULL for a NULL argument (MySQL, MariaDB).
		 * @return bool
		 */
		private function concatPropagatesNull(): bool {
			return in_array($this->platform->getDatabaseType(), ['mysql', 'mariadb'], true);
		}

		/**
		 * Visit an AST node and return its SQL representation.
		 * Delegates to the main visitor to maintain proper isolation.
		 * @param AstInterface $node The AST node to process
		 * @return string The SQL representation of the node
		 */
		private function visitNodeAndReturnSQL(AstInterface $node): string {
			return $this->mainVisitor->visitNodeAndReturnSQL($node);
		}
	}