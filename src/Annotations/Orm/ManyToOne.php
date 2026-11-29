<?php
	
	namespace Quellabs\ObjectQuel\Annotations\Orm;
	
	/**
	 * @Annotation
	 * Defines the ManyToOne class that describes the relationship between entities.
	 * A null referencedColumn falls back to the target's primary key.
	 */
	#[\Attribute(\Attribute::TARGET_PROPERTY)]
	class ManyToOne extends AbstractToOneRelation {
		
		/**
		 * Returns the annotation name used in validation error messages.
		 * @return string
		 */
		protected function getAnnotationName(): string {
			return 'ManyToOne';
		}
	}
