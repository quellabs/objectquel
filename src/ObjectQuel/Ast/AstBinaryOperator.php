<?php

	namespace Quellabs\ObjectQuel\ObjectQuel\Ast;

	/**
	 * Class AstBinaryOperator
	 *
	 * Represents AND/OR logical expression in the AST (Abstract Syntax Tree).
	 */
	class AstBinaryOperator extends AstBinaryNode {

		/**
		 * Updates the operator
		 * @param string $operator
		 * @return void
		 */
		public function setOperator(string $operator): void {
			$this->operator = $operator;
		}

		/**
		 * The return type of this node
		 * @return string|null
		 */
		public function getReturnType(): ?string {
			return "boolean";
		}
	}
