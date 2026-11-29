<?php

	namespace Quellabs\ObjectQuel\ObjectQuel\Ast;

	/**
	 * Class AstExpression
	 *
	 * Represents a general expression node in the AST (Abstract Syntax Tree).
	 */
	class AstExpression extends AstBinaryNode {

		/**
		 * The return type of this node
		 * @return string|null
		 */
		public function getReturnType(): ?string {
			return "boolean";
		}
	}
