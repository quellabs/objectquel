<?php

	namespace Quellabs\ObjectQuel\ObjectQuel\Ast;

	use Quellabs\ObjectQuel\ObjectQuel\AstInterface;
	use Quellabs\ObjectQuel\ObjectQuel\AstVisitorInterface;

	/**
	 * Shared shape of the boolean is_*() functions that test a single value.
	 */
	abstract class AstValuePredicate extends Ast implements NodeFunction {

		/** @var AstInterface The value or string to check */
		protected AstInterface $identifierOrString;

		/**
		 * Stores the tested value and adopts it as a child.
		 * @param AstInterface $identifierOrString
		 */
		public function __construct(AstInterface $identifierOrString) {
			$this->identifierOrString = $identifierOrString;
			$this->identifierOrString->setParent($this);
		}

		/**
		 * Accept the visitor
		 * @param AstVisitorInterface $visitor
		 * @return void
		 */
		public function accept(AstVisitorInterface $visitor): void {
			parent::accept($visitor);
			$this->identifierOrString->accept($visitor);
		}

		/**
		 * Returns the tested value.
		 * @return AstInterface
		 */
		public function getValue(): AstInterface {
			return $this->identifierOrString;
		}

		/**
		 * Sets a new value
		 * @param AstInterface $value
		 * @return void
		 */
		public function setValue(AstInterface $value): void {
			$this->identifierOrString = $value;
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
			$clonedIdentifier = $this->identifierOrString->deepClone();

			// Return cloned node
			// @phpstan-ignore-next-line new.static
			return new static($clonedIdentifier);
		}
	}
