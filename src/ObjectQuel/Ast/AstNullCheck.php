<?php

	namespace Quellabs\ObjectQuel\ObjectQuel\Ast;

	use Quellabs\ObjectQuel\ObjectQuel\AstInterface;
	use Quellabs\ObjectQuel\ObjectQuel\AstVisitorInterface;

	/**
	 * Shared shape of the boolean NULL / NOT NULL checks around a single expression.
	 */
	abstract class AstNullCheck extends Ast implements NodeSingleExpression, NodeConditionWrapper {

		/** @var AstInterface The expression being checked */
		protected AstInterface $expression;

		/**
		 * Stores the checked expression and adopts it as a child.
		 * @param AstInterface $expression
		 */
		public function __construct(AstInterface $expression) {
			$this->expression = $expression;
			$this->expression->setParent($this);
		}

		/**
		 * Accept a visitor to perform operations on this node.
		 * @param AstVisitorInterface $visitor The visitor to accept.
		 * @return void
		 */
		public function accept(AstVisitorInterface $visitor): void {
			parent::accept($visitor);
			$this->expression->accept($visitor);
		}

		/**
		 * Get the checked expression
		 * @return AstInterface
		 */
		public function getExpression(): AstInterface {
			return $this->expression;
		}

		/**
		 * Set the checked expression
		 * @param AstInterface $ast
		 * @return void
		 */
		public function setExpression(AstInterface $ast): void {
			$this->expression = $ast;
		}

		/**
		 * Returns the return type of this node
		 * @return string|null
		 */
		public function getReturnType(): ?string {
			return "boolean";
		}

		/**
		 * Clone this node
		 * @return static
		 */
		public function deepClone(): static {
			// Clone the identifier
			$clonedIdentifier = $this->getExpression()->deepClone();

			// Return cloned node
			// @phpstan-ignore-next-line new.static
			return new static($clonedIdentifier);
		}
	}
