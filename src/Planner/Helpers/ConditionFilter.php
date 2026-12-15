<?php
	
	namespace Quellabs\ObjectQuel\Planner\Helpers;
	
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstBinaryOperator;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstBool;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstExpression;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstNull;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRange;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\NodeConditionWrapper;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\NodeSearch;
	use Quellabs\ObjectQuel\ObjectQuel\AstInterface;
	
	/**
	 * Extracts and filters condition subtrees from an AstRetrieve WHERE clause.
	 *
	 * All methods operate on condition ASTs and return filtered copies — they never
	 * modify the original AST. The public methods cover the distinct
	 * filtering needs during query decomposition:
	 *
	 *   - filterDatabaseCompatibleConditions(): strips out anything that references
	 *     non-database ranges (e.g. JSON), leaving only conditions the database can run.
	 *   - filterDatabaseIncompatibleConditions(): the exact complement of the above.
	 *   - collectConstantLeaves(): the constant leaves of a condition, for SQL to decide.
	 *   - isolateFilterConditionsForRange(): extracts scalar filter conditions for a
	 *     specific range (e.g. x.value > 100), excluding join conditions.
	 *   - isolateJoinConditionsForRange(): extracts join conditions that connect a
	 *     specific range to another range (e.g. x.id = y.xId).
	 *
	 * All three delegate to filterTree(), which splits the condition into
	 * top-level AND-ed chunks and keeps each chunk whole only when every leaf
	 * inside it (found via the same structural dispatch over AstBinaryOperator/
	 * NodeConditionWrapper) is accepted by a caller-supplied predicate — never
	 * partially rewriting a chunk, since that could silently narrow the result
	 * below what the original condition allowed. Adding a new filter only
	 * requires writing a predicate — the traversal logic is shared.
	 *
	 * Leaf classification is handled by three private helpers:
	 *   - isDatabaseCompatibleExpression()
	 *   - isFilterCondition()
	 *   - isJoinCondition()
	 */
	class ConditionFilter {
		
		/**
		 * @var ConditionAnalyzer Used to interrogate which ranges a condition references
		 */
		private ConditionAnalyzer $analyzer;
		
		/**
		 * @param ConditionAnalyzer $analyzer
		 */
		public function __construct(ConditionAnalyzer $analyzer) {
			$this->analyzer = $analyzer;
		}
		
		/**
		 * Extracts conditions that can be executed directly by the database engine.
		 *
		 * Filters the condition tree to include only expressions evaluable by the
		 * database (based on the provided database ranges), removing any parts that
		 * require in-memory processing (e.g. JSON operations).
		 * @param AstInterface|null $condition The condition AST to filter
		 * @param array<int, AstRange> $dbRanges Ranges that can be handled by the database
		 * @return AstInterface|null The filtered condition AST, or null if nothing can be handled by the DB
		 */
		public function filterDatabaseCompatibleConditions(?AstInterface $condition, array $dbRanges): ?AstInterface {
			return $this->filterTree($condition, $this->databaseCompatibilityPredicate($dbRanges));
		}

		/**
		 * Returns the top-level AND chunks that filterDatabaseCompatibleConditions() leaves out of the database query.
		 * @param AstInterface|null $condition The condition AST to filter
		 * @param array<int, AstRange> $dbRanges Ranges that can be handled by the database
		 * @return AstInterface|null The AND of every chunk left out of the database query, or null if none
		 */
		public function filterDatabaseIncompatibleConditions(?AstInterface $condition, array $dbRanges): ?AstInterface {
			return $this->removeFullyAcceptedChunks($condition, $this->databaseCompatibilityPredicate($dbRanges));
		}

		/**
		 * Removes the top-level AND chunks that join $range to database ranges only, keeping every other chunk.
		 * A left-joined in-memory stage applies these chunks itself; filtering on them again would drop its NULL-extended rows.
		 * @param AstInterface|null $condition The condition AST to filter
		 * @param AstRange $range The left-joined in-memory range
		 * @param array<int, AstRange> $inMemoryRanges All in-memory ranges of the query
		 * @return AstInterface|null The AND of every remaining chunk, or null if none
		 */
		public function removeJoinConditionsToDatabaseRanges(?AstInterface $condition, AstRange $range, array $inMemoryRanges): ?AstInterface {
			return $this->removeFullyAcceptedChunks($condition, function (AstInterface $node) use ($range, $inMemoryRanges): ?AstInterface {
				if (!$node instanceof AstExpression || !$this->isJoinCondition($node, $range)) {
					return null;
				}

				$otherSide = $this->analyzer->doesConditionInvolveRangeCached($node->getLeft(), $range) ? $node->getRight() : $node->getLeft();

				return $this->analyzer->hasReferenceToAnyRange($otherSide, $inMemoryRanges) ? null : $node;
			});
		}

		/**
		 * Returns the AND of the top-level AND chunks that $predicate does not fully accept.
		 * @param AstInterface|null $condition
		 * @param callable(AstInterface): ?AstInterface $predicate Leaf acceptance test — only whether it returns null matters here
		 * @return AstInterface|null
		 */
		private function removeFullyAcceptedChunks(?AstInterface $condition, callable $predicate): ?AstInterface {
			if ($condition === null) {
				return null;
			}

			$remaining = [];

			foreach ($this->splitTopLevelAndChunks($condition) as $chunk) {
				if (!$this->chunkIsFullyAccepted($chunk, $predicate)) {
					$remaining[] = $chunk->deepClone();
				}
			}

			return AstUtilities::combinePredicatesWithAnd($remaining);
		}

		/**
		 * Returns the leaves of a condition, reached through AND, OR and NOT, that reference no range and aren't literals.
		 * These are the constant parts of a condition that SQL should decide even when the condition itself runs in memory.
		 * @param AstInterface|null $condition
		 * @return list<AstInterface> The leaf nodes themselves, not copies
		 */
		public function collectConstantLeaves(?AstInterface $condition): array {
			if ($condition === null) {
				return [];
			}

			if ($condition instanceof AstBinaryOperator) {
				return array_merge(
					$this->collectConstantLeaves($condition->getLeft()),
					$this->collectConstantLeaves($condition->getRight())
				);
			}

			if ($condition instanceof NodeConditionWrapper) {
				return $this->collectConstantLeaves($condition->getExpression());
			}

			if ($condition instanceof AstBool || $condition instanceof AstNull || !$this->analyzer->isConstantExpression($condition)) {
				return [];
			}

			return [$condition];
		}

		/**
		 * Builds the leaf predicate that accepts nodes the database can evaluate.
		 * @param array<int, AstRange> $dbRanges Ranges that can be handled by the database
		 * @return callable(AstInterface): ?AstInterface
		 */
		private function databaseCompatibilityPredicate(array $dbRanges): callable {
			return function (AstInterface $node) use ($dbRanges): ?AstInterface {
				// A leaf touching a JSON source range anywhere, even mixed with database fields, runs in memory
				if ($this->analyzer->referencesJsonSourceRange($node)) {
					return null;
				}

				// NodeSearch: keep only if every identifier references a DB range.
				if ($node instanceof NodeSearch) {
					foreach ($node->getIdentifiers() as $identifier) {
						if (!$this->analyzer->hasReferenceToAnyRange($identifier, $dbRanges)) {
							return null;
						}
					}
					
					return $node;
				}
				
				// AstExpression: use isDatabaseCompatibleExpression() which checks both
				// operands — needed to distinguish scalar filters from join conditions
				// and to exclude expressions that mix DB and non-DB ranges.
				if ($node instanceof AstExpression) {
					return $this->isDatabaseCompatibleExpression($node, $dbRanges) ? clone $node : null;
				}
				
				// Single-operand nodes (AstIsFloat, AstIsInteger, AstIsNumeric, AstIsEmpty,
				// etc.): keep if they reference at least one DB range and no non-DB range.
				// A single-operand node can't be a join condition, so referencing only DB
				// ranges is sufficient to conclude it belongs in the database query.
				if ($this->analyzer->hasReferenceToAnyRange($node, $dbRanges)) {
					return $node;
				}
				
				// Pure literals with no range references can be pushed to the DB.
				return $this->analyzer->isConstantExpression($node) ? clone $node : null;
			};
		}
		
		/**
		 * Extracts scalar filter conditions for a specific range, excluding join conditions.
		 *
		 * A filter condition references $range and has no operand that references a
		 * different range. This covers comparison expressions (x.value > 100), type
		 * checks (is_float(x.value), is_integer(x.id)), search() calls, and any other
		 * leaf node that references $range without involving a second range.
		 *
		 * @param AstRange $range The range to extract filter conditions for
		 * @param AstInterface|null $whereCondition The complete WHERE condition AST
		 * @param array<int, AstRange> $queryRanges All ranges of the query; a filter may reference none but $range
		 * @return AstInterface|null The filter conditions for this range, or null if none exist
		 */
		public function isolateFilterConditionsForRange(AstRange $range, ?AstInterface $whereCondition, array $queryRanges): ?AstInterface {
			$otherRanges = array_filter($queryRanges, fn(AstRange $queryRange): bool => $queryRange->getName() !== $range->getName());

			return $this->filterTree($whereCondition, function (AstInterface $node) use ($range, $otherRanges): ?AstInterface {
				// NodeSearch (search()) references specific identifiers directly rather
				// than wrapping them in an AstExpression — check each identifier individually.
				if ($node instanceof NodeSearch) {
					foreach ($node->getIdentifiers() as $identifier) {
						if (!$this->analyzer->doesConditionInvolveRangeCached($identifier, $range)) {
							return null;
						}
					}
					
					return $node;
				}
				
				// For all other leaf nodes (AstExpression, AstIsFloat, AstIsInteger,
				// AstIsNumeric, AstIsEmpty, etc.): include the node when it references
				// $range and its other operands (if any) are not references to a
				// different range — i.e. it is a scalar filter, not a join condition.
				if (!$this->analyzer->doesConditionInvolveRangeCached($node, $range)) {
					return null;
				}
				
				// A leaf that also references another range (e.g. u.id + j.offset = 6) needs the joined row
				if ($this->analyzer->hasReferenceToAnyRange($node, $otherRanges)) {
					return null;
				}

				// Exclude join conditions: expressions where another range is also referenced.
				// For AstExpression this is handled by isFilterCondition(); for single-operand
				// nodes like AstIsFloat the range check above is sufficient on its own.
				if ($node instanceof AstExpression) {
					return $this->isFilterCondition($node, $range) ? clone $node : null;
				}
				
				return $node;
			});
		}
		
		/**
		 * Extracts join conditions that connect a specific range to any other range.
		 *
		 * A join condition has one side referencing $range and the other side referencing
		 * a different range (e.g. x.id = y.xId). Conditions where both sides reference
		 * the same range, or where one side is a literal, are excluded.
		 * @param AstRange $range The range to extract join conditions for
		 * @param AstInterface|null $whereCondition The complete WHERE condition AST
		 * @return AstInterface|null The join conditions involving this range, or null if none exist
		 */
		public function isolateJoinConditionsForRange(AstRange $range, ?AstInterface $whereCondition): ?AstInterface {
			return $this->filterTree($whereCondition, function (AstInterface $node) use ($range): ?AstInterface {
				if (!$node instanceof AstExpression) {
					return null;
				}
				
				return $this->isJoinCondition($node, $range) ? clone $node : null;
			});
		}
		
		/**
		 * Returns true if the expression can be evaluated entirely by the database.
		 *
		 * An expression is DB-compatible when at least one side references a DB range
		 * and the other side is either also a DB range (join) or a plain literal
		 * (scalar filter), or when it references no range at all (constant condition).
		 * Expressions where one side is a non-DB range (e.g. JSON) are excluded.
		 * @param AstExpression $expr The comparison expression to test
		 * @param array<int, AstRange> $dbRanges Ranges that can be handled by the database
		 * @return bool
		 */
		private function isDatabaseCompatibleExpression(AstExpression $expr, array $dbRanges): bool {
			$leftDb = $this->analyzer->hasReferenceToAnyRange($expr->getLeft(), $dbRanges);
			$rightDb = $this->analyzer->hasReferenceToAnyRange($expr->getRight(), $dbRanges);
			
			// field op field — join between two DB ranges
			if ($leftDb && $rightDb) {
				return true;
			}
			
			// field op literal — scalar filter on a DB range
			if ($leftDb && $this->analyzer->isConstantExpression($expr->getRight())) {
				return true;
			}
			
			// literal op field — same as above, operands reversed
			if ($rightDb && $this->analyzer->isConstantExpression($expr->getLeft())) {
				return true;
			}

			// literal op literal — a constant condition the database can evaluate
			return $this->analyzer->isConstantExpression($expr);
		}
		
		/**
		 * Returns true if the expression is a scalar filter condition for $range.
		 *
		 * Exactly one side must reference $range; the other side must contain no
		 * range references at all (i.e. it is a literal or parameter). Expressions
		 * where both sides reference a range are join conditions, not filter conditions.
		 * @param AstExpression $expr The comparison expression to test
		 * @param AstRange $range The range being filtered
		 * @return bool
		 */
		private function isFilterCondition(AstExpression $expr, AstRange $range): bool {
			$leftInvolvesRange = $this->analyzer->doesConditionInvolveRangeCached($expr->getLeft(), $range);
			$rightInvolvesRange = $this->analyzer->doesConditionInvolveRangeCached($expr->getRight(), $range);
			
			// range op literal
			if ($leftInvolvesRange && $this->analyzer->isConstantExpression($expr->getRight())) {
				return true;
			}
			
			// literal op range
			if ($rightInvolvesRange && $this->analyzer->isConstantExpression($expr->getLeft())) {
				return true;
			}
			
			return false;
		}
		
		/**
		 * Returns true if the expression is a join condition involving $range.
		 *
		 * One side must reference $range and the other side must reference a different
		 * range. Expressions where both sides reference the same range, or where one
		 * side is a plain literal, are not join conditions.
		 * @param AstExpression $expr The comparison expression to test
		 * @param AstRange $range The range being joined
		 * @return bool
		 */
		private function isJoinCondition(AstExpression $expr, AstRange $range): bool {
			$leftInvolvesRange = $this->analyzer->doesConditionInvolveRangeCached($expr->getLeft(), $range);
			$rightInvolvesRange = $this->analyzer->doesConditionInvolveRangeCached($expr->getRight(), $range);
			
			// range op other-range
			if ($leftInvolvesRange && !$this->analyzer->isConstantExpression($expr->getRight()) && !$rightInvolvesRange) {
				return true;
			}
			
			// other-range op range
			if ($rightInvolvesRange && !$this->analyzer->isConstantExpression($expr->getLeft()) && !$leftInvolvesRange) {
				return true;
			}
			
			return false;
		}
		
		/**
		 * Filters a condition tree into an exact, leaf-decided subset that is never
		 * more permissive — and, critically, never more restrictive — than the
		 * original. Splits $condition into top-level AND-ed chunks (descending
		 * only through AND; an OR, NOT, IS NULL/IS NOT NULL, or comparison is one
		 * atomic chunk) and keeps a chunk whole, unmodified, only when every leaf
		 * inside it is accepted by $predicate — otherwise the whole chunk is dropped.
		 *
		 * Partially accepting a chunk — e.g. collapsing `A or B` to just `A` because
		 * B can't be evaluated here, or collapsing `not (A and B)` to `not A` — would
		 * silently narrow the result: a row satisfying the original condition only
		 * through the un-evaluable part would then be wrongly excluded by this
		 * "filter", with no way to recover it later. Dropping the whole chunk instead
		 * only costs precision (this stage fetches more candidate rows than strictly
		 * necessary); it never excludes a row the real condition would have kept.
		 * Every caller of this method relies on that guarantee.
		 * @param AstInterface|null $condition Root of the subtree to filter
		 * @param callable(AstInterface): ?AstInterface $predicate Leaf acceptance test — only whether it returns null matters here
		 * @return AstInterface|null The AND of every fully-accepted chunk, or null if none survived
		 */
		private function filterTree(?AstInterface $condition, callable $predicate): ?AstInterface {
			if ($condition === null) {
				return null;
			}

			$kept = [];

			foreach ($this->splitTopLevelAndChunks($condition) as $chunk) {
				if ($this->chunkIsFullyAccepted($chunk, $predicate)) {
					$kept[] = $chunk->deepClone();
				}
			}

			return AstUtilities::combinePredicatesWithAnd($kept);
		}

		/**
		 * Flattens a top-level AND tree into its chunks. Descent stops at any node
		 * that isn't itself AND — including OR, NOT, IS NULL/IS NOT NULL, and plain
		 * comparisons — which is returned whole as a single chunk, never split further.
		 * @param AstInterface $condition
		 * @return AstInterface[]
		 */
		private function splitTopLevelAndChunks(AstInterface $condition): array {
			if (!AstUtilities::isBinaryAndOperator($condition)) {
				return [$condition];
			}

			/** @var AstBinaryOperator $condition */
			return array_merge(
				$this->splitTopLevelAndChunks($condition->getLeft()),
				$this->splitTopLevelAndChunks($condition->getRight())
			);
		}

		/**
		 * Returns true only when every leaf within $chunk is accepted by $predicate.
		 * Mirrors filterTree()'s structural dispatch (AstBinaryOperator,
		 * NodeConditionWrapper) but as an all-leaves boolean test rather than a tree
		 * reconstruction, so a chunk is never partially accepted.
		 * @param AstInterface $chunk
		 * @param callable(AstInterface): ?AstInterface $predicate
		 * @return bool
		 */
		private function chunkIsFullyAccepted(AstInterface $chunk, callable $predicate): bool {
			if ($chunk instanceof AstBinaryOperator) {
				return
					$this->chunkIsFullyAccepted($chunk->getLeft(), $predicate) &&
					$this->chunkIsFullyAccepted($chunk->getRight(), $predicate);
			}

			if ($chunk instanceof NodeConditionWrapper) {
				return $this->chunkIsFullyAccepted($chunk->getExpression(), $predicate);
			}

			return $predicate($chunk) !== null;
		}
	}