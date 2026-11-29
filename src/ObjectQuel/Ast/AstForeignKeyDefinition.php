<?php

	namespace Quellabs\ObjectQuel\ObjectQuel\Ast;

	/**
	 * Shared `(col {, col}) references Table (col {, col}) [on delete action]
	 * [on update action]` shape of the `create` and `alter ... add` foreign key forms.
	 *
	 * $columns and $referencedColumns are ordered, positionally paired lists of
	 * equal length once $referencedColumns is resolved. $referencedColumns is null
	 * when `references Table` omitted its column list; the executor resolves it via
	 * withReferencedColumns() before compiling. No name field: the constraint name
	 * is always derived (ForeignKeyConstraintNamer), never author-supplied.
	 */
	abstract class AstForeignKeyDefinition extends Ast {

		/** @var list<string> Ordered local columns */
		private array $columns;

		/** @var string Referenced table */
		private string $referencedTable;

		/** @var ?list<string> Ordered referenced columns, null when not yet resolved */
		private ?array $referencedColumns;

		/** @var string ON DELETE action */
		private string $onDelete;

		/** @var string ON UPDATE action */
		private string $onUpdate;

		/**
		 * Initializes this AST node.
		 * @param list<string> $columns
		 * @param string $referencedTable
		 * @param ?list<string> $referencedColumns
		 * @param string $onDelete
		 * @param string $onUpdate
		 * @return void
		 */
		public function __construct(array $columns, string $referencedTable, ?array $referencedColumns, string $onDelete, string $onUpdate) {
			$this->columns = $columns;
			$this->referencedTable = $referencedTable;
			$this->referencedColumns = $referencedColumns;
			$this->onDelete = $onDelete;
			$this->onUpdate = $onUpdate;
		}

		/**
		 * Returns the ordered local columns.
		 * @return list<string>
		 */
		public function getColumns(): array {
			return $this->columns;
		}

		/**
		 * Returns the referenced table.
		 * @return string
		 */
		public function getReferencedTable(): string {
			return $this->referencedTable;
		}

		/**
		 * Returns the ordered referenced columns, positionally paired with getColumns().
		 * @return ?list<string>
		 */
		public function getReferencedColumns(): ?array {
			return $this->referencedColumns;
		}

		/**
		 * Returns the foreign key ON DELETE action.
		 * @return string
		 */
		public function getOnDelete(): string {
			return $this->onDelete;
		}

		/**
		 * Returns the foreign key ON UPDATE action.
		 * @return string
		 */
		public function getOnUpdate(): string {
			return $this->onUpdate;
		}

		/**
		 * Returns a clone with $referencedColumns resolved.
		 * @param list<string> $referencedColumns
		 * @return static
		 */
		public function withReferencedColumns(array $referencedColumns): static {
			// @phpstan-ignore-next-line new.static
			$clone = new static($this->columns, $this->referencedTable, $referencedColumns, $this->onDelete, $this->onUpdate);
			$clone->setParent($this->getParent());
			return $clone;
		}

		/**
		 * Returns a deep clone of this node.
		 * @return static
		 */
		public function deepClone(): static {
			// @phpstan-ignore-next-line new.static
			$clone = new static($this->columns, $this->referencedTable, $this->referencedColumns, $this->onDelete, $this->onUpdate);
			$clone->setParent($this->getParent());
			return $clone;
		}
	}
