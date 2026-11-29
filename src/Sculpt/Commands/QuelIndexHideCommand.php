<?php
	
	namespace Quellabs\ObjectQuel\Sculpt\Commands;
	
	/**
	 * QuelIndexHideCommand - Hides a database index from the query optimizer
	 *
	 * Marks an index as invisible (MySQL 8.0+) or ignored (MariaDB), so the
	 * optimizer will not use it when planning queries. The index continues to
	 * be maintained by the engine, making this a safe way to test index removal
	 * before committing to a DROP INDEX.
	 *
	 * Supported dialects: MySQL 8.0+, MariaDB.
	 */
	class QuelIndexHideCommand extends AbstractIndexVisibilityCommand {
		
		/**
		 * Returns the Sculpt command signature used to invoke this command.
		 * @return string
		 */
		public function getSignature(): string {
			return "quel:index-hide";
		}
		
		/**
		 * Returns a short one-line description shown in the command list.
		 * @return string
		 */
		public function getDescription(): string {
			return "Hides a database index from the query optimizer.";
		}
		
		/**
		 * Returns extended help text displayed when --help is passed.
		 * @return string
		 */
		public function getHelp(): string {
			return <<<HELP
DESCRIPTION:
    Hides a database index from the query optimizer without dropping it.

    The index continues to be maintained, so it can be made visible again with
    quel:index-show at any time. Use this to safely evaluate the impact of
    removing an index before committing to a permanent DROP INDEX.

USAGE:
    php sculpt quel:index-hide [entity] [index]

ARGUMENTS:
    entity    Optional entity class name. If omitted, you will be prompted.
    index     Optional index name. If omitted, you will be prompted.

EXAMPLES:
    php sculpt quel:index-hide User idx_email
    php sculpt quel:index-hide OrderLine idx_created_at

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
			return "hide";
		}
		
		/**
		 * Returns the resulting state for the success message.
		 * @return string
		 */
		protected function getResultDescription(): string {
			return "hidden from the optimizer";
		}
	}
