<?php
	
	namespace Quellabs\ObjectQuel\Serialization\Serializers;
	
	use Quellabs\ObjectQuel\EntityStore;
	use Quellabs\ObjectQuel\Exception\EntityResolutionException;
	
	class SQLSerializer extends Serializer {
		
		/**
		 * SQLSerializer constructor
		 * Initializes the required handlers and readers.
		 * @param EntityStore $entityStore
		 */
		public function __construct(EntityStore $entityStore) {
			parent::__construct($entityStore);
		}
		
		/**
		 * Extracts all values from the entity that are marked as Column.
		 * @param object $entity The entity from which the values must be extracted.
		 * @return array<string, mixed> An array with column names as keys and their values.
		 * @throws EntityResolutionException
		 */
		public function serialize(object $entity): array {
			// Serialize the data
			$serializedData = parent::serialize($entity);
			
			// Retrieve the entity's metadata
			$metadata = $this->entityStore->getMetadata($entity);
			
			// Return updates data
			return array_combine(array_values($metadata->columnMap), array_values($serializedData));
		}
		
		/**
		 * Injects the given values into the entity.
		 * @param object $entity The entity into which the values must be injected.
		 * @param array<string, mixed> $values The values to be injected, with column names as keys.
		 * @return void
		 * @throws EntityResolutionException
		 */
		public function deserialize(object $entity, array $values): void {
			// Retrieve the entity's metadata
			$metadata = $this->entityStore->getMetadata($entity);
			
			// The parent expects property names; a column without a value is left alone
			$propertyValues = [];
			
			foreach ($metadata->columnMap as $property => $column) {
				if (array_key_exists($column, $values)) {
					$propertyValues[$property] = $values[$column];
				}
			}
			
			parent::deserialize($entity, $propertyValues);
		}
	}