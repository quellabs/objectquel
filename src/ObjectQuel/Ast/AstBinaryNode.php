<?php

	namespace Quellabs\ObjectQuel\ObjectQuel\Ast;

	use Quellabs\ObjectQuel\ObjectQuel\AstInterface;
	use Quellabs\ObjectQuel\ObjectQuel\AstVisitorInterface;

	/**
	 * Shared storage, traversal and cloning for nodes with a left operand, a right operand and an operator.
	 */
	abstract class AstBinaryNode extends Ast implements NodeBinary {

		/** @var AstInterface The left-hand operand */
		protected AstInterface $left;

		/** @var AstInterface The right-hand operand */
		protected AstInterface $right;

		/** @var string The operator */
		protected string $operator;

		/**
		 * Stores both operands and the operator, and adopts both operands as children.
		 * @param AstInterface $left     The left-hand operand.
		 * @param AstInterface $right    The right-hand operand.
		 * @param string       $operator The operator.
		 */
		public function __construct(AstInterface $left, AstInterface $right, string $operator) {
			$this->left = $left;
			$this->right = $right;
			$this->operator = $operator;

			$this->left->setParent($this);
			$this->right->setParent($this);
		}

		/**
		 * Accept a visitor to perform operations on this node and both operands.
		 * @param AstVisitorInterface $visitor The visitor to accept.
		 * @return void
		 */
		public function accept(AstVisitorInterface $visitor): void {
			parent::accept($visitor);
			$this->left->accept($visitor);
			$this->right->accept($visitor);
		}

		/**
		 * Get the operator used in this expression.
		 * @return string The operator.
		 */
		public function getOperator(): string {
			return $this->operator;
		}

		/**
		 * Get the left-hand operand of this expression.
		 * @return AstInterface The left operand.
		 */
		public function getLeft(): AstInterface {
			return $this->left;
		}

		/**
		 * Updates the left side with a new AST
		 * @param AstInterface $ast
		 * @return void
		 */
		public function setLeft(AstInterface $ast): void {
			$this->left = $ast;
		}

		/**
		 * Get the right-hand operand of this expression.
		 * @return AstInterface The right operand.
		 */
		public function getRight(): AstInterface {
			return $this->right;
		}

		/**
		 * Updates the right side with a new AST
		 * @param AstInterface $ast
		 * @return void
		 */
		public function setRight(AstInterface $ast): void {
			$this->right = $ast;
		}

		/**
		 * Returns a deep clone of this node.
		 * @return static
		 */
		public function deepClone(): static {
			// Clone both operands
			$clonedLeft = $this->left->deepClone();
			$clonedRight = $this->right->deepClone();

			// Create new instance with cloned operands
			// Parent relationships are already set by the constructor
			// @phpstan-ignore-next-line new.static
			return new static($clonedLeft, $clonedRight, $this->operator);
		}
	}
