<?php

	namespace Quellabs\ObjectQuel\ObjectQuel\Ast;

	/**
	 * An `add foreign key (col {, col}) references Table (col {, col})
	 * [on delete action] [on update action]` sub-operation inside `alter
	 * Name (...)` — compiled directly by QuelToSQLAlter, unlike `add
	 * index` (AstAlterAddIndex), which is sugar assembled into a separate
	 * AstCreateIndex statement. There's no equivalent lifecycle to delegate
	 * to here.
	 *
	 * AlterTableExecutor resolves an omitted referenced column list before compiling.
	 */
	class AstAlterAddForeignKey extends AstForeignKeyDefinition implements AstAlterOperation {
	}
