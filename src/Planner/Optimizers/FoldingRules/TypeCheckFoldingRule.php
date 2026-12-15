<?php
	
	namespace Quellabs\ObjectQuel\Planner\Optimizers\FoldingRules;
	
	use Quellabs\ObjectQuel\EntityManager;
	use Quellabs\ObjectQuel\EntityStore;
	use Quellabs\ObjectQuel\Exception\EntityResolutionException;
	use Quellabs\ObjectQuel\Execution\Helpers\ResolveType;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstBool;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIdentifier;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIsFloat;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIsInteger;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstIsNumeric;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRangeDatabase;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\NodeFunction;
	use Quellabs\ObjectQuel\ObjectQuel\AstInterface;
	use Quellabs\ObjectQuel\Planner\Optimizers\FoldingRuleInterface;
	
	/**
	 * Folding rule for is_float(), is_integer(), and is_numeric() calls.
	 *
	 * Resolves these nodes to a boolean constant when the argument type is
	 * statically known to be numeric. A NULL value yields false, so a check that
	 * holds for the type folds to true only when the argument can never be NULL.
	 * Returns null otherwise, leaving the node for SQL generation.
	 */
	class TypeCheckFoldingRule implements FoldingRuleInterface {
		
		/** @var ResolveType Type inference helper backed by entity metadata */
		private ResolveType $typeInference;
		
		/** @var EntityStore Entity metadata, used to read column nullability */
		private EntityStore $entityStore;
		
		/**
		 * Maps each supported type-check node class to the set of PHP types that
		 * make it evaluate to true. Any other numeric type evaluates to false.
		 * Classes not present in this map are ignored by this rule.
		 * @var array<class-string, string[]>
		 */
		private const TYPE_MAP = [
			AstIsFloat::class   => ['float'],
			AstIsInteger::class => ['int', 'integer'],
			AstIsNumeric::class => ['int', 'integer', 'float'],
		];

		/** Only numeric types fold; a string or bool value may still hold a numeric string, so it's checked at runtime */
		private const FOLDABLE_TYPES = ['int', 'integer', 'float'];
		
		/**
		 * @param EntityManager $entityManager Provides entity metadata for type inference
		 */
		public function __construct(EntityManager $entityManager) {
			$this->entityStore = $entityManager->getEntityStore();
			$this->typeInference = new ResolveType($this->entityStore);
		}
		
		/**
		 * Folds a supported type-check node to a boolean constant when the argument
		 * type is statically known. Returns null for unrecognised node types and for
		 * nodes whose argument type cannot be determined.
		 * @param AstInterface $node The node to examine
		 * @return AstBool|null The folded constant, or null if unresolvable
		 * @throws EntityResolutionException
		 */
		public function fold(AstInterface $node): ?AstBool {
			// NodeFunction is the shared interface that declares getValue() on all
			// type-check nodes; anything else is not our concern.
			if (!$node instanceof NodeFunction) {
				return null;
			}
			
			// Look up the true-types for this specific class; skip unknown subclasses
			$trueTypes = self::TYPE_MAP[$node::class] ?? null;
			
			if ($trueTypes === null) {
				return null;
			}
			
			return $this->foldByType($node->getValue(), $trueTypes);
		}
		
		/**
		 * Infers the argument type and maps it to a boolean constant.
		 * Returns null when the type is unknown or not numeric.
		 * @param AstInterface $argument The function's argument node
		 * @param string[] $trueTypes PHP types for which the type-check evaluates to true
		 * @return AstBool|null Folded constant, or null if type is unknown
		 * @throws EntityResolutionException
		 */
		private function foldByType(AstInterface $argument, array $trueTypes): ?AstBool {
			$type = $this->typeInference->inferReturnType($argument);
			
			// Type unknown or not numeric — cannot fold, leave for runtime REGEXP
			if (!in_array($type, self::FOLDABLE_TYPES, true)) {
				return null;
			}

			// A check that fails for the type also fails for NULL, so it is always false
			if (!in_array($type, $trueTypes, true)) {
				return new AstBool(false);
			}

			// A check that holds for the type is false for NULL, so it is constant only if the value can't be NULL
			if (!$this->isNeverNull($argument)) {
				return null;
			}
			
			return new AstBool(true);
		}
		
		/**
		 * Returns true when the argument is a non-nullable entity column of a range that is never outer-joined.
		 * A range without 'via' is always present; one with 'via' may still become a LEFT JOIN.
		 * @param AstInterface $argument The function's argument node
		 * @return bool
		 * @throws EntityResolutionException
		 */
		private function isNeverNull(AstInterface $argument): bool {
			if (!$argument instanceof AstIdentifier || !$argument->isBaseIdentifier()) {
				return false;
			}

			$range = $argument->getRange();
			$field = $argument->getNext();
			$entityName = $argument->getEntityName();

			if (!$range instanceof AstRangeDatabase || $range->getJoinProperty() !== null || $field === null || $entityName === null) {
				return false;
			}

			$metadata = $this->entityStore->getMetadata($entityName);
			$columnName = $metadata->columnMap[$field->getName()] ?? null;

			if ($columnName === null || !isset($metadata->columnDefinitions[$columnName])) {
				return false;
			}

			return !$metadata->columnDefinitions[$columnName]['nullable'];
		}
	}