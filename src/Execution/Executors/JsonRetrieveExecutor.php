<?php
	
	namespace Quellabs\ObjectQuel\Execution\Executors;
	
	use Quellabs\ObjectQuel\Execution\ExecutionContext;
	use Quellabs\ObjectQuel\Execution\Helpers\ConditionEvaluator;
	use Quellabs\ObjectQuel\Execution\Helpers\JsonSourceLoader;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRangeJsonSource;
	use Quellabs\ObjectQuel\Exception\QuelException;
	use Quellabs\ObjectQuel\Planner\ExecutionStageInterface;
	
	/**
	 * Handles JSON file query execution
	 */
	class JsonRetrieveExecutor implements StageExecutorInterface {
		
		/**
		 * Execute a JSON query and returns the result
		 * @param ExecutionStageInterface $stage
		 * @param ExecutionContext $context
		 * @return list<array<string, mixed>>
		 * @throws QuelException
		 */
		public function execute(ExecutionStageInterface $stage, ExecutionContext $context): array {
			$initialParams = $context->getParameters();

			// Fetch the range
			$jsonRange = $stage->getRange();
			
			// $jsonRange is guaranteed to be AstRangeJsonSource, but PhpStan does not know that.
			// That's why this check was added. To satisfy PhpStan's static analysis.
			assert($jsonRange instanceof AstRangeJsonSource);
			
			// Load the JSON file and perform initial filtering
			$contents = (new JsonSourceLoader())->load($jsonRange);
			
			// Retrieve the WHERE conditions and the retrieve() field list
			$conditions = $stage->getQuery()->getConditions();
			$values = $stage->getQuery()->getValues();
			
			// Evaluate all rows
			$result = [];
			
			foreach ($contents as $row) {
				// Skip rows that don't satisfy the WHERE clause
				if ($conditions !== null && !ConditionEvaluator::evaluate($conditions, $contents, $row, $initialParams)) {
					continue;
				}
				
				// Project the retrieve() field list onto the row
				$projectedRow = [];
				
				foreach ($values as $alias) {
					$projectedRow[$alias->getName()] = ConditionEvaluator::evaluate(
						$alias->getExpression(),
						$contents,
						$row,
						$initialParams
					);
				}
				
				$result[] = $projectedRow;
			}
			
			return $result;
		}
	}