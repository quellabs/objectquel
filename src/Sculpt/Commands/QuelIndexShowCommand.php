<?php
	
	namespace Quellabs\ObjectQuel\Sculpt\Commands;
	
	/**
	 * QuelIndexShowCommand - Makes a database index visible to the query optimizer
	 *
	 * Reverses the effect of quel:index-hide by marking an index as visible
	 * (MySQL 8.0+) or not-ignored (MariaDB), allowing the optimizer to consider
	 * it again when planning queries.
	 *
	 * Supported dialects: MySQL 8.0+, MariaDB.
	 */
	class QuelIndexShowCommand extends AbstractIndexVisibilityCommand {
		
		/**
		 * Returns the Sculpt command signature used to invoke this command.
		 * @return string
		 */
		public function getSignature(): string {
			return "quel:index-show";
		}
		
		/**
		 * Returns a short one-line description shown in the command list.
		 * @return string
		 */
		public function getDescription(): string {
			return "Makes a database index visible to the query optimizer.";
		}
		
		/**
		 * Returns extended help text displayed when --help is passed.
		 * @return string
		 */
		public function getHelp(): string {
			return <<<HELP
DESCRIPTION:
    Makes a previously hidden database index visible to the query optimizer again.

USAGE:
    php sculpt quel:index-show  [entity] [index]

ARGUMENTS:
    entity    Optional entity class name. If omitted, you will be prompted.
    index     Optional index name. If omitted, you will be prompted.

EXAMPLES:
    php sculpt quel:index-show User idx_email
    php sculpt quel:index-show OrderLine idx_created_at

NOTES:
    - Only supported on MySQL 8.0+ and MariaDB
    - PostgreSQL does not support invisible indexes
HELP;
		}
		
		/**
		 * Returns the ObjectQuel statement keyword.
		 * @return string
		 */
		protected function getStatementKeyword(): string {
			return "show";
		}
		
		/**
		 * Returns the resulting state for the success message.
		 * @return string
		 */
		protected function getResultDescription(): string {
			return "visible to the optimizer";
		}
	}
