<?php
	
	namespace Quellabs\ObjectQuel\Execution\Helpers;
	
	use Quellabs\ObjectQuel\Annotations\Orm\Column;
	use Quellabs\ObjectQuel\Annotations\Orm\FullTextIndex;
	use Quellabs\ObjectQuel\EntityStore;
	use Quellabs\ObjectQuel\Capabilities\JsonExtractionStyle;
	use Quellabs\ObjectQuel\Exception\EntityResolutionException;
	use Quellabs\ObjectQuel\Exception\QuelException;
	use Quellabs\ObjectQuel\Execution\SqlGeneratorInterface;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstBool;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIdentifier;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIsEmpty;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIsFloat;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIsInteger;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIsNumeric;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstNull;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstNumber;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstParameter;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRange;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRangeDatabaseTempTable;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRegExp;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstSearch;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstSearchFullText;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstSearchLike;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstSearchScore;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstString;
	use Quellabs\ObjectQuel\Capabilities\FulltextIndexStyle;
	use Quellabs\ObjectQuel\Capabilities\NullPlatformCapabilities;
	use Quellabs\ObjectQuel\Capabilities\PlatformCapabilitiesInterface;
	use Quellabs\ObjectQuel\ObjectQuel\Helpers\SqlDialect\SqlIdentifierQuoter;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\NodeBinary;
	use Quellabs\ObjectQuel\ObjectQuel\AstInterface;
	use Quellabs\ObjectQuel\ObjectQuel\AstVisitorInterface;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\IdentifierType;
	use Quellabs\ObjectQuel\ObjectQuel\Helpers\BooleanExpressionClassifier;
	use Quellabs\ObjectQuel\ObjectQuel\Helpers\SqlDialect\RoutineReferenceSql;
	
	/**
	 * ExpressionHandler - Converts AST expression nodes to SQL equivalents
	 *
	 * This handler class is responsible for processing various AST (Abstract Syntax Tree)
	 * nodes and converting them into their corresponding SQL representations. It handles
	 * expressions, type checking operations, wildcard patterns, regular expressions,
	 * and various SQL functions like CONCAT, IN, NULL checks, etc.
	 *
	 * Key responsibilities:
	 * - Convert binary operations to SQL operators
	 * - Translate string patterns (*, ?, [...]) to LIKE, GLOB or regex
	 * - Handle type checking functions (is_numeric, is_integer, is_float)
	 * - Process string concatenation, null checks, and parameter binding
	 * - Support regular expression matching in SQL
	 */
	class ProcessExpression {

		/** Binding strength of each binary operator, low to high; drives operandSql()'s re-parenthesization. */
		private const array OPERATOR_PRECEDENCE = [
			'OR'  => 1,
			'AND' => 2,
			'='   => self::COMPARISON_PRECEDENCE, '<>' => self::COMPARISON_PRECEDENCE, '<' => self::COMPARISON_PRECEDENCE,
			'>'   => self::COMPARISON_PRECEDENCE, '<=' => self::COMPARISON_PRECEDENCE, '>=' => self::COMPARISON_PRECEDENCE,
			'+'   => 4, '-'  => 4,
			'*'   => 5, '/'  => 5,
		];

		/** Precedence shared by all comparison operators */
		private const int COMPARISON_PRECEDENCE = 3;

		/**
		 * Regular expression patterns for runtime type checking
		 *
		 * These patterns validate string representations of different numeric types:
		 * - NUMERIC: Matches both integers and floating-point numbers
		 * - INTEGER: Matches only whole numbers (positive or negative)
		 * - FLOAT: Matches only decimal numbers with a decimal point
		 */
		private const array REGEX_PATTERNS = [
			'NUMERIC' => '^-?[0-9]+(\\.[0-9]+)?$',  // Optional decimal part for integers and floats
			'INTEGER' => '^-?[0-9]+$',               // Only digits, no decimal point allowed
			'FLOAT'   => '^-?[0-9]+\\.[0-9]+$'       // Requires decimal point with digits on both sides
		];
		
		/** @var EntityStore EntityStore holds entity metadata */
		private EntityStore $entityStore;
		
		/** @var ResolveType Helper for determining data types from AST nodes */
		private ResolveType $typeInference;
		
		/** @var array<string, mixed> Reference to the parameter array for prepared statements */
		private array $parameters;
		
		/** @var SqlGeneratorInterface Reference to the main visitor to avoid circular dependencies */
		private SqlGeneratorInterface $mainVisitor;
		
		/** @var PlatformCapabilitiesInterface Describes what the connected database engine supports */
		private PlatformCapabilitiesInterface $platform;

		/** @var SqlIdentifierQuoter Quotes table/column identifiers correctly for the connected engine */
		private SqlIdentifierQuoter $identifierQuoter;

		/**
		 * Constructor - Initialize the expression handler with required dependencies
		 * @param EntityStore $entityStore EntityStore holds entity metadata
		 * @param ResolveType $typeInference Helper for type analysis
		 * @param array<string, mixed> $parameters Reference to parameters array for prepared statements
		 * @param SqlGeneratorInterface $mainVisitor Reference to the main AST visitor (avoids circular dependency)
		 * @param PlatformCapabilitiesInterface $platform Database engine capability descriptor
		 */
		public function __construct(
			EntityStore $entityStore,
			ResolveType $typeInference,
			array &$parameters,
			SqlGeneratorInterface $mainVisitor,
			PlatformCapabilitiesInterface $platform = new NullPlatformCapabilities()
		) {
			$this->entityStore = $entityStore;
			$this->typeInference = $typeInference;
			$this->parameters = &$parameters;
			$this->mainVisitor = $mainVisitor;
			$this->platform = $platform;
			$this->identifierQuoter = new SqlIdentifierQuoter($platform);
		}
		
		/**
		 * Handle generic binary expressions with special case processing
		 *
		 * Processes standard binary operations (=, <>, +, -, etc.) between two AST nodes.
		 * Includes special handling for:
		 * - String patterns (converted to LIKE, GLOB or regex)
		 * - Regular expression patterns (converted to SQL REGEXP)
		 * - Standard comparison and arithmetic operations
		 *
		 * @param NodeBinary $ast The AST node representing the binary expression
		 * @param string $operator The SQL operator to use (=, <>, +, -, etc.)
		 * @return string The resulting SQL expression
		 */
		public function handleGenericExpression(NodeBinary $ast, string $operator): string {
			// Special processing for equality/inequality operators
			if (in_array($operator, ['=', '<>'], true)) {
				$rightAst = $ast->getRight();
				
				// Check if right side is a wildcard string pattern
				if ($rightAst instanceof AstString && $rightAst->isPattern()) {
					return $this->handleWildcardString($rightAst, $ast, $operator);
				}
				
				// Check if right side is a regular expression pattern
				if ($rightAst instanceof AstRegExp) {
					return $this->handleRegularExpression($rightAst, $ast, $operator);
				}
			}
			
			if ($operator === '/' && !$this->divisionFollowsMysql()) {
				return $this->handleDivision($ast);
			}

			// Parenthesize operands as needed to preserve precedence (see operandSql()).
			$parentPrecedence = self::OPERATOR_PRECEDENCE[$operator] ?? null;
			$isLogical = in_array($operator, ['AND', 'OR'], true);
			$leftResult = $this->operandSql($ast->getLeft(), $parentPrecedence, false, $isLogical);
			$rightResult = $this->operandSql($ast->getRight(), $parentPrecedence, true, $isLogical);

			return "{$leftResult} {$operator} {$rightResult}";
		}

		/**
		 * Renders a division with MySQL semantics on engines that differ: a fractional result for
		 * integer operands (7 / 2 is 3.5, not 3) and NULL for division by zero instead of an error.
		 * @param NodeBinary $ast The division node
		 * @return string
		 */
		private function handleDivision(NodeBinary $ast): string {
			// CAST() and NULLIF() delimit their argument, so neither operand needs parentheses
			$leftResult = $this->operandSql($ast->getLeft(), null, false, false);
			$rightResult = $this->operandSql($ast->getRight(), null, true, false);
			$resultType = $this->typeInference->inferReturnType($ast);

			// A float division is already fractional; date and interval arithmetic must keep its operand types
			if (!in_array($resultType, ['float', 'datetime', 'interval'], true)) {
				$leftResult = "CAST({$leftResult} AS {$this->fractionalNumericType()})";
			}

			return "{$leftResult} / NULLIF({$rightResult}, 0)";
		}

		/**
		 * Returns true when the engine's "/" already has MySQL semantics (MySQL, MariaDB).
		 * @return bool
		 */
		private function divisionFollowsMysql(): bool {
			return in_array($this->platform->getDatabaseType(), ['mysql', 'mariadb'], true);
		}

		/**
		 * Returns the engine's type for a fractional division operand.
		 * @return string
		 */
		private function fractionalNumericType(): string {
			return match ($this->platform->getDatabaseType()) {
				'pgsql'  => 'NUMERIC',
				'sqlite' => 'REAL',
				default  => 'FLOAT',
			};
		}

		/**
		 * Renders one operand of a binary operator, parenthesized when it binds more loosely than
		 * its parent, or equally on the right side (`a - (b - c)`; the parser left-folds same-precedence chains).
		 * Comparisons don't chain (PostgreSQL rejects `a > b = c`), so a comparison operand of one is always parenthesized.
		 * @param AstInterface $operand The operand to render
		 * @param int|null $parentPrecedence Precedence of the enclosing operator, or null if unranked
		 * @param bool $isRightOperand Whether this is the right-hand operand
		 * @param bool $isPredicate Whether the operand is itself a predicate (an AND/OR operand)
		 * @return string The operand's SQL, parenthesized if required
		 */
		private function operandSql(AstInterface $operand, ?int $parentPrecedence, bool $isRightOperand, bool $isPredicate): string {
			$sql = $isPredicate ? $this->mainVisitor->visitConditionAndReturnSQL($operand) : $this->mainVisitor->visitValueAndReturnSQL($operand);

			// A predicate converted to a CASE value is self-delimiting
			if (!$isPredicate && !$this->platform->supportsBooleanLiterals() && BooleanExpressionClassifier::isPredicate($operand)) {
				return $sql;
			}

			if ($parentPrecedence === null || !$operand instanceof NodeBinary) {
				return $sql;
			}

			$childPrecedence = self::OPERATOR_PRECEDENCE[$operand->getOperator()] ?? null;

			if ($childPrecedence === null) {
				return $sql;
			}

			$needsParens = $isRightOperand || $parentPrecedence === self::COMPARISON_PRECEDENCE
				? $childPrecedence <= $parentPrecedence
				: $childPrecedence < $parentPrecedence;

			return $needsParens ? "({$sql})" : $sql;
		}
		
		/**
		 * Handle empty value checking
		 *
		 * Converts an is_empty() function call to appropriate SQL conditions.
		 * Different logic based on the value type:
		 * - NULL values: always return 1 (true)
		 * - Numbers: return 1 if value is 0, otherwise 0
		 * - Booleans: return 1 if false, otherwise 0
		 * - Strings: return 1 if empty string, otherwise 0
		 * - Identifiers: build conditional SQL based on inferred type
		 *
		 * @param AstIsEmpty $ast The is_empty AST node
		 * @return string SQL condition checking for empty values
		 * @throws EntityResolutionException
		 */
		public function handleIsEmpty(AstIsEmpty $ast): string {
			// Fetch value
			$valueNode = $ast->getValue();
			
			// If the node is NULL, return '1'
			if ($valueNode instanceof AstNull) {
				return '1';
			}
			
			// Cast to float to correctly handle values like 0.5 (would be truthy, not empty)
			if ($valueNode instanceof AstNumber) {
				return (float)$valueNode->getValue() == 0 ? '1' : '0';
			}
			
			// Bool equals to 1 or 0
			if ($valueNode instanceof AstBool) {
				return !$valueNode->getValue() ? '1' : '0';
			}
			
			// Empty string means '1'
			if ($valueNode instanceof AstString) {
				return $valueNode->getValue() === '' ? '1' : '0';
			}
			
			// Identifier: build dynamic check based on inferred type
			$inferredType = $this->typeInference->inferReturnType($valueNode);
			$string = $this->mainVisitor->visitValueAndReturnSQL($valueNode);

			if (in_array($inferredType, ['int', 'integer', 'float'], true)) {
				return "({$string} IS NULL OR {$string} = 0)";
			}

			// PostgreSQL rejects comparing a boolean with '' or 0, and a chained comparison like `a > b = false`
			if (in_array($inferredType, ['bool', 'boolean'], true)) {
				$false = $this->platform->supportsBooleanLiterals() ? 'false' : '0';
				$operand = $valueNode instanceof NodeBinary ? "({$string})" : $string;
				return "({$operand} IS NULL OR {$operand} = {$false})";
			}

			return "({$string} IS NULL OR {$string} = '')";
		}
		
		/**
		 * Handle numeric type checking
		 * Converts an is_numeric() function call to SQL regex pattern matching.
		 * @param AstIsNumeric $ast The is_numeric AST node
		 * @return string SQL condition checking if value is numeric
		 */
		public function handleIsNumeric(AstIsNumeric $ast): string {
			return $this->handleTypeCheckWithPattern($ast, 'NUMERIC');
		}
		
		/**
		 * Handle integer type checking
		 * Converts an is_integer() function call to SQL regex pattern matching.
		 * @param AstIsInteger $ast The is_integer AST node
		 * @return string SQL condition checking if value is an integer
		 */
		public function handleIsInteger(AstIsInteger $ast): string {
			return $this->handleTypeCheckWithPattern($ast, 'INTEGER');
		}
		
		/**
		 * Handle float type checking
		 * Converts an is_float() function call to SQL regex pattern matching.
		 * @param AstIsFloat $ast The is_float AST node
		 * @return string SQL condition checking if value is a float
		 */
		public function handleIsFloat(AstIsFloat $ast): string {
			return $this->handleTypeCheckWithPattern($ast, 'FLOAT');
		}
		
		/**
		 * Convert search() to SQL.
		 *
		 * AstSearch is an intermediate node that only exists between parsing and
		 * planning. It must be rewritten into AstSearchFullText or AstSearchLike
		 * before execution reaches this point. Receiving one here is a programming
		 * error in plan construction.
		 *
		 * @param AstSearch $search
		 * @return string
		 */
		public function handleSearch(AstSearch $search): string {
			throw new \LogicException(
				'AstSearch reached the executor without being resolved. ' .
				'SearchStrategyResolver must run on every ExecutionStage during planning.'
			);
		}
		
		/**
		 * Convert a full-text search() to the appropriate SQL predicate for the platform.
		 * Dispatches to buildFullTextCondition, buildTsvectorCondition, or buildFts5Condition.
		 * @param AstSearchFullText $search
		 * @return string SQL fulltext predicate wrapped in parentheses
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		public function handleSearchFullText(AstSearchFullText $search): string {
			$searchKey = uniqid();
			
			$sql = match ($this->platform->getFulltextIndexStyle()) {
				FulltextIndexStyle::Fulltext => $this->buildFullTextCondition($search->getIdentifiers(), $search->getSearchString(), $searchKey),
				FulltextIndexStyle::Tsvector => $this->buildTsvectorCondition($search->getIdentifiers(), $search->getSearchString(), $searchKey),
				FulltextIndexStyle::Fts5 => $this->buildFts5Condition($search->getIdentifiers(), $search->getSearchString(), $searchKey),
			};
			
			return '(' . $sql . ')';
		}
		
		/**
		 * Convert a LIKE-chain search() to LIKE / NOT LIKE conditions over all searched columns.
		 * The columns are treated as one document, as full-text MATCH(a, b) does: an or-term or
		 * and-term may match in any column, and a not-term may appear in none of them.
		 * @param AstSearchLike $search The LIKE-chain search AST node
		 * @return string SQL condition wrapped in parentheses
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		public function handleSearchLike(AstSearchLike $search): string {
			// getParsed() returns null when the search string was a runtime parameter
			// at planning time; parse it now that the value is available.
			$parsed = $search->getParsed() ?? $search->parseSearchData($this->parameters);
			$columnNames = array_map(fn($identifier) => $this->buildColumnName($identifier), $search->getIdentifiers());
			$conditions = [];

			// At least one or-term must appear in some column
			if (!empty($parsed['or_terms'])) {
				$matches = [];

				foreach ($parsed['or_terms'] as $term) {
					$matches[] = $this->buildTermInAnyColumn($columnNames, $term);
				}

				$conditions[] = '(' . implode(' OR ', $matches) . ')';
			}

			// Every and-term must appear in some column
			foreach ($parsed['and_terms'] as $term) {
				$conditions[] = '(' . $this->buildTermInAnyColumn($columnNames, $term) . ')';
			}

			// No not-term may appear in any column; a NULL column contains nothing
			foreach ($parsed['not_terms'] as $term) {
				foreach ($columnNames as $columnName) {
					$conditions[] = "COALESCE({$columnName}, '') NOT LIKE " . $this->bindLikeTerm($term);
				}
			}

			// The rewritten LIKE chain above binds its own fresh inject_* parameters;
			// the original :parameter no longer corresponds to any placeholder in the
			// rendered SQL. Planning already confirmed nothing else in the query still
			// needs it, so drop it rather than leave it bound with nothing to bind to.
			if ($search->getExclusiveParameterName() !== null) {
				unset($this->parameters[$search->getExclusiveParameterName()]);
			}

			return '(' . implode(' AND ', $conditions) . ')';
		}
		
		/**
		 * Convert a search_score() call to a relevance score SQL expression.
		 * Returns MATCH...AGAINST for MySQL, ts_rank() for PostgreSQL, or 0.0 for SQLite
		 * (FTS5 rank is not expressible as a standalone scalar). Also returns 0.0 when
		 * no @FullTextIndex annotation covers the searched columns.
		 * @param AstSearchScore $searchScore
		 * @return string SQL relevance score expression, or '0.0' if unavailable
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		public function handleSearchScore(AstSearchScore $searchScore): string {
			// Fetch the identifiers
			$identifiers = $searchScore->getIdentifiers();
			
			// If not full text, return 0
			if (!$this->isFullTextIndex($identifiers)) {
				return '0.0';
			}
			
			// Build score
			$searchKey = uniqid();
			
			return match ($this->platform->getFulltextIndexStyle()) {
				FulltextIndexStyle::Fulltext => $this->buildFullTextScore($identifiers, $searchScore->getSearchString(), $searchKey),
				FulltextIndexStyle::Tsvector => $this->buildTsvectorScore($identifiers, $searchScore->getSearchString(), $searchKey),
				
				// SQLite FTS5 rank is only available inside the virtual-table MATCH
				// predicate and cannot be expressed as a standalone scalar expression.
				FulltextIndexStyle::Fts5 => '0.0',
			};
		}
		
		/**
		 * Builds "colA LIKE :p1 OR colB LIKE :p2 ..." for one search term.
		 * @param string[] $columnNames SQL column names to search in
		 * @param string $term The search term
		 * @return string SQL conditions joined with OR, without surrounding parentheses
		 */
		private function buildTermInAnyColumn(array $columnNames, string $term): string {
			$matches = [];

			foreach ($columnNames as $columnName) {
				$matches[] = "{$columnName} LIKE " . $this->bindLikeTerm($term);
			}

			return implode(' OR ', $matches);
		}
		
		/**
		 * Binds a search term as a fresh '%term%' parameter and returns its placeholder.
		 * Each use gets its own parameter, since not every driver accepts a repeated named placeholder.
		 * @param string $term The search term
		 * @return string The placeholder, e.g. :inject_abc123
		 */
		private function bindLikeTerm(string $term): string {
			$paramName = "inject_" . uniqid();
			$this->parameters[$paramName] = "%{$term}%";
			return ":{$paramName}";
		}
		
		/**
		 * Builds a MATCH...AGAINST IN BOOLEAN MODE predicate for MySQL/MariaDB/SQL Server.
		 * Used by handleSearchFullText (boolean condition).
		 * @param AstIdentifier[] $identifiers
		 * @param AstString|AstParameter $searchString
		 * @param string $searchKey Unique key for parameter naming
		 * @return string SQL MATCH...AGAINST IN BOOLEAN MODE expression
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		private function buildFullTextCondition(array $identifiers, AstString|AstParameter $searchString, string $searchKey): string {
			// MATCH() requires bare column names — no table alias prefix.
			// buildColumnName() returns `alias.column`; we extract only the column part.
			$columns = array_map(function ($id) {
				// Build the column name
				$full = $this->buildColumnName($id);
				
				// Strip "alias." prefix if present — MATCH(content) not MATCH(p.content)
				$dotPos = strpos($full, '.');
				
				if ($dotPos !== false) {
					return substr($full, $dotPos + 1);
				} else {
					return $full;
				}
			}, $identifiers);
			
			// Implode the column list
			$columnList = implode(', ', $columns);
			
			// Match existing parameter or create a new one
			$term = $this->bindSearchParameter($searchString, 'ft_', $searchKey);
			
			// Return SQL
			return "MATCH({$columnList}) AGAINST({$term} IN BOOLEAN MODE)";
		}
		
		/**
		 * Builds a MATCH...AGAINST relevance score expression for MySQL/MariaDB/SQL Server.
		 * Used by handleSearchScore. Omits IN BOOLEAN MODE so the engine returns a
		 * floating-point relevance score rather than a boolean match result.
		 * @param AstIdentifier[] $identifiers
		 * @param AstString|AstParameter $searchString
		 * @param string $searchKey Unique key for parameter naming
		 * @return string SQL MATCH...AGAINST expression
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		private function buildFullTextScore(array $identifiers, AstString|AstParameter $searchString, string $searchKey): string {
			// MATCH() requires bare column names — strip the "alias." prefix same as buildFullTextCondition.
			$columns = array_map(function ($id) {
				$full = $this->buildColumnName($id);
				$dotPos = strpos($full, '.');
				return $dotPos !== false ? substr($full, $dotPos + 1) : $full;
			}, $identifiers);
			
			$columnList = implode(', ', $columns);
			$term = $this->bindSearchParameter($searchString, 'ft_', $searchKey);
			
			// Omitting IN BOOLEAN MODE switches MySQL to natural-language mode,
			// which returns a floating-point relevance score instead of a boolean result.
			return "MATCH({$columnList}) AGAINST({$term})";
		}
		
		/**
		 * Builds a PostgreSQL tsvector fulltext search predicate: col @@ plainto_tsquery(:term).
		 * Multiple columns are combined with || so a match in any column satisfies the predicate.
		 * @param AstIdentifier[] $identifiers
		 * @param AstString|AstParameter $searchString
		 * @param string $searchKey Unique key for parameter naming
		 * @return string
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		private function buildTsvectorCondition(array $identifiers, AstString|AstParameter $searchString, string $searchKey): string {
			$columns = array_map(fn($id) => $this->buildColumnName($id), $identifiers);
			
			// Multiple tsvector columns are combined with || so a match in any of them satisfies the predicate.
			$columnExpr = count($columns) === 1 ? $columns[0] : '(' . implode(' || ', $columns) . ')';
			$term = $this->bindSearchParameter($searchString, 'ft_', $searchKey);
			
			// plainto_tsquery() accepts plain prose without requiring tsquery operators (&, |, !),
			// which matches the intent of MySQL's boolean-mode search for everyday input.
			return "{$columnExpr} @@ plainto_tsquery({$term})";
		}
		
		/**
		 * Builds a PostgreSQL relevance score expression: ts_rank(col, plainto_tsquery(:term)).
		 * Multiple columns are combined with ||.
		 * @param AstIdentifier[] $identifiers
		 * @param AstString|AstParameter $searchString
		 * @param string $searchKey Unique key for parameter naming
		 * @return string
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		private function buildTsvectorScore(array $identifiers, AstString|AstParameter $searchString, string $searchKey): string {
			$columns = array_map(fn($id) => $this->buildColumnName($id), $identifiers);
			
			// Multiple tsvector columns are combined with || — ts_rank scores the concatenated vector.
			$columnExpr = count($columns) === 1 ? $columns[0] : '(' . implode(' || ', $columns) . ')';
			$term = $this->bindSearchParameter($searchString, 'ft_', $searchKey);
			return "ts_rank({$columnExpr}, plainto_tsquery({$term}))";
		}
		
		/**
		 * Builds a SQLite FTS5 MATCH predicate: fts_table MATCH :term.
		 * The virtual table name comes from the @FullTextIndex annotation's index name.
		 * Note: the FTS5 virtual table JOIN must be injected separately by the query builder.
		 * @param AstIdentifier[] $identifiers
		 * @param AstString|AstParameter $searchString
		 * @param string $searchKey Unique key for parameter naming
		 * @return string
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		private function buildFts5Condition(array $identifiers, AstString|AstParameter $searchString, string $searchKey): string {
			// Derive the FTS5 virtual table name from the entity's FullTextIndex annotation.
			$entityName = $identifiers[0]->getEntityName() ?? '';
			$propertyNames = $this->extractPropertyNames($identifiers);
			$metadata = $this->entityStore->getMetadata($entityName);
			$ftIndex = $metadata->getFullTextIndexForColumns($propertyNames);
			
			// Fall back to a conventional name if no annotation is found.
			$ftsTable = $ftIndex !== null ? $ftIndex->getName() : 'fts_' . strtolower(basename(str_replace('\\', '/', $entityName)));
			$term = $this->bindSearchParameter($searchString, 'ft_', $searchKey);
			
			// The MATCH predicate targets the virtual table, not the real table column.
			// The query builder is responsible for injecting the required JOIN to the FTS5 table.
			return "{$ftsTable} MATCH {$term}";
		}
		
		/**
		 * Resolves a search string node to a SQL parameter placeholder, binding the value
		 * into $this->parameters when the node is an inline string literal.
		 * @param AstString|AstParameter $searchString
		 * @param string $prefix Prefix for the generated parameter name (e.g. 'ft_')
		 * @param string $searchKey Unique suffix to avoid collisions across multiple search() calls
		 * @return string             SQL placeholder, e.g. ':ft_abc123'
		 */
		private function bindSearchParameter(AstString|AstParameter $searchString, string $prefix, string $searchKey): string {
			if ($searchString instanceof AstParameter) {
				// Named parameter — pass through directly without rebinding.
				return ':' . $searchString->getName();
			}
			
			// Inline string literal — bind it under a unique key to avoid collisions
			// when multiple search() calls appear in the same query.
			$paramName = $prefix . $searchKey;
			$this->parameters[$paramName] = $searchString->getValue();
			return ':' . $paramName;
		}
		
		/**
		 * Builds a fully qualified column name for SQL queries based on an AST identifier.
		 * Handles both entity-based ranges (with metadata) and temporary table ranges
		 * (derived from subqueries).
		 * @param AstIdentifier $identifier The AST identifier to convert
		 * @return string Fully qualified SQL column name or empty string if no range
		 * @throws \LogicException
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		public function buildColumnName(AstIdentifier $identifier): string {
			// Routine variables and cursor fields have no range; they render as routine-local names
			if ($identifier->getType()->isRoutineReference()) {
				return RoutineReferenceSql::render($identifier, $this->identifierQuoter, $this->platform->getDatabaseType());
			}

			// Get the range (table alias) from the identifier
			$range = $identifier->getRange();
			
			// Do not continue if the range is empty
			if ($range === null) {
				throw new QuelException("Range is not defined");
			}
			
			// Extract the range name (table alias)
			// Get the entity name to determine range type
			$rangeName = $range->getName();
			$entityName = $identifier->getEntityName() ?? '';
			
			// Check if this is a temporary table (no entity name)
			if ($identifier->getType() === IdentifierType::SubqueryRoot) {
				return $this->buildColumnNameForTemporaryTable($identifier, $rangeName);
			}

			// When the first property in the chain is a JSON column, further segments
			// are JSON path keys and must be emitted as JSON_UNQUOTE(JSON_EXTRACT(...)).
			if ($this->chainContainsJsonProperty($identifier)) {
				return $this->buildColumnNameForJson($identifier, $rangeName, $entityName);
			} else {
				return $this->buildColumnNameForEntity($identifier, $rangeName, $entityName);
			}
		}
		
		/**
		 * Builds a SQL column expression for the given identifier.
		 *
		 * In SORT context, wraps nullable columns in COALESCE() to push NULLs to a
		 * predictable position (0 for integers, '' for everything else). In all other
		 * contexts, returns a plain table.column reference.
		 *
		 * @param AstIdentifier $ast The identifier to resolve to a SQL expression.
		 * @param string $partOfQuery
		 * @return string SQL column expression, optionally wrapped in COALESCE().
		 * @throws \LogicException|EntityResolutionException
		 */
		public function buildSortableColumn(AstIdentifier $ast, string $partOfQuery): string {
			// Routine variables and cursor fields have no range; they render as routine-local names
			if ($ast->getType()->isRoutineReference()) {
				return $this->buildColumnName($ast);
			}

			// Fetch the range
			$range = $ast->getRange();
			
			// Alias identifiers (e.g. `score` from `score=search_score(...)`) have no
			// range and no property chain. Quoted like the SELECT alias so ORDER BY score matches it.
			if ($range === null) {
				return $this->identifierQuoter->quoteIdentifier($ast->getName());
			}
			
			// Resolve the next node now so static analysis can track its nullability
			// in one place, avoiding a redundant hasNext() + getNext() double-check.
			$nextNode = $ast->getNext();
			
			// Range is set but there's no property — treat as alias-style reference.
			if ($nextNode === null) {
				return $ast->getName();
			}
			
			// Temporary table ranges carry no entity metadata; the property name from
			// the subquery's SELECT is already a valid column name, so use it directly.
			$rangeName = $range->getName();
			$entityName = $ast->getEntityName();
			$propertyName = $nextNode->getName();

			if (empty($entityName)) {
				return $this->buildSubqueryFamilyColumnReference($range, $rangeName, $propertyName);
			}
			
			// When the chain contains a JSON property, defer to the dedicated JSON
			// extraction builder — sorting by a JSON path is structurally identical
			// to selecting one, and COALESCE wrapping is not applied to JSON extracts.
			if ($this->chainContainsJsonProperty($ast)) {
				return $this->buildColumnNameForJson($ast, $rangeName, $entityName);
			}
			
			// Quoted range.column, as in every other clause
			$columnRef = $this->buildColumnNameForEntity($ast, $rangeName, $entityName);
			
			// Outside a SORT clause there is no need for NULL handling; return as-is.
			if ($partOfQuery !== "SORT") {
				return $columnRef;
			}
			
			// In SORT context, the Column annotation's nullability and type decide the NULL handling
			$columnAnnotation = $this->findColumnAnnotation($entityName, $propertyName);

			// No Column annotation found — can't determine nullability, return as-is.
			if ($columnAnnotation === null) {
				return $columnRef;
			}

			// Non-nullable columns sort correctly without COALESCE.
			if (!$columnAnnotation->isNullable()) {
				return $columnRef;
			}
			
			// Nullable columns sort as their type's zero value, so NULLs land in the same place on every engine
			$default = $this->sortDefaultForNull(strtolower($columnAnnotation->getType()));
			return $default === null ? $columnRef : "COALESCE({$columnRef}, {$default})";
		}

		/**
		 * Returns the Column annotation of an entity property, or null when the property has none.
		 * @param string $entityName Entity class name
		 * @param string $propertyName Property name
		 * @return Column|null
		 */
		private function findColumnAnnotation(string $entityName, string $propertyName): ?Column {
			$annotations = $this->entityStore->getMetadata($entityName)->getAnnotations();

			// A property may also carry other annotations, such as Index or a relation
			foreach ($annotations[$propertyName] ?? [] as $annotation) {
				if ($annotation instanceof Column) {
					return $annotation;
				}
			}

			return null;
		}

		/**
		 * Returns the zero value a NULL sorts as, written as a literal the engine accepts for the column's SQL type.
		 * @param string $columnType Abstract column type, lowercased
		 * @return string|null SQL literal, or null for JSON, which has no meaningful zero value
		 */
		private function sortDefaultForNull(string $columnType): ?string {
			$databaseType = $this->platform->getDatabaseType();

			return match ($columnType) {
				'tinyinteger', 'smallinteger', 'integer', 'biginteger', 'year', 'float', 'decimal' => '0',
				'boolean' => $databaseType === 'pgsql' ? 'false' : '0',
				'date', 'datetime', 'timestamp' => match ($databaseType) {
					// Earliest value each engine's date types accept
					'mysql', 'mariadb' => "'1000-01-01'",
					'sqlsrv' => "'1753-01-01'",
					default => "'0001-01-01'",
				},
				'time' => "'00:00:00'",
				'uuid' => "'00000000-0000-0000-0000-000000000000'",
				'binary', 'blob' => $databaseType === 'sqlsrv' ? '0x' : "''",
				'json' => null,
				default => "''",
			};
		}
		
		/**
		 * Builds column name for temporary table ranges (subquery results).
		 * Uses the identifier's own name as the column name since temporary tables
		 * have no entity metadata. The column names come directly from the subquery's
		 * SELECT clause aliases.
		 *
		 * @param AstIdentifier $identifier The AST identifier to convert
		 * @param string $rangeName The table alias
		 * @return string Fully qualified SQL column name
		 * @throws \LogicException
		 */
		private function buildColumnNameForTemporaryTable(AstIdentifier $identifier, string $rangeName): string {
			// For temporary tables, we can't reference the table itself without a property
			if (!$identifier->hasNext()) {
				throw new \LogicException(
					"Temporary table identifier '{$rangeName}' has no property node in chain"
				);
			}
			
			// Validate that there is no next
			$nextNode = $identifier->getNext();
			
			if ($nextNode === null) {
				throw new \LogicException(
					"Temporary table identifier '{$rangeName}' returned null for next node despite hasNext() being true"
				);
			}
			
			// Get the column name from the next node in the identifier chain
			$columnName = $nextNode->getCompleteName();
			
			if (empty($columnName)) {
				throw new \LogicException(
					"Property node for temporary table '{$rangeName}' returned an empty name"
				);
			}
			
			return $this->buildSubqueryFamilyColumnReference($identifier->getRange(), $rangeName, $columnName);
		}

		/**
		 * Resolves a subquery-family range's column reference. Shared by
		 * buildColumnNameForTemporaryTable() and buildSortableColumn().
		 *
		 * A temp-table-promoted range is materialized into a real physical
		 * table whose columns are named from the inner query's own
		 * (already range-prefix-stripped, e.g. bare "username") aliases,
		 * since that query is compiled independently, never through
		 * QuelToSQLRetrieve::getFieldNames()'s $outerRangeName rewrite. A
		 * plain (non-promoted) subquery/materialized range IS compiled
		 * through that rewrite (getFrom()/getJoin() inline it) — only there
		 * are column aliases actually dotted ("rangeName.property").
		 * @param AstRange|null $range
		 * @param string $rangeName
		 * @param string $columnName
		 * @return string Fully qualified SQL column reference
		 */
		private function buildSubqueryFamilyColumnReference(?AstRange $range, string $rangeName, string $columnName): string {
			if ($range instanceof AstRangeDatabaseTempTable) {
				return $this->identifierQuoter->quoteIdentifier($rangeName) . '.' . $this->identifierQuoter->quoteIdentifier($columnName);
			}

			return $this->identifierQuoter->quoteIdentifier($rangeName) . '.' . $this->identifierQuoter->quoteIdentifier("{$rangeName}.{$columnName}");
		}
		
		/**
		 * Builds column name for entity-based ranges using entity metadata.
		 * Converts entity properties to their corresponding database column names
		 * using the entity store's column mappings.
		 * @param AstIdentifier $identifier The AST identifier to convert
		 * @param string $rangeName The table alias
		 * @param string $entityName The entity class name
		 * @return string Fully qualified SQL column name
		 * @throws \LogicException|EntityResolutionException
		 */
		private function buildColumnNameForEntity(AstIdentifier $identifier, string $rangeName, string $entityName): string {
			// Handle case where identifier refers to the entity itself (primary key)
			if ($identifier->getType() === IdentifierType::EntityReference) {
				throw new \LogicException(
					"Identifier '{$rangeName}' refers to entity '{$entityName}' as a whole — a specific property is required here. " .
					"This should have been caught by the semantic validator. Check that entity-level identifiers are rejected in scalar function arguments and expressions."
				);
			}
			
			// Get the property name from the next node in the identifier chain
			$next = $identifier->getNext();
			
			// If none exists, there is something fundamentally broken
			if ($next === null) {
				throw new \LogicException(
					"Identifier for entity '{$entityName}' has no property node in chain"
				);
			}
			
			// Fetch the next property
			$property = $next->getName();
			
			// If none exists, there is something fundamentally broken
			if (empty($property)) {
				throw new \LogicException(
					"Property node for entity '{$entityName}' returned an empty name"
				);
			}
			
			// Fetch the entity's metadata
			$metadata = $this->entityStore->getMetadata($entityName);
			
			// Throw when the property is not present. This should already
			// have been checked in the semantic analyzer.
			if (!isset($metadata->columnMap[$property])) {
				throw new \LogicException(
					"Property '{$property}' has no column mapping in entity '{$entityName}'"
				);
			}
			
			// Return fully qualified column name
			return $this->identifierQuoter->quoteIdentifier($rangeName) . '.' . $this->identifierQuoter->quoteIdentifier($metadata->columnMap[$property]);
		}
		
		/**
		 * Handles type validation for numeric, integer, and float types using
		 * predefined regex patterns. Optimizes for literal values and uses
		 * a platform-appropriate regex match for dynamic values.
		 * @param AstIsNumeric|AstIsInteger|AstIsFloat $ast The type check AST node
		 * @param string $patternKey The key for the regex pattern to use
		 * @return string SQL condition for type checking
		 */
		private function handleTypeCheckWithPattern(AstIsNumeric|AstIsInteger|AstIsFloat $ast, string $patternKey): string {
			$valueNode = $ast->getValue();

			// Rendering the argument also marks it visited, so the visitor doesn't append it again
			$string = $this->visitNodeAndReturnSQL($valueNode);
			
			// String literal: use a platform-appropriate regex match with the pattern
			if ($valueNode instanceof AstString) {
				return $this->buildRegexMatch($string, self::REGEX_PATTERNS[$patternKey]);
			}
			
			// Numeric literal: evaluate at compile time
			if ($valueNode instanceof AstNumber) {
				return match ($patternKey) {
					'NUMERIC' => '1',
					'INTEGER' => !str_contains($valueNode->getValue(), '.') ? '1' : '0',
					'FLOAT' => str_contains($valueNode->getValue(), '.') ? '1' : '0',
					default => '0',
				};
			}
			
			// Null literal: the result is unknown, as for any other NULL argument
			if ($valueNode instanceof AstNull) {
				return 'NULL';
			}

			// Boolean literal: never numeric
			if ($valueNode instanceof AstBool) {
				return '0';
			}
			
			// Identifier: use type inference to avoid a runtime regex match where possible
			$inferredType = $this->typeInference->inferReturnType($valueNode);

			$typedResult = match ([$patternKey, $inferredType]) {
				['NUMERIC', 'int'], ['NUMERIC', 'integer'], ['NUMERIC', 'float'] => true,
				['INTEGER', 'int'], ['INTEGER', 'integer'] => true,
				['INTEGER', 'float'] => false,
				['FLOAT', 'float'] => true,
				['FLOAT', 'int'], ['FLOAT', 'integer'] => false,
				default => null,
			};

			if ($typedResult === null) {
				return $this->buildRegexMatch($string, self::REGEX_PATTERNS[$patternKey]);
			}

			// The type decides the result, except that a NULL value yields NULL
			$resultSql = $this->visitNodeAndReturnSQL(new AstBool($typedResult));
			return "CASE WHEN {$string} IS NULL THEN NULL ELSE {$resultSql} END";
		}
		
		/**
		 * Builds a platform-appropriate "does this expression match this pattern"
		 * SQL fragment. Used for the flag-less, always-positive matches needed by
		 * handleTypeCheckWithPattern() — never negated, so this only ever needs
		 * the positive fallback operator.
		 * @param string $sqlExpression Already-generated SQL for the value being tested
		 * @param string $pattern Raw regex pattern (no delimiters)
		 * @return string SQL boolean expression
		 */
		private function buildRegexMatch(string $sqlExpression, string $pattern): string {
			$quotedPattern = $this->identifierQuoter->quoteStringLiteral($pattern);

			if ($this->platform->supportsRegexpLike()) {
				return "REGEXP_LIKE({$sqlExpression}, {$quotedPattern})";
			}

			$operator = $this->regexpFallbackOperators()['match'];
			return "{$sqlExpression} {$operator} {$quotedPattern}";
		}
		
		/**
		 * Converts a comparison against a string pattern into LIKE, or into the engine's class-capable form when it has [...] classes.
		 * @param AstString $rightAst The string pattern
		 * @param NodeBinary $ast The full expression
		 * @param string $operator The comparison operator (= or <>)
		 * @return string The SQL condition
		 */
		private function handleWildcardString(AstString $rightAst, NodeBinary $ast, string $operator): string {
			$leftResult = $this->operandSql($ast->getLeft(), self::OPERATOR_PRECEDENCE[$operator] ?? null, false, false);
			$not = $operator === '<>' ? 'NOT ' : '';

			if (!$rightAst->hasCharacterClasses()) {
				return $this->buildLike($leftResult, WildcardPattern::toSqlLike($rightAst), $not);
			}

			return match ($this->platform->getDatabaseType()) {
				'sqlsrv' => $this->buildLike($leftResult, WildcardPattern::toSqlServerLike($rightAst), $not),
				'sqlite' => "{$leftResult} {$not}GLOB " . $this->identifierQuoter->quoteStringLiteral(WildcardPattern::toGlob($rightAst)),
				default  => $not . $this->buildClassRegexMatch($rightAst, $ast->getLeft(), $leftResult),
			};
		}

		/**
		 * Builds "expr [NOT ]LIKE 'pattern' ESCAPE '\'".
		 * @param string $sqlExpression Already-generated SQL for the value being tested
		 * @param string $pattern LIKE pattern
		 * @param string $not 'NOT ' to negate, '' otherwise
		 * @return string
		 */
		private function buildLike(string $sqlExpression, string $pattern, string $not): string {
			$quotedPattern = $this->identifierQuoter->quoteStringLiteral($pattern);
			$escapeChar = $this->identifierQuoter->quoteStringLiteral(WildcardPattern::ESCAPE_CHAR);

			return "{$sqlExpression} {$not}LIKE {$quotedPattern} ESCAPE {$escapeChar}";
		}

		/**
		 * Matches a class pattern with an anchored regex; for a plain column, a LIKE with each class as _ is ANDed in front so an index can still narrow the scan.
		 * @param AstString $pattern The string pattern
		 * @param AstInterface $left The tested operand
		 * @param string $leftResult Already-generated SQL for the tested operand
		 * @return string Parenthesized SQL condition
		 * @throws \RuntimeException On MySQL before 8.0, or on MySQL or PostgreSQL for a binary or blob column
		 */
		private function buildClassRegexMatch(AstString $pattern, AstInterface $left, string $leftResult): string {
			// MySQL before 8.0 has only the byte-wise Henry Spencer REGEXP, which rejects (?s) and \z and reads \ inside a class literally
			if ($this->platform->getDatabaseType() === 'mysql' && !$this->platform->supportsRegexpLike()) {
				throw new \RuntimeException(
					'Character classes in string patterns require MySQL 8.0 or later; ' .
					'escape a literal [ or ] with a backslash.'
				);
			}

			// MySQL's regex functions reject binary strings (ER_CHARACTER_SET_MISMATCH from 8.0.22); PostgreSQL has no ~ operator for bytea
			$binaryRejectingEngines = ['mysql' => 'MySQL', 'pgsql' => 'PostgreSQL'];
			$engineName = $binaryRejectingEngines[$this->platform->getDatabaseType()] ?? null;

			if ($engineName !== null && $this->isBinaryColumn($left)) {
				throw new \RuntimeException(
					"Character classes in string patterns are not supported on {$engineName} binary or blob columns, " .
					"because {$engineName}'s regular expression matching rejects binary strings; " .
					'escape a literal [ or ] with a backslash.'
				);
			}

			$body = WildcardPattern::toRegexBody($pattern);

			// PostgreSQL's $ only matches at the very end and . already matches newlines; ICU and PCRE need (?s) and \z for that
			$regex = $this->platform->getDatabaseType() === 'pgsql' ? "^{$body}$" : "(?s)^{$body}\\z";
			$regexMatch = $this->buildRegexMatch($leftResult, $regex);

			if (!$left instanceof AstIdentifier) {
				return "({$regexMatch})";
			}

			return '(' . $this->buildLike($leftResult, WildcardPattern::toSqlLike($pattern), '') . " AND {$regexMatch})";
		}

		/**
		 * Returns true when the operand is a plain entity column (range.column) mapped to a binary or blob type.
		 * @param AstInterface $operand The tested operand
		 * @return bool
		 */
		private function isBinaryColumn(AstInterface $operand): bool {
			if (!$operand instanceof AstIdentifier) {
				return false;
			}

			$entityName = $operand->getEntityName();
			$columnNode = $operand->getNext();

			// A longer chain is a JSON path, whose extracted value is not binary
			if (empty($entityName) || $columnNode === null || $columnNode->hasNext()) {
				return false;
			}

			$column = $this->findColumnAnnotation($entityName, $columnNode->getName());

			return $column !== null && in_array(strtolower($column->getType()), ['binary', 'blob'], true);
		}
		
		/**
		 * Handle regular expression patterns for SQL REGEXP / REGEXP_LIKE conversion.
		 *
		 * When the platform supports REGEXP_LIKE() (MySQL 8.0+, SQL Server 2025+),
		 * emits REGEXP_LIKE(col, 'pattern'[, 'flags']) — with the flags argument
		 * included only when flags are present, since REGEXP_LIKE accepts the
		 * 2-argument form on both supporting engines.
		 *
		 * Otherwise falls back to the platform's plain match/not-match operator
		 * pair (e.g. MySQL/MariaDB/SQLite's REGEXP/NOT REGEXP, or PostgreSQL's
		 * ~/!~). Flags are dropped in this path — case-sensitivity then depends
		 * on the column's collation rather than an explicit flag.
		 *
		 * @param AstRegExp $rightAst The regex pattern AST node
		 * @param NodeBinary $ast The full expression
		 * @param string $operator The comparison operator (= or <>)
		 * @return string The REGEXP or REGEXP_LIKE expression
		 */
		private function handleRegularExpression(AstRegExp $rightAst, NodeBinary $ast, string $operator): string {
			$leftResult = $this->operandSql($ast->getLeft(), self::OPERATOR_PRECEDENCE[$operator] ?? null, false, false);
			$flags = $rightAst->getFlags();
			$pattern = $this->identifierQuoter->quoteStringLiteral($rightAst->getValue());

			// REGEXP_LIKE(col, pattern[, flags]) when the platform supports it.
			// Used regardless of whether flags are present — REGEXP_LIKE with no
			// third argument is valid on every engine that supports the function,
			// so there is no reason to fall back to the plain operator just
			// because this particular pattern has no flags.
			if ($this->platform->supportsRegexpLike()) {
				$not = $operator === '<>' ? 'NOT ' : '';
				$flagsArg = $flags !== '' ? ', ' . $this->identifierQuoter->quoteStringLiteral($flags) : '';
				return "{$not}REGEXP_LIKE({$leftResult}, {$pattern}{$flagsArg})";
			}
			
			// Fallback: platform-specific plain match operator. Flags are dropped
			// — behavior depends on collation.
			$operators = $this->regexpFallbackOperators();
			$regexpOperator = $operator === '=' ? $operators['match'] : $operators['notMatch'];
			return "{$leftResult} {$regexpOperator} {$pattern}";
		}
		
		/**
		 * Returns the engine's fallback regular-expression operators.
		 * @return array{match: string, notMatch: string}
		 */
		private function regexpFallbackOperators(): array {
			return match ($this->platform->getDatabaseType()) {
				'pgsql' => ['match' => '~', 'notMatch' => '!~'],
				'sqlsrv' => throw new \RuntimeException(
					'No regular expression support is available on this SQL Server ' .
					'connection. REGEXP_LIKE() requires SQL Server 2025 (compatibility ' .
					'level 170+); no fallback operator exists on earlier versions.'
				),
				default => ['match' => 'REGEXP', 'notMatch' => 'NOT REGEXP'],
			};
		}

		/**
		 * Checks whether all given identifiers belong to the same entity and whether
		 * that entity has a FullTextIndex covering all of them. Returns the matching
		 * FullTextIndex if found, null otherwise.
		 * @param AstIdentifier[] $identifiers
		 * @return bool
		 * @throws EntityResolutionException
		 */
		private function isFullTextIndex(array $identifiers): bool {
			// Don't do anything if identifiers is empty
			if (empty($identifiers)) {
				return false;
			}
			
			// All identifiers must belong to the same entity for a single MATCH() to be valid
			$entityNames = array_unique(array_map(fn($id) => $id->getEntityName(), $identifiers));
			
			// MATCH() across multiple entities would require separate MATCH() calls per entity,
			// which can't be expressed as a single full-text condition
			if (count($entityNames) !== 1) {
				return false;
			}
			
			// Grab entity name
			$entityName = reset($entityNames);
			
			// Temporary table ranges have no entity name and therefore no annotation metadata
			if (empty($entityName)) {
				return false;
			}
			
			// Collect the property names being searched
			$propertyNames = $this->extractPropertyNames($identifiers);
			$metadata = $this->entityStore->getMetadata($entityName);
			return $metadata->getFullTextIndexForColumns($propertyNames) !== null;
		}
		
		/**
		 * Extracts the property name from each identifier in the chain.
		 * For an identifier like p.name, the property name is "name" (the next node).
		 * For an entity-level identifier with no next, returns the identifier's own name.
		 *
		 * @param AstIdentifier[] $identifiers
		 * @return string[]
		 */
		private function extractPropertyNames(array $identifiers): array {
			return array_map(function (AstIdentifier $identifier) {
				$next = $identifier->getNext();
				
				if ($next !== null) {
					return $next->getName();
				} else {
					return $identifier->getName();
				}
			}, $identifiers);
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
		
		/**
		 * Returns true when the identifier chain rooted at the given EntityRoot node
		 * contains at least one JsonProperty segment.
		 *
		 * The check looks only at the first property node (the immediate child of the
		 * EntityRoot). If that node is typed JsonProperty then ResolvePropertyType has
		 * already determined that the column is JSON-typed and all further segments
		 * are JSON path keys. Looking deeper is unnecessary: the type propagation
		 * guarantees consistency for the entire tail of the chain.
		 * @param AstIdentifier $root The EntityRoot node of the identifier chain.
		 * @return bool True when the chain has JSON path segments, false otherwise.
		 */
		private function chainContainsJsonProperty(AstIdentifier $root): bool {
			// The first child of an EntityRoot is the direct entity property. When that
			// child carries JsonProperty type it means the column is JSON-typed and the
			// chain has at least one JSON path segment after it.
			$firstProperty = $root->getNext();
			
			if ($firstProperty === null) {
				return false;
			}
			
			return $firstProperty->getNext()?->getType() === IdentifierType::JsonProperty;
		}
		
		/**
		 * Builds a JSON_UNQUOTE(JSON_EXTRACT(...)) expression for an identifier chain
		 * that passes through a JSON-typed entity column.
		 *
		 * Given a chain like `a.meta.id.sub` where `meta` is a JSON column,
		 * this method produces:
		 *   JSON_UNQUOTE(JSON_EXTRACT(`a`.`meta_col`, '$.id.sub'))
		 *
		 * The JSON path is built from all JsonProperty segments that follow the
		 * JSON column node, joined by dots and prefixed with '$.' per the SQL/JSON
		 * path syntax supported by MySQL, MariaDB, and SQLite (via json_extract).
		 * @param AstIdentifier $root The EntityRoot node (range alias, e.g. 'a').
		 * @param string $rangeName The SQL table alias (e.g. 'a').
		 * @param string $entityName The fully qualified entity class name.
		 * @return string SQL expression using JSON_UNQUOTE(JSON_EXTRACT(...)).
		 * @throws \LogicException When the chain structure is inconsistent with JSON access.
		 * @throws EntityResolutionException
		 */
		private function buildColumnNameForJson(AstIdentifier $root, string $rangeName, string $entityName): string {
			// The first child of the EntityRoot is the JSON column property node.
			$jsonColumnNode = $root->getNext();
			
			if ($jsonColumnNode === null) {
				throw new \LogicException(
					"JSON extraction requested for '{$rangeName}' but the chain has no property node"
				);
			}
			
			// Resolve the ORM property name to its physical column name.
			$metadata = $this->entityStore->getMetadata($entityName);
			$propertyName = $jsonColumnNode->getName();
			
			if (!isset($metadata->columnMap[$propertyName])) {
				throw new \LogicException(
					"JSON column property '{$propertyName}' has no column mapping in entity '{$entityName}'"
				);
			}
			
			$columnName = $metadata->columnMap[$propertyName];
			
			// Collect all JsonProperty segment names that follow the JSON column node.
			// These form the path inside the JSON value (e.g. 'id', 'nested', 'value').
			$pathSegments = [];
			$current = $jsonColumnNode->getNext();
			
			while ($current !== null) {
				$pathSegments[] = $current->getName();
				$current = $current->getNext();
			}
			
			if (empty($pathSegments)) {
				throw new \LogicException(
					"JSON extraction requested for '{$rangeName}.{$propertyName}' but no path segments follow the JSON column"
				);
			}
			
			// Build the JSON path expression and emit dialect-specific SQL.
			// Every branch quotes the column reference via identifierQuoter rather
			// than a hardcoded quote character, so quoting stays correct even if
			// SqlIdentifierQuoter's per-engine choice ever changes.
			$quotedColumn = $this->identifierQuoter->quoteIdentifier($rangeName) . '.' . $this->identifierQuoter->quoteIdentifier($columnName);

			return match ($this->platform->getJsonExtractionStyle()) {
				JsonExtractionStyle::HashDoubleArrow => (function () use ($quotedColumn, $pathSegments) {
					// PostgreSQL: col #>> '{segment1,segment2,...}'
					$pgPath = implode(',', $pathSegments);
					return "{$quotedColumn} #>> '{" . $pgPath . "}'";
				})(),

				JsonExtractionStyle::JsonValue => (function () use ($quotedColumn, $pathSegments) {
					// SQL:2016 JSON_VALUE — MariaDB 10.9+ and SQL Server. (SQLite has
					// no JSON_VALUE() function at any version — see ArrowOperator.)
					$jsonPath = '$.' . implode('.', $pathSegments);
					return "JSON_VALUE({$quotedColumn}, '{$jsonPath}')";
				})(),

				JsonExtractionStyle::ArrowOperator => (function () use ($quotedColumn, $pathSegments) {
					// SQLite 3.38+: col ->> '$.a.b' — SQLite's equivalent of
					// JSON_VALUE(); it unwraps the result to a plain SQL scalar.
					$jsonPath = '$.' . implode('.', $pathSegments);
					return "{$quotedColumn} ->> '{$jsonPath}'";
				})(),

				// Default: MySQL/MariaDB JSON_UNQUOTE(JSON_EXTRACT(...))
				default => (function () use ($quotedColumn, $pathSegments) {
					$jsonPath = '$.' . implode('.', $pathSegments);
					return "JSON_UNQUOTE(JSON_EXTRACT({$quotedColumn}, '{$jsonPath}'))";
				})(),
			};
		}
	}
