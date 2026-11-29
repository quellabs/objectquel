<?php
	
	namespace Quellabs\ObjectQuel\Sculpt\Commands;
	
	use Quellabs\ObjectQuel\Exception\EntityResolutionException;
	use Quellabs\ObjectQuel\Exception\QuelException;
	use Quellabs\ObjectQuel\Sculpt\ServiceProvider;
	use Quellabs\Sculpt\ConfigurationManager;
	
	/**
	 * Shared workflow of the commands that hide or show a database index for the query optimizer.
	 * Supported dialects: MySQL 8.0+, MariaDB.
	 */
	abstract class AbstractIndexVisibilityCommand extends MakeCommandBase {
		
		/**
		 * Returns the ObjectQuel statement keyword, 'hide' or 'show'.
		 * @return string
		 */
		abstract protected function getStatementKeyword(): string;
		
		/**
		 * Returns the resulting state for the success message, e.g. "hidden from the optimizer".
		 * @return string
		 */
		abstract protected function getResultDescription(): string;
		
		/**
		 * Execute the command.
		 *
		 * Workflow:
		 *   1. Resolve entity name and index name (from args or interactive prompt).
		 *   2. Verify the entity exists in the store and resolve it to a table name.
		 *   3. Run the equivalent `hide|show Name on Table` ObjectQuel statement — a
		 *      nonexistent index or table surfaces as a QuelException from the
		 *      DDL itself, no separate pre-check needed.
		 *
		 * @param ConfigurationManager $config Provides access to CLI arguments
		 * @return int 0 on success, 1 on any error
		 * @throws EntityResolutionException
		 */
		public function execute(ConfigurationManager $config): int {
			// Ask for entity name
			$entityName = $config->getPositional(0);
			
			if ($entityName === null) {
				$entityName = $this->collectIdentifier("Entity name");
			} elseif (!$this->isValidPhpIdentifier($entityName)) {
				$this->output->error("Invalid entity name '{$entityName}'.");
				return 1;
			}
			
			// Resolve the actual registered entity class name — no suffix assumed
			$fullEntityName = $this->resolveEntityClassName($entityName);
			
			if ($fullEntityName === null) {
				$this->output->writeLn("Entity '{$entityName}' does not exist.");
				$this->output->writeLn("Available entities can be listed with: php sculpt list:entities");
				return 1;
			}
			
			// Ask for index name
			$indexName = $config->getPositional(1);
			
			if ($indexName === null) {
				$indexName = $this->collectIdentifier("Index name");
			} elseif (!$this->isValidPhpIdentifier($indexName)) {
				$this->output->error("Invalid index name '{$indexName}'.");
				return 1;
			}
			
			// Translate the entity class name to its underlying database table
			/** @var ServiceProvider $provider */
			$provider = $this->provider;
			$metadata = $this->getEntityStore()->getMetadata($fullEntityName);
			
			// Run the actual ObjectQuel statement — same executeQuery() entry
			// point any other caller uses, not a hand-built ALTER TABLE string.
			// A nonexistent index/table or an unsupported dialect surfaces here
			// as a QuelException; no separate existence/support pre-check.
			try {
				$provider->getEntityManager()->executeQuery("{$this->getStatementKeyword()} {$indexName} on {$metadata->tableName}");
			} catch (QuelException $e) {
				$this->output->error($e->getMessage());
				return 1;
			}
			
			$this->output->success("Index '{$indexName}' on table '{$metadata->tableName}' is now {$this->getResultDescription()}.");
			return 0;
		}
	}
