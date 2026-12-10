<?php

	namespace Quellabs\ObjectQuel\Persistence;

	use Quellabs\ObjectQuel\Annotations\Orm\Cascade;
	use Quellabs\ObjectQuel\EntityManager;
	use Quellabs\ObjectQuel\EntityStore;
	use Quellabs\ObjectQuel\Exception\EntityResolutionException;
	use Quellabs\ObjectQuel\Exception\QuelException;
	use Quellabs\ObjectQuel\Metadata\EntityMetadataRecord;
	use Quellabs\ObjectQuel\Metadata\RelationColumnMapping;
	use Quellabs\ObjectQuel\OrmException;
	use Quellabs\ObjectQuel\ReflectionManagement\PropertyHandler;
	use Quellabs\ObjectQuel\UnitOfWork;

	/**
	 * Removes and restores entities together with their Cascade(remove) dependents.
	 */
	class CascadeHandler {

		/** @var EntityManager Finds the dependents */
		private EntityManager $entityManager;

		/** @var UnitOfWork Keeps the removal list */
		private UnitOfWork $unitOfWork;

		/** @var EntityStore Holds the entity metadata */
		private EntityStore $entityStore;

		/** @var PropertyHandler Reads and writes entity properties */
		private PropertyHandler $propertyHandler;

		/**
		 * CascadeHandler constructor
		 * @param EntityManager $entityManager
		 */
		public function __construct(EntityManager $entityManager) {
			$this->entityManager = $entityManager;
			$this->unitOfWork = $entityManager->getUnitOfWork();
			$this->entityStore = $entityManager->getEntityStore();
			$this->propertyHandler = $this->unitOfWork->getPropertyHandler();
		}

		/**
		 * Schedules an entity and its dependents for deletion.
		 * @param object $entity The entity to schedule for deletion
		 * @param bool $hardDelete When true, forces a real DELETE even if the entity is soft-deletable
		 * @return void
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		public function remove(object $entity, bool $hardDelete = false): void {
			// Schedule the entity first, so a circular reference ends here
			if (!$this->unitOfWork->scheduleForDelete($entity, $hardDelete)) {
				return;
			}

			// An entity with no soft-delete column always ends up really deleted.
			$metadata = $this->entityStore->getMetadata($entity);
			$effectiveHardDelete = $hardDelete || !$metadata->hasSoftDelete();

			$this->executeCascadingDeletions($entity, $effectiveHardDelete);
		}

		/**
		 * Reverts a soft delete on $entity and cascade-restores any currently
		 * soft-deleted Cascade(remove) dependent, written on the next commit().
		 * @param object $entity
		 * @return void
		 * @throws EntityResolutionException
		 * @throws OrmException If $entity has no soft-delete column
		 */
		public function restore(object $entity): void {
			$this->restoreEntityAndCascade($entity, []);
		}

		/**
		 * @param object $entity
		 * @param array<string, true> $visited Guards against infinite recursion via circular cascade references
		 * @return void
		 * @throws EntityResolutionException
		 * @throws OrmException
		 */
		private function restoreEntityAndCascade(object $entity, array $visited): void {
			$hash = spl_object_hash($entity);

			if (isset($visited[$hash])) {
				return;
			}

			$visited[$hash] = true;

			$metadata = $this->entityStore->getMetadata($entity);

			if (!$metadata->hasSoftDelete()) {
				throw new OrmException(sprintf('%s has no @SoftDelete column to restore', $metadata->className));
			}

			$activeValue = $this->softDeleteActiveValue($metadata);

			// Non-null here: hasSoftDelete() confirmed softDeleteProperty is set.
			$softDeleteProperty = $metadata->softDeleteProperty ?? throw new \LogicException('restore() called on entity without @SoftDelete');

			$this->propertyHandler->set($entity, $softDeleteProperty, $activeValue);

			$this->executeCascadingRestores($entity, $visited);
		}

		/**
		 * The "active" value for a recognised soft-delete column type (null/datetime, false/boolean).
		 * @param EntityMetadataRecord $metadata
		 * @return mixed
		 * @throws OrmException If the column type isn't 'datetime' or 'boolean'
		 */
		private function softDeleteActiveValue(EntityMetadataRecord $metadata): mixed {
			return match ($metadata->softDeleteColumnType) {
				'datetime' => null,
				'boolean'  => false,
				default    => throw new OrmException(sprintf(
					"%s's @SoftDelete column type '%s' is not supported",
					$metadata->className,
					$metadata->softDeleteColumnType
				)),
			};
		}

		/**
		 * Walks the same Cascade(remove) relation graph as
		 * executeCascadingDeletions(), restoring any dependent that is
		 * currently soft-deleted.
		 * @param object $entity The entity just restored
		 * @param array<string, true> $visited
		 * @return void
		 * @throws EntityResolutionException|QuelException
		 */
		private function executeCascadingRestores(object $entity, array $visited): void {
			$normalizedClass = $this->entityStore->normalizeEntityClass($entity);
			$dependentEntityClasses = $this->entityStore->getDependentEntities($entity);

			foreach ($dependentEntityClasses as $dependentEntityClass) {
				$this->handleDependentEntityClassForRestore($dependentEntityClass, $normalizedClass, $entity, $visited);
			}
		}

		/**
		 * @param class-string $dependentEntityClass
		 * @param string $normalizedClass
		 * @param object $entity
		 * @param array<string, true> $visited
		 * @return void
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		private function handleDependentEntityClassForRestore(string $dependentEntityClass, string $normalizedClass, object $entity, array $visited): void {
			$metadata = $this->entityStore->getMetadata($dependentEntityClass);

			// Only a soft-deletable dependent can have anything to restore.
			if (!$metadata->hasSoftDelete()) {
				return;
			}

			$manyToOneDependencies = $metadata->getManyToOneDependencies();
			$oneToOneDependencies = $metadata->getOneToOneDependencies();

			foreach (array_merge($manyToOneDependencies, $oneToOneDependencies) as $property => $annotation) {
				if ($this->entityStore->normalizeEntityClass($annotation->getTargetEntity()) !== $normalizedClass) {
					continue;
				}

				$cascadeInfo = $metadata->getCascade($property);

				if (!$cascadeInfo || !$this->shouldCascadeRemove($cascadeInfo)) {
					continue;
				}

				$mapping = $metadata->getRelationColumnMapping($property);

				if ($mapping === null) {
					throw new \LogicException("No resolved column mapping for relation '{$property}' on '{$dependentEntityClass}'.");
				}

				$this->cascadeRestoreDependentObjects($dependentEntityClass, $mapping, $entity, $metadata, $visited);
			}
		}

		/**
		 * Finds every dependent row referencing $parentEntity and restores the ones currently soft-deleted.
		 * @param class-string $dependentEntityClass
		 * @param RelationColumnMapping $mapping
		 * @param object $parentEntity
		 * @param EntityMetadataRecord $dependentMetadata
		 * @param array<string, true> $visited
		 * @return void
		 * @throws EntityResolutionException|QuelException
		 */
		private function cascadeRestoreDependentObjects(string $dependentEntityClass, RelationColumnMapping $mapping, object $parentEntity, EntityMetadataRecord $dependentMetadata, array $visited): void {
			// Unrecognised column type — skip rather than break an unrelated restore().
			if (!in_array($dependentMetadata->softDeleteColumnType, ['datetime', 'boolean'], true)) {
				return;
			}

			// Build one criterion per relation pair, keyed by the dependent entity's own
			// local (FK) property name. A parent whose identity isn't fully known (never
			// persisted, or only partially resolved) has no rows in the database that could
			// reference it — querying with an incomplete criteria set would risk matching
			// unrelated rows, so this never issues a query in that case.
			$criteria = [];

			foreach ($mapping->pairs as $pair) {
				$value = $this->propertyHandler->get($parentEntity, $pair->targetProperty);

				if ($value === null) {
					return;
				}

				$criteria[$pair->localProperty] = $value;
			}

			// ignoreSoftDelete: the rows being looked for are the ones marked deleted.
			$dependentObjects = $this->entityManager->findBy($dependentEntityClass, $criteria, null, ignoreSoftDelete: true);

			$softDeleteProperty = $dependentMetadata->softDeleteProperty ?? throw new \LogicException('cascadeRestoreDependentObjects called on entity without @SoftDelete');
			$activeValue = $this->softDeleteActiveValue($dependentMetadata);

			foreach ($dependentObjects as $dependentObject) {
				if ($this->propertyHandler->get($dependentObject, $softDeleteProperty) !== $activeValue) {
					$this->restoreEntityAndCascade($dependentObject, $visited);
				}
			}
		}

		/**
		 * Process cascading deletions for dependent entities.
		 * When an entity is deleted, this method ensures that all dependent entities
		 * with cascade delete configurations are also properly marked for deletion.
		 * This maintains referential integrity in the database by removing child records
		 * that would otherwise become orphaned.
		 * @param object $entity The parent entity being deleted
		 * @param bool $parentEffectiveHardDelete Whether $entity is actually being removed, or merely soft-deleted
		 * @return void
		 * @throws EntityResolutionException|QuelException
		 */
		private function executeCascadingDeletions(object $entity, bool $parentEffectiveHardDelete): void {
			// Normalize the entity class name to ensure consistent format
			// Normalization handles variations in namespace notation
			$normalizedClass = $this->entityStore->normalizeEntityClass($entity);

			// Retrieve all entity classes that depend on this entity
			// These are entities that have relationships annotated with cascade="remove"
			// or similar configurations that indicate cascading deletes
			$dependentEntityClasses = $this->entityStore->getDependentEntities($entity);

			// Process each dependent entity class to find and mark instances for deletion
			foreach ($dependentEntityClasses as $dependentEntityClass) {
				$this->handleDependentEntityClass($dependentEntityClass, $normalizedClass, $entity, $parentEffectiveHardDelete);
			}
		}

		/**
		 * Process a specific dependent entity class for cascading deletion.
		 * This method examines relationships from the dependent entity to the parent,
		 * checks for cascade configurations, and marks appropriate instances for deletion.
		 * @param class-string $dependentEntityClass The fully qualified class name of the dependent entity type
		 * @param string $normalizedClass The normalized class name of the parent entity being deleted
		 * @param object $entity The parent entity object instance being deleted
		 * @param bool $parentEffectiveHardDelete Whether the parent is actually being removed, or merely soft-deleted
		 * @return void
		 * @throws EntityResolutionException
		 * @throws QuelException
		 */
		private function handleDependentEntityClass(string $dependentEntityClass, string $normalizedClass, object $entity, bool $parentEffectiveHardDelete): void {
			// Fetch metadata for this entity
			$metadata = $this->entityStore->getMetadata($dependentEntityClass);
			
			// Retrieve all ManyToOne relationships defined in the dependent entity class
			// These are relationships where the dependent entity has a foreign key to some parent
			$manyToOneDependencies = $metadata->getManyToOneDependencies();
			
			// Retrieve all OneToOne relationships defined in the dependent entity class
			// These are one-to-one associations between entities. Cascade-remove is
			// driven purely by the Cascade annotation below, exactly like ManyToOne —
			// 'referencedColumn' only affects bidirectional setter sync codegen, so
			// filtering on it here would silently skip cascade-remove for a
			// unidirectional OneToOne that explicitly declares Cascade(remove).
			$oneToOneDependencies = $metadata->getOneToOneDependencies();

			// Process both ManyToOne and OneToOne relationships together
			foreach (array_merge($manyToOneDependencies, $oneToOneDependencies) as $property => $annotation) {
				// Skip if this relationship doesn't point to our parent entity class
				// This ensures we only process relationships relevant to the deleted entity
				if ($this->entityStore->normalizeEntityClass($annotation->getTargetEntity()) !== $normalizedClass) {
					continue;
				}

				// Get cascade configuration information for this relationship
				// This tells us how changes to the parent should propagate to dependents
				$cascadeInfo = $metadata->getCascade($property);

				// Skip if no cascade configuration exists or if cascade remove isn't enabled
				// Not all relationships should trigger cascading deletions
				if (!$cascadeInfo || !$this->shouldCascadeRemove($cascadeInfo)) {
					continue;
				}

				// Resolved column pairs for this relation — one pair for a singular FK,
				// one pair per array position for a composite one.
				$mapping = $metadata->getRelationColumnMapping($property);

				if ($mapping === null) {
					throw new \LogicException("No resolved column mapping for relation '{$property}' on '{$dependentEntityClass}'.");
				}

				// If we reach here, this relationship should trigger cascading deletion
				// Find and mark for deletion all dependent objects that reference this parent
				$this->cascadeDeleteDependentObjects(
					$dependentEntityClass,             // The class of dependent objects to search for
					$property,                         // The object-reference property, e.g. "customer"
					$mapping,                           // Resolved local/target column pairs for this relation
					$entity,                            // The parent entity being deleted
					$parentEffectiveHardDelete
				);
			}
		}

		/**
		 * Find and schedule deletion of dependent objects
		 * @param class-string $dependentEntityClass Class name of dependent entity
		 * @param string $relationProperty Object-reference property holding the parent, e.g. "customer"
		 * @param RelationColumnMapping $mapping Resolved local/target column pairs for this relation
		 * @param object $parentEntity The parent entity object
		 * @param bool $parentEffectiveHardDelete Whether the parent is actually being removed, or merely soft-deleted
		 * @return void
		 * @throws EntityResolutionException|QuelException
		 */
		private function cascadeDeleteDependentObjects(string $dependentEntityClass, string $relationProperty, RelationColumnMapping $mapping, object $parentEntity, bool $parentEffectiveHardDelete): void {
			// Schedule any managed, not-yet-persisted dependents first. These
			// can never be found by the DB-driven lookup below — they don't
			// exist in the database yet — but without this they'd still get
			// inserted afterward, pointing at a parent row that's about to
			// be removed.
			$this->cascadeDeleteUnpersistedDependents($dependentEntityClass, $relationProperty, $parentEntity, $parentEffectiveHardDelete);

			// A dependent with no soft-delete column is left untouched while the
			// parent is only soft-deleted; it must follow for real once the parent is.
			$dependentMetadata = $this->entityStore->getMetadata($dependentEntityClass);

			if (!$parentEffectiveHardDelete && !$dependentMetadata->hasSoftDelete()) {
				return;
			}

			// Build one criterion per relation pair, keyed by the dependent entity's own
			// local (FK) property name, reading each value straight off the parent object
			// rather than through getIdentifiers() — covers a singular relation targeting
			// a non-PK property too, not just the parent's own primary key.
			//
			// A parent that was never persisted, or whose identity is only partially
			// resolved, has no complete row in the database that could match — querying
			// with an incomplete criteria set would risk matching unrelated rows whose FK
			// columns happen to be genuinely NULL rather than rows that actually reference
			// this parent, so this never issues a query in that case.
			$criteria = [];

			foreach ($mapping->pairs as $pair) {
				$value = $this->propertyHandler->get($parentEntity, $pair->targetProperty);

				if ($value === null) {
					return;
				}

				$criteria[$pair->localProperty] = $value;
			}

			// Query the entity manager to find all dependent objects
			// that have a foreign key relationship to the parent entity
			$dependentObjects = $this->entityManager->findBy($dependentEntityClass, $criteria);

			// Iterate through each found dependent object and mark it for deletion
			// This doesn't immediately delete the objects, but schedules them for deletion
			// when the entity manager flushes changes to the database
			foreach ($dependentObjects as $dependentObject) {
				$this->remove($dependentObject, $parentEffectiveHardDelete);
			}
		}

		/**
		 * Schedules for deletion any managed, not-yet-persisted (New) instances
		 * of $dependentEntityClass whose $relationProperty still holds a direct
		 * reference to $parentEntity. Covers the gap the DB-driven lookup in
		 * cascadeDeleteDependentObjects() can't: an entity that was persist()ed
		 * in this same unit of work but never flushed has no row in the
		 * database yet, so it would otherwise slip through cascade-remove and
		 * get inserted afterward pointing at a parent that no longer exists.
		 * @param class-string $dependentEntityClass Class name of dependent entity
		 * @param string $relationProperty Object-reference property holding the parent, e.g. "customer"
		 * @param object $parentEntity The parent entity object
		 * @param bool $parentEffectiveHardDelete Whether the parent is actually being removed, or merely soft-deleted
		 * @return void
		 * @throws EntityResolutionException
		 */
		private function cascadeDeleteUnpersistedDependents(string $dependentEntityClass, string $relationProperty, object $parentEntity, bool $parentEffectiveHardDelete): void {
			// See cascadeDeleteDependentObjects(): same soft-delete exemption applies here.
			$dependentMetadata = $this->entityStore->getMetadata($dependentEntityClass);

			if (!$parentEffectiveHardDelete && !$dependentMetadata->hasSoftDelete()) {
				return;
			}

			foreach ($this->unitOfWork->getNewEntities($dependentEntityClass) as $candidate) {
				if ($this->propertyHandler->get($candidate, $relationProperty) === $parentEntity) {
					$this->remove($candidate, $parentEffectiveHardDelete);
				}
			}
		}

		/**
		 * Determines if cascading removal should be performed
		 * @param Cascade $cascadeAnnotation The cascade annotation object
		 * @return bool True if cascading removal should be performed
		 */
		private function shouldCascadeRemove(Cascade $cascadeAnnotation): bool {
			return in_array('remove', $cascadeAnnotation->getOperations());
		}
	}
