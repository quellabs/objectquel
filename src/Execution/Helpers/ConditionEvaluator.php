<?php
	
	namespace Quellabs\ObjectQuel\Execution\Helpers;
	
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstBinaryOperator;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstBool;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstConcat;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstDate;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstExists;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstExpression;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIdentifier;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIfNull;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIsFloat;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIsInteger;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIsNumeric;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAggregate;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstNot;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstNull;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAvg;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAvgU;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstCount;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstCountU;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstMax;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstMin;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstSum;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstSumU;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstNumber;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstParameter;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstString;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstSearchInMemory;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRegExp;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIn;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstCheckNull;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstCheckNotNull;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIsEmpty;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstAny;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstCast;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstFactor;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstTerm;
	use Quellabs\ObjectQuel\ObjectQuel\AstInterface;
	use Quellabs\ObjectQuel\Exception\QuelException;
	
	/**
	 * Responsible for evaluating conditions in AST nodes against data rows
	 *
	 * This class provides functionality to evaluate various types of AST nodes
	 * against data rows, enabling condition checking in both query execution
	 * and result joining operations.
	 */
	class ConditionEvaluator {
		
		/**
		 * Evaluates a condition AST against a data row
		 *
		 * This function traverses an Abstract Syntax Tree (AST) representing a condition
		 * and evaluates it against provided data. It handles various node types including
		 * literals, identifiers, parameters, expressions, and binary operations.
		 *
		 * @param AstInterface $ast The AST condition to evaluate
		 * @param list<array<string, mixed>> $contents The full row dataset (used by aggregate functions)
		 * @param array<string, mixed> $row The data row to evaluate against (key-value pairs)
		 * @param array<string, mixed> $initialParams Optional parameters that can be referenced in the AST
		 * @return mixed The result of the evaluation (could be boolean, string, number, etc.)
		 * @throws QuelException When an unknown AST node or operator is encountered
		 * @noinspection PhpDuplicateMatchArmBodyInspection
		 */
		public static function evaluate(AstInterface $ast, array $contents, array $row, array $initialParams = []): mixed {
			// Determine the type of AST node and process accordingly
			switch (get_class($ast)) {
				// Handle literal value nodes - simply return their stored value
				case AstNumber::class:
					// AstNumber stores its value as a string; coerce to int or float
					// based on the node's own return-type declaration so that callers
					// receive a properly typed PHP value rather than a raw string.
					return $ast->getReturnType() === 'float' ? (float)$ast->getValue() : (int)$ast->getValue();
				
				case AstString::class:  // String literal (e.g., "hello")
				case AstBool::class:    // Boolean literal (true/false)
					return $ast->getValue();

				case AstNull::class:    // NULL literal
					return null;
				
				// Handle arithmetic +, -, * and / nodes; a NULL operand gives NULL, as in SQL
				case AstTerm::class:
				case AstFactor::class:
					return self::evaluateArithmetic($ast, $contents, $row, $initialParams);
				
				// Handle identifier node - fetch corresponding value from data row
				// (Identifiers represent column/field names in the data)
				case AstIdentifier::class:
					return $row[$ast->getCompleteName()] ?? null;
				
				// Handle cast expression: evaluate the inner expression, then coerce the
				// result to the requested PHP type. This is the in-memory equivalent of
				// SQL CAST() for JSON source ranges, which are never sent to a database.
				case AstCast::class:
					$castValue = self::evaluate($ast->getExpression(), $contents, $row, $initialParams);

					if (!is_scalar($castValue)) {
						return $castValue;
					}

					return match ($ast->getCastType()) {
						'int'     => intval($castValue),
						'float'   => floatval($castValue),
						'string'  => strval($castValue),
						'bool'    => (bool) $castValue,
						'decimal' => floatval($castValue),
						
						// 'datetime' is intentionally absent — it is a PHP-only cast handled
						// exclusively by the hydrator for database results. It cannot appear in
						// a purely in-memory context, so the default passthrough covers it.
						default   => $castValue,
					};
				
				// Handle NOT — negate the inner result; NULL (unknown) stays unknown, as in SQL
				case AstNot::class:
					return self::logicalNot(self::evaluate($ast->getExpression(), $contents, $row, $initialParams));
				
				// Handle parameter node - fetch value from parameters array
				// (Parameters are external values passed into the evaluation)
				case AstParameter::class:
					return $initialParams[$ast->getName()];
				
				// Handle comparison expressions (e.g., a = b, x > y); a NULL operand gives NULL, as in SQL
				case AstExpression::class:
					return self::evaluateComparison($ast, $contents, $row, $initialParams);
				
				// Handle logical operators (AND, OR) for boolean conditions
				case AstBinaryOperator::class:
					// Recursively evaluate both sides of the binary operation
					$left = self::evaluate($ast->getLeft(), $contents, $row, $initialParams);
					$right = self::evaluate($ast->getRight(), $contents, $row, $initialParams);
					
					// Apply the logical operator with SQL's three-valued logic, treating NULL as unknown
					return match ($ast->getOperator()) {
						'AND' => self::logicalAnd($left, $right),
						'OR' => self::logicalOr($left, $right),
						default => throw new QuelException("Unknown operator {$ast->getOperator()}"),
					};
				
				// Handle is_numeric, is_integer and is_float; a NULL value yields NULL, as in SQL
				case AstIsNumeric::class:
					$value = self::evaluate($ast->getValue(), $contents, $row, $initialParams);
					
					if ($value === null) {
						return null;
					}
					
					return is_numeric($value);
				
				// Handle is_integer - true if the value represents a whole number.
				// Uses is_numeric() first because row values are often strings (e.g. from JSON);
				// casting to int and back checks there is no fractional part.
				case AstIsInteger::class:
					$value = self::evaluate($ast->getValue(), $contents, $row, $initialParams);
					
					if ($value === null) {
						return null;
					}
					
					return is_numeric($value) && (int)$value == $value;
				
				// Handle is_float - true if the value is numeric but not a whole number.
				case AstIsFloat::class:
					$value = self::evaluate($ast->getValue(), $contents, $row, $initialParams);
					
					if ($value === null) {
						return null;
					}
					
					return is_numeric($value) && (int)$value != $value;
				
				// Handle concat() - NULL when any argument is NULL, as in MySQL
				case AstConcat::class:
					$parameters = [];

					foreach ($ast->getParameters() as $parameter) {
						$value = self::evaluate($parameter, $contents, $row, $initialParams);

						if ($value === null) {
							return null;
						}

						$parameters[] = self::stringify($value);
					}
					
					return implode('', $parameters);
				
				// Handle ifnull()
				case AstIfNull::class:
					$left = self::evaluate($ast->getExpression(), $contents, $row, $initialParams);
					$right = self::evaluate($ast->getAltValue(), $contents, $row, $initialParams);
					return $left ?? $right;
				
				// Handle date() — puts a "Y-m-d H:i:s" string (or int for intervals) into
				// the row so DatetimeNormalizer can promote it to \DateTime, exactly as it
				// would for a database result. Date-only strings are padded to midnight.
				case AstDate::class:
					// Return interval date as seconds
					if ($ast->getFoldedSeconds() !== null) {
						return $ast->getFoldedSeconds();
					}
					
					// If date is "now" return the current date
					if ($ast->isNow()) {
						return time();
					}
					
					// Evaluate the date expression
					$dateValue = self::evaluate($ast->getExpression(), $contents, $row, $initialParams);
					
					// Validate the date expression
					if (!is_string($dateValue)) {
						return null;
					}
					
					// Pad a bare date string to a full datetime so DatetimeNormalizer
					// can parse it with createFromFormat("Y-m-d H:i:s", ...).
					if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateValue)) {
						$dateValue .= ' 00:00:00';
					}
					
					$dt = \DateTime::createFromFormat('Y-m-d H:i:s', $dateValue);
					return $dt !== false ? $dt->getTimestamp() : null;
				
				// Handle min() / max() - scan all rows and return the smallest or largest non-null value.
				// Mirrors SQL MIN()/MAX() semantics: NULLs excluded, empty/all-NULL set returns NULL.
				case AstMin::class:
				case AstMax::class:
					$values = self::collectAggregateValues($ast, $contents, $initialParams);
					
					if (empty($values)) {
						return null;
					}
					
					return $ast instanceof AstMin ? min($values) : max($values);
				
				// Handle avg() - returns the arithmetic mean of non-null values.
				// AstAvgU (AVG UNIQUE) averages only distinct values, matching SQL AVG(DISTINCT ...).
				// NULLs are excluded from both count and sum; empty/all-NULL set returns NULL.
				case AstAvg::class:
				case AstAvgU::class:
					$values = self::collectAggregateValues($ast, $contents, $initialParams);
					
					if (empty($values)) {
						return null;
					}
					
					if ($ast instanceof AstAvgU) {
						$values = array_values(array_unique($values, SORT_REGULAR));
					}
					
					return array_sum($values) / count($values);
				
				// Handle sum() - returns the total of all non-null values.
				// AstSumU (SUM UNIQUE) sums only distinct values, matching SQL SUM(DISTINCT ...).
				// Mirrors the SQL layer's COALESCE behavior: empty/all-NULL set returns 0, not NULL.
				case AstSum::class:
				case AstSumU::class:
					$values = self::collectAggregateValues($ast, $contents, $initialParams);
					
					if ($ast instanceof AstSumU) {
						$values = array_values(array_unique($values, SORT_REGULAR));
					}
					
					return array_sum($values);
				
				// Handle count() - returns the number of non-null values.
				// AstCountU (COUNT UNIQUE) counts only distinct values, matching SQL COUNT(DISTINCT ...).
				// Empty/all-NULL set returns 0, consistent with SQL COUNT semantics.
				case AstCount::class:
				case AstCountU::class:
					$values = self::collectAggregateValues($ast, $contents, $initialParams);
					
					if ($ast instanceof AstCountU) {
						$values = array_values(array_unique($values, SORT_REGULAR));
					}
					
					return count($values);
				
				// Regular expression literal — returns a typed RegExpValue carrier so the
				// parent AstExpression handler can detect it after both sides are evaluated.
				case AstRegExp::class:
					return new RegExpValue($ast->getValue(), $ast->getFlags());
				
				// Exists() can only be used inside a database range
				case AstExists::class:
					throw new QuelException("exists() is not allowed on non-database ranges");
				
				// Handle search() on non-database ranges (JSON sources, temp tables, cross-joins).
				case AstSearchInMemory::class:
					return self::evaluateSearch($ast, $row, $initialParams);
				
				// IS NULL — true when the evaluated expression is null
				case AstCheckNull::class:
					$value = self::evaluate($ast->getExpression(), $contents, $row, $initialParams);
					return $value === null;
				
				// IS NOT NULL — true when the evaluated expression is not null
				case AstCheckNotNull::class:
					$value = self::evaluate($ast->getExpression(), $contents, $row, $initialParams);
					return $value !== null;
				
				// IN — checks whether the left side matches any value in the list, with SQL's NULL handling
				case AstIn::class:
					return self::evaluateIn($ast, $contents, $row, $initialParams);
				
				// is_empty() — true when the value is null, empty string, or numeric zero
				case AstIsEmpty::class:
					$value = self::evaluate($ast->getValue(), $contents, $row, $initialParams);
					return $value === null || $value === '' || $value === 0 || $value === 0.0 || $value === false;
				
				// ANY(identifier where conditions) — returns 1 if at least one row
				// satisfies the conditions and has a non-null identifier value, 0 otherwise.
				// The identifier is the subject of the existential quantification: a row
				// only qualifies if both the conditions pass and the identifier is non-null.
				// Correlated references to the outer row (e.g. p.id = order.productId)
				// resolve naturally because $row is passed through to each inner evaluate().
				case AstAny::class:
					$anyConditions = $ast->getConditions();
					
					foreach ($contents as $innerRow) {
						// Merge the inner row with the outer row so correlated references
						// to the outer range (e.g. order.productId) are also resolvable.
						// Inner row keys take precedence to avoid range name collisions.
						$correlatedRow = array_merge($row, $innerRow);
						
						// Skip rows that do not satisfy the conditions
						if ($anyConditions !== null && !self::evaluate($anyConditions, $contents, $correlatedRow, $initialParams)) {
							continue;
						}
						
						// The identifier is the subject of the existential quantification —
						// a null value means no subject exists for this row, so skip it.
						if (self::evaluate($ast->getIdentifier(), $contents, $correlatedRow, $initialParams) === null) {
							continue;
						}
						
						return 1;
					}
					
					return 0;
				
				default:
					throw new QuelException("Unhandled AST node " . get_class($ast));
			}
		}

		/**
		 * Negates a condition result under three-valued logic: NULL (unknown) stays NULL.
		 * @param mixed $value
		 * @return bool|null
		 */
		private static function logicalNot(mixed $value): ?bool {
			if ($value === null) {
				return null;
			}

			return !$value;
		}

		/**
		 * Combines condition results with AND under three-valued logic: false wins, then NULL (unknown), then true.
		 * @param mixed $left
		 * @param mixed $right
		 * @return bool|null
		 */
		private static function logicalAnd(mixed $left, mixed $right): ?bool {
			if (($left !== null && !$left) || ($right !== null && !$right)) {
				return false;
			}

			if ($left === null || $right === null) {
				return null;
			}

			return true;
		}

		/**
		 * Combines condition results with OR under three-valued logic: true wins, then NULL (unknown), then false.
		 * @param mixed $left
		 * @param mixed $right
		 * @return bool|null
		 */
		private static function logicalOr(mixed $left, mixed $right): ?bool {
			if (($left !== null && $left) || ($right !== null && $right)) {
				return true;
			}

			if ($left === null || $right === null) {
				return null;
			}

			return false;
		}

		/**
		 * Evaluates a comparison (=, <>, !=, <, >, <=, >=); NULL when either operand is NULL, as in SQL.
		 * @param AstExpression $ast The comparison node
		 * @param list<array<string, mixed>> $contents The full row dataset (used by aggregate functions)
		 * @param array<string, mixed> $row The data row to evaluate against
		 * @param array<string, mixed> $initialParams Parameters that can be referenced in the AST
		 * @return bool|null
		 * @throws QuelException When an operand contains an unknown AST node or the operator is unknown
		 */
		private static function evaluateComparison(AstExpression $ast, array $contents, array $row, array $initialParams): ?bool {
			$operator = $ast->getOperator();
			$left = self::evaluate($ast->getLeft(), $contents, $row, $initialParams);
			$right = self::evaluate($ast->getRight(), $contents, $row, $initialParams);

			if ($left === null || $right === null) {
				return null;
			}

			// Equality picks its matching strategy from the right-hand AST; ordering compares evaluated values
			return match ($operator) {
				'='        => self::evaluateEquals($left, $right, $ast->getRight()),
				'<>', '!=' => !self::evaluateEquals($left, $right, $ast->getRight()),
				'<'        => self::compareValues($left, $right) < 0,
				'>'        => self::compareValues($left, $right) > 0,
				'<='       => self::compareValues($left, $right) <= 0,
				'>='       => self::compareValues($left, $right) >= 0,
				default    => throw new QuelException("Unknown operator {$operator}"),
			};
		}

		/**
		 * Evaluates equality of two non-NULL values: pattern match for a string literal with unescaped *, ? or [...],
		 * regexp match for a regexp, otherwise compareValues().
		 * @param mixed $left The evaluated left-hand side value
		 * @param mixed $right The evaluated right-hand side value
		 * @param AstInterface $rightAst The right-hand side AST node
		 * @return bool
		 * @throws QuelException When the pattern cannot be evaluated
		 */
		private static function evaluateEquals(mixed $left, mixed $right, AstInterface $rightAst): bool {
			if ($rightAst instanceof AstString && $rightAst->isPattern()) {
				return self::matchesStringPattern($left, $rightAst);
			}

			// Regexp: AstRegExp evaluates to a RegExpValue carrier
			if ($right instanceof RegExpValue) {
				return (bool)preg_match($right->toPcre(), self::stringify($left));
			}

			return self::compareValues($left, $right) === 0;
		}

		/**
		 * Matches a value against a string literal pattern; unescaped *, ? and [...] match as a pattern, escaped ones literally.
		 * @param mixed $left The evaluated left-hand side value
		 * @param AstString $literal The right-hand side string literal, for which isPattern() is true
		 * @return bool
		 * @throws QuelException When the pattern cannot be evaluated
		 */
		private static function matchesStringPattern(mixed $left, AstString $literal): bool {
			// Same translation as the SQL regex form; patterns ignore case in memory whatever the column collation, s lets * span newlines
			$subject = self::stringify($left);

			if (mb_check_encoding($subject, 'UTF-8') && mb_check_encoding($literal->getValue(), 'UTF-8')) {
				$regex = '/\A' . WildcardPattern::toRegexBody($literal) . '\z/usi';
			} else {
				// The u modifier rejects invalid UTF-8, so match byte by byte
				$regex = '/\A' . WildcardPattern::toByteRegexBody($literal) . '\z/si';
			}

			$result = preg_match($regex, $subject);

			if ($result === false) {
				throw new QuelException('Failed to evaluate string pattern: ' . preg_last_error_msg());
			}

			return $result === 1;
		}

		/**
		 * Compares two non-NULL values as MySQL does with its default collation: two strings as text,
		 * case-insensitively; otherwise as numbers, with booleans as 1/0 and strings converted by toNumber().
		 * @param mixed $left
		 * @param mixed $right
		 * @return int Negative, zero or positive, as with <=>
		 */
		private static function compareValues(mixed $left, mixed $right): int {
			// strcmp(), not <=>: PHP's <=> compares two numeric strings as numbers
			if (is_string($left) && is_string($right)) {
				return strcmp(mb_strtolower($left), mb_strtolower($right));
			}

			if (is_scalar($left) && is_scalar($right)) {
				return self::toNumber($left) <=> self::toNumber($right);
			}

			// Non-scalar values (e.g. date objects) keep PHP's own comparison
			return $left <=> $right;
		}

		/**
		 * Evaluates IN as SQL does: true on a match; otherwise NULL when the needle or any candidate is NULL, else false.
		 * @param AstIn $ast The IN node
		 * @param list<array<string, mixed>> $contents The full row dataset (used by aggregate functions)
		 * @param array<string, mixed> $row The data row to evaluate against
		 * @param array<string, mixed> $initialParams Parameters that can be referenced in the AST
		 * @return bool|null
		 * @throws QuelException When the list contains an unknown AST node or operator
		 */
		private static function evaluateIn(AstIn $ast, array $contents, array $row, array $initialParams): ?bool {
			$needle = self::evaluate($ast->getIdentifier(), $contents, $row, $initialParams);

			if ($needle === null) {
				return null;
			}

			$hasNullCandidate = false;

			foreach ($ast->getParameters() as $parameter) {
				$candidate = self::evaluate($parameter, $contents, $row, $initialParams);

				if ($candidate === null) {
					$hasNullCandidate = true;
					continue;
				}

				if (self::compareValues($needle, $candidate) === 0) {
					return true;
				}
			}

			return $hasNullCandidate ? null : false;
		}

		/**
		 * Evaluates +, -, * or / as MySQL does: NULL when either operand is NULL or on division by zero.
		 * @param AstTerm|AstFactor $ast The arithmetic node
		 * @param list<array<string, mixed>> $contents The full row dataset (used by aggregate functions)
		 * @param array<string, mixed> $row The data row to evaluate against
		 * @param array<string, mixed> $initialParams Parameters that can be referenced in the AST
		 * @return int|float|null
		 * @throws QuelException When an operand contains an unknown AST node or the operator is unknown
		 */
		private static function evaluateArithmetic(AstTerm|AstFactor $ast, array $contents, array $row, array $initialParams): int|float|null {
			$left = self::evaluate($ast->getLeft(), $contents, $row, $initialParams);
			$right = self::evaluate($ast->getRight(), $contents, $row, $initialParams);

			if ($left === null || $right === null) {
				return null;
			}

			$left = self::toNumber($left);
			$right = self::toNumber($right);

			if ($ast->getOperator() === '/' && $right == 0) {
				return null;
			}

			return match ($ast->getOperator()) {
				'+'     => $left + $right,
				'-'     => $left - $right,
				'*'     => $left * $right,
				'/'     => $left / $right,
				default => throw new QuelException("Unknown operator {$ast->getOperator()}"),
			};
		}
		
		/**
		 * Evaluates an AstSearchInMemory node against a single data row.
		 *
		 * Mirrors the LIKE-chain strategy used in SQL:
		 *   - not_terms: row is excluded if any term appears in any field
		 *   - and_terms: every term must appear in at least one field
		 *   - or_terms:  at least one term must appear in at least one field
		 *                (if or_terms is empty the row passes — and/not already decided it)
		 *
		 * Comparison is case-insensitive via mb_strtolower.
		 *
		 * @param AstSearchInMemory $ast The search node to evaluate
		 * @param array<string, mixed> $row The data row to evaluate against
		 * @param array<string, mixed> $initialParams Runtime query parameters
		 * @return bool
		 * @throws QuelException
		 */
		private static function evaluateSearch(AstSearchInMemory $ast, array $row, array $initialParams): bool {
			// Parse the search string into or/and/not term buckets.
			// For literal search strings this was already done at planning time and is
			// returned as-is; for parameter-based strings it is parsed now using the
			// runtime value.
			$parsed = $ast->parseSearchData($initialParams);
			
			// Collect the field values for all searched columns in this row, lowercased
			// upfront so every subsequent comparison is case-insensitive without needing
			// to call mb_strtolower inside the inner loops.
			// NULL fields are skipped — a missing value cannot match any term.
			$fieldValues = [];
			
			foreach ($ast->getIdentifiers() as $identifier) {
				// Fetch the value
				$value = $row[$identifier->getCompleteName()] ?? null;
				
				// If found, add it to the list
				if ($value !== null) {
					$fieldValues[] = mb_strtolower(self::stringify($value));
				}
			}
			
			// not_terms: the row is excluded if any excluded term appears anywhere in
			// any of the searched fields. Checked first because exclusion is absolute —
			// a matching not_term overrules any and_term or or_term hits.
			foreach ($parsed['not_terms'] as $term) {
				$needle = mb_strtolower($term);
				
				foreach ($fieldValues as $fieldValue) {
					if (str_contains($fieldValue, $needle)) {
						return false;
					}
				}
			}
			
			// and_terms: every required term must appear in at least one searched field.
			// A single miss is enough to exclude the row, so we short-circuit as soon
			// as any term goes unmatched.
			foreach ($parsed['and_terms'] as $term) {
				$needle = mb_strtolower($term);
				$found = false;
				
				foreach ($fieldValues as $fieldValue) {
					if (str_contains($fieldValue, $needle)) {
						$found = true;
						break;
					}
				}
				
				if (!$found) {
					return false;
				}
			}
			
			// or_terms: at least one term must appear in at least one searched field.
			// We short-circuit on the first hit. If there are no or_terms the row
			// passes automatically — the and/not checks above were sufficient.
			if (!empty($parsed['or_terms'])) {
				foreach ($parsed['or_terms'] as $term) {
					$needle = mb_strtolower($term);
					
					foreach ($fieldValues as $fieldValue) {
						if (str_contains($fieldValue, $needle)) {
							return true;
						}
					}
				}
				
				// Went through every or_term against every field with no match.
				return false;
			}
			
			return true;
		}
		
		/**
		 * Collects non-null values from all rows that pass the aggregate's optional filter.
		 *
		 * Shared by MIN, MAX, AVG, SUM, and COUNT: each iterates the full dataset, skips
		 * rows that fail the conditions clause, evaluates the identifier expression, and
		 * excludes NULLs — matching SQL aggregate semantics. The caller then applies its
		 * own reduction (min, max, mean, sum, count) to the returned array.
		 *
		 * @param AstAggregate $ast The aggregate node supplying identifier and conditions
		 * @param list<array<string, mixed>> $contents The full row dataset to scan
		 * @param array<string, mixed> $initialParams Query parameters for condition evaluation
		 * @return list<mixed> Non-null values collected from qualifying rows
		 * @throws QuelException
		 */
		private static function collectAggregateValues(AstAggregate $ast, array $contents, array $initialParams): array {
			$identifier = $ast->getIdentifier();

			// MIN/MAX/AVG/SUM/COUNT always have a value argument; only the no-argument
			// sequence functions (rank, dense_rank, row_number) can be null, and those
			// require SQL window functions — they can't run against in-memory sources.
			if ($identifier === null) {
				throw new QuelException(get_class($ast) . ' cannot be evaluated in memory; it requires SQL window function support');
			}

			$aggConditions = $ast->getConditions();
			$values = [];
			
			foreach ($contents as $contentRow) {
				// Skip rows that don't satisfy the aggregate's filter clause.
				// This is the in-memory equivalent of SQL's CASE WHEN ... END inside an aggregate,
				// e.g. sum(price where active = 1) only accumulates rows where active equals 1.
				if (
					$aggConditions !== null &&
					!self::evaluate($aggConditions, $contents, $contentRow, $initialParams)
				) {
					continue;
				}
				
				// Evaluate the expression being aggregated for this row (e.g. the field name).
				$value = self::evaluate($identifier, $contents, $contentRow, $initialParams);
				
				// SQL aggregate functions ignore NULLs in all modes (MIN, MAX, SUM, AVG, COUNT).
				// Excluding them here means callers get a clean array they can reduce directly
				// without any further special-casing.
				if ($value !== null) {
					$values[] = $value;
				}
			}
			
			return $values;
		}
		
		/**
		 * Converts a value to a number as MySQL does: integers as-is, booleans as 1/0, numeric strings and floats
		 * to float, and other strings by their leading number ('12abc' is 12, 'abc' is 0). Callers handle NULL first.
		 * @param mixed $value
		 * @return int|float
		 */
		private static function toNumber(mixed $value): int|float {
			if (is_int($value)) {
				return $value;
			}

			if (is_bool($value)) {
				return $value ? 1 : 0;
			}
			
			if (is_numeric($value)) {
				return (float)$value;
			}

			if (is_string($value) && preg_match('/^\s*[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?/', $value, $match)) {
				return (float)$match[0];
			}
			
			return 0;
		}
		
		/**
		 * Converts a mixed value to string for comparison or concatenation.
		 * Null is coerced to empty string and booleans become '1'/'0' as in MySQL; other scalars are cast normally.
		 * Non-scalar types throw an InvalidArgumentException.
		 * @param mixed $value
		 * @return string
		 */
		private static function stringify(mixed $value): string {
			// Null values are allowed
			if ($value === null) {
				return '';
			}
			
			// Otherwise it needs to be a scalar value (int, float, bool, string)
			if (!is_scalar($value)) {
				throw new \InvalidArgumentException('stringify() expects a scalar or null value');
			}

			// PHP renders false as '', MySQL as '0'
			if (is_bool($value)) {
				return $value ? '1' : '0';
			}
			
			return (string)$value;
		}
	}