<?php
	
	namespace Quellabs\ObjectQuel\Annotations\Orm;
	
	/**
	 * @Annotation
	 * Defines an owning-side OneToOne relationship between entities.
	 *
	 * This annotation is used exclusively on the owning side — the entity that holds
	 * the foreign key column. The non-owning side is declared with @InverseOf, which
	 * is a hydration instruction only and does not participate in join generation.
	 * referencedColumn is required on this owning-side annotation.
	 */
	#[\Attribute(\Attribute::TARGET_PROPERTY)]
	class OneToOne extends AbstractToOneRelation {
		
		/**
		 * Returns the annotation name used in validation error messages.
		 * @return string
		 */
		protected function getAnnotationName(): string {
			return 'OneToOne';
		}
	}
