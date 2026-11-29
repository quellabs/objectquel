<?php

	namespace Quellabs\ObjectQuel\ObjectQuel\Ast;

	/**
	 * A `foreign key (col {, col}) references Table (col {, col}) [on
	 * delete action] [on update action]` entry embedded in a `create Name
	 * (...)` statement's column list — compiled directly by
	 * QuelToSQLCreate as a trailing table constraint, unlike index entries
	 * (AstCreateTableIndex), which are sugar assembled into a separate
	 * AstCreateIndex statement. There's no equivalent lifecycle to delegate
	 * to here.
	 *
	 * $onDelete/$onUpdate are always resolved to one of RESTRICT/CASCADE/
	 * SET NULL/NO ACTION by the parser (Rules\ForeignKeyClause), defaulting
	 * to RESTRICT/NO ACTION when omitted — same defaults
	 * @Orm\ForeignKeyAction falls back to when absent.
	 *
	 * CreateTableExecutor resolves an omitted referenced column list before compiling.
	 */
	class AstCreateTableForeignKey extends AstForeignKeyDefinition {
	}
