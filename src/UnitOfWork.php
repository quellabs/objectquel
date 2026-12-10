<?php
	
	/*
	 * ╔═══════════════════════════════════════════════════════════════════════════════════════╗
	 * ║                                                                                       ║
	 * ║   ██████╗ ██████╗      ██╗███████╗ ██████╗████████╗ ██████╗ ██╗   ██╗███████╗██╗      ║
	 * ║  ██╔═══██╗██╔══██╗     ██║██╔════╝██╔════╝╚══██╔══╝██╔═══██╗██║   ██║██╔════╝██║      ║
	 * ║  ██║   ██║██████╔╝     ██║█████╗  ██║        ██║   ██║   ██║██║   ██║█████╗  ██║      ║
	 * ║  ██║   ██║██╔══██╗██   ██║██╔══╝  ██║        ██║   ██║▄▄ ██║██║   ██║██╔══╝  ██║      ║
	 * ║  ╚██████╔╝██████╔╝╚█████╔╝███████╗╚██████╗   ██║   ╚██████╔╝╚██████╔╝███████╗███████╗ ║
	 * ║   ╚═════╝ ╚═════╝  ╚════╝ ╚══════╝ ╚═════╝   ╚═╝    ╚══▀▀═╝  ╚═════╝ ╚══════╝╚══════╝ ║
	 * ║                                                                                       ║
	 * ║  ObjectQuel - Powerful Object-Relational Mapping built on the Data Mapper pattern     ║
	 * ║                                                                                       ║
	 * ║  Clean separation between entities and persistence logic with an intuitive,           ║
	 * ║  object-oriented query language. Powered by CakePHP's robust database foundation.     ║
	 * ║                                                                                       ║
	 * ╚═══════════════════════════════════════════════════════════════════════════════════════╝
	 */
	
	namespace Quellabs\ObjectQuel;
	
	use Quellabs\ObjectQuel\Annotations\Orm\Cascade;
	use Quellabs\ObjectQuel\Exception\QuelException;
	use Quellabs\ObjectQuel\Annotations\Orm\ManyToOne;
	use Quellabs\ObjectQuel\Annotations\Orm\OneToOne;
	use Quellabs\ObjectQuel\Capabilities\PlatformCapabilities;
	use Quellabs\ObjectQuel\Collections\EntityCollection;
	use Quellabs\ObjectQuel\DatabaseAdapter\DatabaseAdapter;
	use Quellabs\ObjectQuel\Exception\EntityNotFoundException;
	use Quellabs\ObjectQuel\Exception\EntityResolutionException;
	use Quellabs\ObjectQuel\Execution\Hydration\RelationshipLoader;
	use Quellabs\ObjectQuel\Metadata\EntityMetadataRecord;
	use Quellabs\ObjectQuel\Metadata\RelationColumnMapping;
	use Quellabs\ObjectQuel\ObjectQuel\Ast\AstRetrieve;
	use Quellabs\ObjectQuel\Persistence\DeletePersister;
	use Quellabs\ObjectQuel\Persistence\DeleteType;
	use Quellabs\ObjectQuel\Persistence\InsertPersister;
	use Quellabs\ObjectQuel\Persistence\UpdatePersister;
	use Quellabs\ObjectQuel\Persistence\VersionValueHandler;
	use Quellabs\ObjectQuel\PrimaryKeys\PrimaryKeyFactory;
	use Quellabs\ObjectQuel\ProxyGenerator\ProxyInterface;
	use Quellabs\ObjectQuel\ReflectionManagement\PropertyHandler;
	use Quellabs\ObjectQuel\Serialization\Serializers\Serializer;
	use Quellabs\ObjectQuel\Serialization\Serializers\SQLSerializer;
	use Quellabs\SignalHub\Signal;
	use Quellabs\SignalHub\SignalHub;
	
	class UnitOfWork {
		
		protected SignalHub $signalHub;
		protected EntityManager $entityManager;
		protected EntityStore $entityStore;
		protected PropertyHandler $propertyHandler;
		protected SQLSerializer $serializer;
		protected DatabaseAdapter $connection;
		protected PlatformCapabilities $platformCapabilities;
		protected EntityLifecycleManager $lifecycleManager;
		protected InsertPersister $insertPersister;
		protected UpdatePersister $updatePersister;
		protected DeletePersister $deletePersister;
		protected VersionValueHandler $versionValueHandler;
		
		/** @var array<string, array<string, object>> */
		protected array $entitiesByClass = [];
		
		/** @var array<string, array<string, string>> */
		protected array $indexByClass = [];
		
		/** @var \WeakMap<object, array<string, mixed>> */
		protected \WeakMap $entitySnapshots;
		
		/** @var \WeakMap<object, bool> Value is the $hardDelete flag passed to scheduleForDelete(). */
		protected \WeakMap $entityRemovalList;
		
		public Signal $signalPrePersist;
		public Signal $signalPostPersist;
		public Signal $signalPreUpdate;
		public Signal $signalPostUpdate;
		/** Emitted as (object $entity, DeleteType $deleteType) — see the Deleted case in flush(). */
		public Signal $signalPreDelete;
		/** Emitted as (object $entity, DeleteType $deleteType) — see the Deleted case in flush(). */
		public Signal $signalPostDelete;
		
		/**
		 * UnitOfWork constructor.
		 * @param EntityManager $entityManager
		 */
		public function __construct(EntityManager $entityManager) {
			$this->signalHub = $entityManager->getSignalHub();
			$this->connection = $entityManager->getConnection();
			$this->platformCapabilities = new PlatformCapabilities($this->connection);
			$this->entityManager = $entityManager;
			$this->entityStore = $entityManager->getEntityStore();
			$this->propertyHandler = new PropertyHandler();
			$this->serializer = new SQLSerializer($entityManager->getEntityStore());
			$this->entitySnapshots = new \WeakMap();
			$this->entityRemovalList = new \WeakMap();
			
			// Register the signals
			$this->signalPrePersist = new Signal('orm.prePersist');
			$this->signalPostPersist = new Signal('orm.postPersist');
			$this->signalPreUpdate = new Signal('orm.preUpdate');
			$this->signalPostUpdate = new Signal('orm.postUpdate');
			$this->signalPreDelete = new Signal('orm.preDelete');
			$this->signalPostDelete = new Signal('orm.postDelete');
			
			// Register the signals on the owning EntityManager's hub
			$this->signalHub->registerSignal($this->signalPrePersist);
			$this->signalHub->registerSignal($this->signalPostPersist);
			$this->signalHub->registerSignal($this->signalPreUpdate);
			$this->signalHub->registerSignal($this->signalPostUpdate);
			$this->signalHub->registerSignal($this->signalPreDelete);
			$this->signalHub->registerSignal($this->signalPostDelete);
			
			// Create the EntityLifecycleManager instance
			$this->lifecycleManager = new EntityLifecycleManager($this);
			
			// Instantiate persisters once for reuse across commits
			$primaryKeyFactory = new PrimaryKeyFactory();
			$this->versionValueHandler = new VersionValueHandler($this->connection, $this->entityStore, $this, $this->propertyHandler, $this->platformCapabilities);
			$this->insertPersister = new InsertPersister($this, $primaryKeyFactory);
			$this->updatePersister = new UpdatePersister($this);
			$this->deletePersister = new DeletePersister($this);
		}
		
		/**
		 * Returns the property handler object
		 * @return PropertyHandler
		 */
		public function getPropertyHandler(): PropertyHandler {
			return $this->propertyHandler;
		}
		
		/**
		 * Returns the entity manager object
		 * @return EntityManager
		 */
		public function getEntityManager(): EntityManager {
			return $this->entityManager;
		}
		
		/**
		 * Returns the entity store object
		 * @return EntityStore
		 */
		public function getEntityStore(): EntityStore {
			return $this->entityStore;
		}
		
		/**
		 * Returns the serializer
		 * @return SQLSerializer
		 */
		public function getSerializer(): SQLSerializer {
			return $this->serializer;
		}
		
		/**
		 * Returns the database adapter
		 * @return DatabaseAdapter
		 */
		public function getConnection(): DatabaseAdapter {
			return $this->connection;
		}
		
		/**
		 * Returns the platform capabilities instance, used to generate engine-
		 * appropriate SQL (e.g. the correct "current datetime" expression) instead
		 * of hardcoding MySQL-specific syntax in the persistence layer.
		 * @return PlatformCapabilities
		 */
		public function getPlatformCapabilities(): PlatformCapabilities {
			return $this->platformCapabilities;
		}
		
		/**
		 * Returns the shared VersionValueHandler instance
		 * Centralized here so InsertPersister and UpdatePersister don't each
		 * construct their own copy with duplicated dependency wiring
		 * @return VersionValueHandler
		 */
		public function getVersionValueHandler(): VersionValueHandler {
			return $this->versionValueHandler;
		}
		
		/**
		 * Find an entity based on its class and primary keys.
		 * @template T of object
		 * @param class-string<T> $entityType The type of entity being searched for.
		 * @param array<string, mixed> $primaryKeys The serialized primary key data of the entity
		 * @return object|null The found entity or null if it is not found.
		 * @throws EntityResolutionException
		 */
		public function findEntity(string $entityType, array $primaryKeys): ?object {
			// Normalize the entity name for dealing with proxies
			$normalizedEntityName = $this->getEntityStore()->normalizeEntityClass($entityType);

			// Check if the class exists in the entity store and return null if it doesn't
			if (empty($this->entitiesByClass[$normalizedEntityName])) {
				return null;
			}

			// Fetch the entity's metadata
			$metadata = $this->getEntityStore()->getMetadata($normalizedEntityName);

			// The index only ever stores complete identities (see indexEntityByIdentity()),
			// so a key that doesn't name every identifier property exactly once, or carries
			// a null component, can never match an indexed entry — some existing callers
			// (e.g. RelationshipLoader's single-column lazy lookup against a composite-PK
			// target) still pass such a partial key, and must keep getting "not found" here
			// rather than an exception; a complete-key validation error belongs to the
			// caller building that key, not to this lookup.
			if (
				in_array(null, $primaryKeys, true) ||
				array_diff($metadata->identifierKeys, array_keys($primaryKeys)) !== [] ||
				array_diff(array_keys($primaryKeys), $metadata->identifierKeys) !== []
			) {
				return null;
			}

			// Look up the object hash via the index, then return the entity
			$key = $metadata->resolveIdentityKey($primaryKeys);
			$hash = $this->indexByClass[$normalizedEntityName][$key] ?? null;
			return $hash !== null ? ($this->entitiesByClass[$normalizedEntityName][$hash] ?? null) : null;
		}

		/**
		 * Gets the original data of an entity. The original data is the data that was
		 * present at the time the entity was reconstituted from the database.
		 * @param object $entity
		 * @return array<string, mixed>|null
		 */
		public function getEntitySnapshot(object $entity): ?array {
			return $this->entitySnapshots[$entity] ?? null;
		}
		
		/**
		 * Adds an existing entity to the entity manager's identity map for tracking and change detection.
		 * This method is used for entities that already exist in the database but need to be managed.
		 * @param object $entity The entity object to persist and track.
		 * @return void
		 * @throws EntityResolutionException
		 */
		public function persistExisting(object $entity): void {
			// Check if the entity class is registered in the entity store
			// If not, it's not a valid entity and should be ignored
			if (!$this->getEntityStore()->exists($entity)) {
				return;
			}
			
			// Check if the entity is already being tracked in the identity map
			// If so, avoid duplicate tracking and exit early
			if ($this->isInIdentityMap($entity)) {
				return;
			}
			
			// Get the normalized class name of the entity to use as a key in the identity map
			// Normalization ensures consistent formatting regardless of namespace notation
			$class = $this->getEntityStore()->normalizeEntityClass($entity);
			
			// Generate a unique object identifier using PHP's built-in function
			// This hash serves as a consistent reference to this specific object instance
			$hash = spl_object_hash($entity);
			
			// Add the actual entity object to the identity map
			// This creates a two-way reference system: hash→entity and primaryKey→hash
			$this->entitiesByClass[$class][$hash] = $entity;

			// Index by primary key, if every component is already populated
			$this->indexEntityByIdentity($class, $entity, $hash);
			
			// Create a snapshot of the entity's current state by serializing it
			// This baseline is used later to detect changes when flush() is called
			/** @var array<string, mixed> $serialized */
			$serialized = $this->getSerializer()->serialize($entity);
			$this->entitySnapshots[$entity] = $serialized;
		}
		
		/**
		 * Adds a new entity to the entity manager's identity map for tracking before database insertion.
		 * This method is specifically for entities that don't yet exist in the database but will be created.
		 * @param object $entity The new entity object to persist.
		 * @return bool True if the entity was successfully added to the tracking system, false otherwise.
		 * @throws EntityResolutionException
		 */
		public function persistNew(object $entity): bool {
			// Check if the entity is already being tracked in the identity map
			// Prevents duplicate tracking of the same entity instance
			// Returns false because we can't add it as "new" if it's already managed
			if ($this->isInIdentityMap($entity)) {
				return false;
			}
			
			// Verify the entity's class is registered in the entity store as a valid entity type
			// This ensures we only track proper entity objects with appropriate metadata
			// Returns false for non-entity objects to prevent errors in persistence operations
			if (!$this->getEntityStore()->exists($entity)) {
				return false;
			}
			
			// Get the normalized class name to use as an index in the identity map
			// Normalization ensures consistent formatting regardless of how the class was referenced
			$class = $this->getEntityStore()->normalizeEntityClass($entity);
			
			// Generate a unique object identifier for this entity instance
			// This provides a consistent way to reference this specific object in memory
			$hash = spl_object_hash($entity);
			
			// Add the entity object to the identity map using its hash as the key
			// This registers the entity for tracking in the current unit of work
			$this->entitiesByClass[$class][$hash] = $entity;

			// Index by primary key only once every component is populated — a new
			// entity with an unassigned (e.g. not-yet-generated) component stays
			// reachable only by object hash until indexEntityByIdentity() is called
			// again with a complete key, in resetAfterCommit() after insert.
			$this->indexEntityByIdentity($class, $entity, $hash);

			// Return true to indicate successful registration of the new entity
			return true;
		}
		
		/**
		 * Processes and synchronizes all scheduled entities with the database.
		 * This includes starting a transaction, performing the necessary operations (insert, update, delete)
		 * based on the state of each entity, and committing the transaction. In case of an error,
		 * the transaction is rolled back and the error is forwarded.
		 * @param object|array<int, object>|null $entity
		 * @return void
		 * @throws OrmException if an error occurs during the database process.
		 */
		public function commit(object|array|null $entity = null): void {
			// Whether beginTrans() below actually ran. rollbackTrans() throws if
			// called without a matching beginTrans(), so the catch block must
			// only call it when a transaction was really started.
			$transactionStarted = false;

			try {
				// Process cascading persists first to ensure all related entities are managed
				$this->executeCascadingPersists();

				// Determine the list of entities to process
				if ($entity === null) {
					$sortedEntities = $this->scheduleEntitiesForPersistence();
				} elseif (is_array($entity)) {
					$sortedEntities = $entity;
				} else {
					$sortedEntities = [$entity];
				}

				if (!empty($sortedEntities)) {
					// Start a database transaction.
					$this->connection->beginTrans();
					$transactionStarted = true;

					// Determine the state of each entity and perform the corresponding action.
					$changed = [];
					$deleted = [];
					
					foreach ($sortedEntities as $entity) {
						// Fetch entity metadata
						$metadata = $this->getEntityStore()->getMetadata($entity);
						
						// Copy the primary keys from the parent entity to this entity, if available.
						// This only happens if the relationship is not self-referential.
						foreach($this->extractParentPrimaryKeyData($entity) as $parentEntity) {
							$this->propertyHandler->set($entity, $parentEntity["property"], $parentEntity["value"]);
						}
						
						// Perform the corresponding database operation based on the state of the entity.
						switch ($this->getEntityState($entity)) {
							case DirtyState::New:
								if ($metadata->isImmutable()) {
									throw new OrmException(
										"Cannot insert immutable entity " . get_class($entity)
									);
								}

								$changed[] = $entity; // Add entity to the changed list
								
								$this->signalPrePersist->emit($entity);
								$this->insertPersister->persist($entity); // Insert if the entity is new.
								$this->signalPostPersist->emit($entity);
								break;
							
							case DirtyState::Dirty:
								if ($metadata->isImmutable()) {
									throw new OrmException(
										"Cannot update immutable entity " . get_class($entity)
									);
								}
								
								$changed[] = $entity; // Add entity to the changed list
								
								$this->signalPreUpdate->emit($entity);
								$this->updatePersister->persist($entity); // Update if the entity has been modified.
								$this->signalPostUpdate->emit($entity);
								break;
							
							case DirtyState::Deleted:
								if ($metadata->isImmutable()) {
									throw new OrmException(
										"Cannot delete immutable entity " . get_class($entity)
									);
								}

								$deleted[] = $entity; // Add entity to the deleted list
								
								$hardDelete = $this->isEntityScheduledForHardDelete($entity);
								$deleteType = (!$hardDelete && $metadata->hasSoftDelete()) ? DeleteType::Soft : DeleteType::Hard;

								$this->signalPreDelete->emit($entity, $deleteType);
								$this->deletePersister->persist($entity, $hardDelete); // Delete if the entity is marked for deletion.
								$this->signalPostDelete->emit($entity, $deleteType);
								break;
						}
					}
					
					// Commit the transaction after successful processing.
					$this->connection->commitTrans();
					
					// Update the identity map and reset change tracking
					$this->resetAfterCommit($changed, $deleted);
				}
			} catch (\Throwable $e) {
				// Roll back the transaction if any error or exception occurs —
				// but only if one was actually started; see $transactionStarted above.
				if ($transactionStarted) {
					$this->connection->rollbackTrans();
				}

				// Wrap non-ORM exceptions for a consistent exception contract
				if (!$e instanceof OrmException) {
					throw new OrmException($e->getMessage(), (int) $e->getCode(), $e);
				}

				throw $e;
			}
		}
		
		/**
		 * Clear the entity map
		 * @return void
		 */
		public function clear(): void {
			$this->entitiesByClass = [];
			$this->indexByClass = [];
			$this->entitySnapshots = new \WeakMap();
			$this->entityRemovalList = new \WeakMap();
		}
		
		/**
		 * Detach an entity from the EntityManager.
		 * This will remove the entity from the identity map and stop tracking its changes.
		 * Detached entities are no longer managed, so their changes won't be persisted to the database.
		 * @param object $entity The entity object to detach from management.
		 * @return void
		 * @throws EntityResolutionException
		 */
		public function detach(object $entity): void {
			// Generate a unique identifier for the entity instance using PHP's built-in function
			// This hash is used as a key in various tracking collections
			$hash = spl_object_hash($entity);
			
			// Get the normalized class name of the entity for consistent identity map access
			// This handles potential differences in namespace notation
			$class = $this->getEntityStore()->normalizeEntityClass($entity);
			
			// Remove the entity from the entity store using its hash
			// This stops the entity from being included in any future persistence operations
			unset($this->entitiesByClass[$class][$hash]);
			
			// Search for this entity's hash in the primary key index
			// The index maps primary key strings to object hashes for quick lookups
			$index = array_search($hash, $this->indexByClass[$class] ?? [], true);
			
			// If found in the index, remove it to prevent the detached entity from being
			// retrieved via its primary key in future operations
			if ($index !== false) {
				unset($this->indexByClass[$class][$index]);
			}
			
			// Remove the entity's original data snapshot used for change detection
			// This effectively stops tracking any changes to the entity's properties
			unset($this->entitySnapshots[$entity]);
			
			// If the entity was previously scheduled for deletion, remove it from that list
			// This prevents it from being included in the next DELETE operation
			unset($this->entityRemovalList[$entity]);
		}
		
		/**
		 * Reloads a managed entity from the database, discarding its unflushed changes.
		 * @param object $entity
		 * @return void
		 * @throws EntityNotFoundException If the entity's row no longer exists
		 * @throws EntityResolutionException
		 * @throws OrmException If the entity is not managed, not yet inserted, or scheduled for removal
		 * @throws QuelException
		 */
		public function refresh(object $entity): void {
			$metadata = $this->entityStore->getMetadata($entity);
			
			// An unloaded proxy has nothing to discard: find() loads it in place.
			if ($entity instanceof ProxyInterface && !$entity->isInitialized() && $this->isInIdentityMap($entity)) {
				$primaryKey = array_filter($this->getIdentifiers($entity), static fn(mixed $value): bool => is_int($value) || is_string($value));
				$this->entityManager->findOrFail($metadata->className, $primaryKey);
				return;
			}
			
			$snapshot = $this->getEntitySnapshot($entity);
			
			if ($snapshot === null || !in_array($this->getEntityState($entity), [DirtyState::None, DirtyState::Dirty], true)) {
				throw new OrmException("Cannot refresh {$metadata->className}: it is not managed, not yet inserted, or scheduled for removal.");
			}
			
			$values = $this->fetchColumnValues($metadata, $snapshot);
			
			// Hydrate the same way a query does, so setters run and nulls are normalized.
			(new Serializer($this->entityStore))->deserialize($entity, $values);
			
			/** @var array<string, mixed> $serialized */
			$serialized = $this->getSerializer()->serialize($entity);
			$this->entitySnapshots[$entity] = $serialized;
			
			(new RelationshipLoader($this->entityManager, new AstRetrieve([], [], false)))->resetRelationships($entity);
		}
		
		/**
		 * Reads an entity's stored column values, ready for deserialization.
		 * @param EntityMetadataRecord $metadata
		 * @param array<string, mixed> $snapshot The entity's snapshot, which identifies its row
		 * @return array<string, mixed> Property name => value
		 * @throws EntityNotFoundException If the row no longer exists
		 * @throws QuelException
		 */
		private function fetchColumnValues(EntityMetadataRecord $metadata, array $snapshot): array {
			$projection = array_map(static fn(string $property): string => "main.{$property}", array_keys($metadata->columnMap));
			$conditions = [];
			$parameters = [];
			
			foreach ($metadata->identifierKeys as $index => $property) {
				$conditions[] = "main.{$property} = :pk{$index}";
				$parameters["pk{$index}"] = $snapshot[$metadata->getColumnNameOrFail($property)];
			}
			
			// Like find(), also matches a soft-deleted row.
			$rows = $this->entityManager->getAll(
				"@ignoreSoftDelete true\nrange of main is {$metadata->className}\n" .
				"retrieve (" . implode(', ', $projection) . ") where " . implode(' and ', $conditions),
				$parameters
			);
			
			if ($rows === []) {
				throw new EntityNotFoundException("Cannot refresh {$metadata->className}: its row no longer exists.");
			}
			
			$values = [];
			
			foreach (array_keys($metadata->columnMap) as $property) {
				$value = $rows[0]["main.{$property}"];
				$annotation = $metadata->getColumnAnnotation($property);
				
				// Queries return normalized values, while deserialization expects database values.
				if ($value !== null && $annotation !== null) {
					$value = $this->serializer->denormalizeValue($annotation, $value);
				}
				
				$values[$property] = $value;
			}
			
			return $values;
		}
		
		/**
		 * Adds an entity to the removal list and handles cascading delete operations
		 * @param object $entity The entity to schedule for deletion
		 * @param bool $hardDelete When true, forces a real DELETE even if the entity is soft-deletable
		 * @return void
		 * @throws EntityResolutionException
		 */
		public function scheduleForDelete(object $entity, bool $hardDelete = false): void {
			// Skip if already scheduled for deletion to prevent duplicate processing
			if ($this->isEntityScheduledForDeletion($entity)) {
				return;
			}

			// Mark entity for deletion first (prevents infinite recursion with circular references)
			$this->entityRemovalList[$entity] = $hardDelete;

			// An entity with no soft-delete column always ends up really deleted.
			$metadata = $this->entityStore->getMetadata($entity);
			$effectiveHardDelete = $hardDelete || !$metadata->hasSoftDelete();

			// Process dependent entities that should be cascade deleted
			$this->executeCascadingDeletions($entity, $effectiveHardDelete);
		}

		/**
		 * Whether $entity was scheduled for deletion with $hardDelete = true.
		 * @param object $entity
		 * @return bool
		 */
		private function isEntityScheduledForHardDelete(object $entity): bool {
			return $this->entityRemovalList[$entity] ?? false;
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
			$metadata = $this->getEntityStore()->getMetadata($dependentEntityClass);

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

				$cascadeInfo = $this->getCascadeInfo($dependentEntityClass, $property);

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
		 * Determines the state of an entity (e.g., new, modified, not managed, etc.).
		 * @param object $entity The entity whose state needs to be determined.
		 * @return int The state of the entity, represented as a constant from DirtyState.
		 * @throws EntityResolutionException
		 */
		private function getEntityState(object $entity): int {
			// Checks if the entity is not being managed.
			if (!$this->isInIdentityMap($entity)) {
				return DirtyState::NotManaged;
			}
			
			// Checks if the entity appears in the deleted list, if so, then the state is Deleted
			if ($this->isEntityScheduledForDeletion($entity)) {
				return DirtyState::Deleted;
			}
			
			// Checks if the entity is new based on the absence of original data.
			if (!isset($this->entitySnapshots[$entity])) {
				return DirtyState::New;
			}
			
			// Checks if the entity is new based on the absence of primary keys.
			if ($this->hasNullPrimaryKeys($entity)) {
				return DirtyState::New;
			}
			
			// Checks if the entity has been modified compared to the original data.
			if ($this->isEntityDirty($entity)) {
				return DirtyState::Dirty;
			}
			
			// If none of the above conditions are true, then the entity is not modified.
			return DirtyState::None;
		}
		
		/**
		 * Indexes $entity by its primary key, if and only if every identifier
		 * component already has a value. An entity with any unset composite
		 * component (e.g. awaiting a database-generated id) stays reachable only
		 * by object hash until this is called again with a complete key — see
		 * resetAfterCommit(), which does so once insert has populated it.
		 *
		 * Detects two distinct managed objects claiming the same complete
		 * identity and fails explicitly rather than silently overwriting the
		 * existing index entry, which would make the first object unreachable
		 * by primary key while still being tracked.
		 * @param string $class Normalized entity class name
		 * @param object $entity
		 * @param string $hash spl_object_hash($entity)
		 * @throws EntityResolutionException
		 */
		private function indexEntityByIdentity(string $class, object $entity, string $hash): void {
			$primaryKeys = $this->getIdentifiers($entity);

			if (in_array(null, $primaryKeys, true)) {
				return;
			}

			$metadata = $this->getEntityStore()->getMetadata($class);
			$key = $metadata->resolveIdentityKey($primaryKeys);
			$existingHash = $this->indexByClass[$class][$key] ?? null;

			if (
				$existingHash !== null &&
				$existingHash !== $hash &&
				isset($this->entitiesByClass[$class][$existingHash])
			) {
				$description = implode(', ', array_map(
					static fn($property, $value) => $property . '=' . (is_scalar($value) ? (string) $value : get_debug_type($value)),
					array_keys($primaryKeys),
					$primaryKeys
				));

				throw new EntityResolutionException(
					"Two distinct managed '{$class}' instances share the same identity ({$description})."
				);
			}

			$this->indexByClass[$class][$key] = $hash;
		}
		
		/**
		 * Returns true if the entity has no populated primary keys, false if it does.
		 * @param object $entity
		 * @return bool
		 * @throws EntityResolutionException
		 */
		private function hasNullPrimaryKeys(object $entity): bool {
			$metadata = $this->entityStore->getMetadata($entity);
			
			foreach ($metadata->identifierKeys as $primaryKey) {
				if ($this->propertyHandler->get($entity, $primaryKey) === null) {
					return true;
				}
			}
			
			return false;
		}
		
		/**
		 * Returns true if any of the entity columns changed, false if not.
		 * @param object $entity
		 * @return bool
		 * @throws EntityResolutionException
		 */
		private function isEntityDirty(object $entity): bool {
			// Retrieve the snapshot taken when the entity was loaded from the database
			$originalData = $this->getEntitySnapshot($entity);
			
			// No snapshot means the entity was never persisted, treat it as dirty
			if ($originalData === null) {
				return true;
			}
			
			// Serialize the current state of the entity for comparison
			$serializedEntity = $this->getSerializer()->serialize($entity);
			
			// Compare each current column value against the original snapshot
			// A single mismatch is enough to consider the entity dirty
			foreach ($serializedEntity as $key => $value) {
				if ($value !== ($originalData[$key] ?? null)) {
					return true;
				}
			}
			
			return false;
		}
		
		/**
		 * Checks if an entity is already scheduled for deletion
		 * @param object $entity The entity object
		 * @return bool
		 */
		private function isEntityScheduledForDeletion(object $entity): bool {
			return isset($this->entityRemovalList[$entity]);
		}
		
		/**
		 * Flattens the identity map while preserving unique keys.
		 * This method converts the nested identity map structure into a simple hash => entity mapping,
		 * which is useful for operations that need to iterate through all managed entities regardless of class.
		 * @return array<string, object> An associative array of entity object IDs to entity objects
		 */
		private function getFlattenedIdentityMap(): array {
			// Initialize the result array that will hold all entities
			// The result will be a flat map of hash => entity pairs
			$result = [];
			
			// Loop through each entity class and all stored entities
			foreach ($this->entitiesByClass as $entities) {
				foreach ($entities as $hash => $entity) {
					// Skip proxy objects that haven't been initialized yet
					// Uninitialized proxies are placeholders without complete entity data
					// Including them could lead to unexpected lazy-loading during operations
					if (($entity instanceof ProxyInterface) && !$entity->isInitialized()) {
						continue;
					}
					
					// Add the entity to our result using its object ID as the key
					// This preserves the unique mapping while flattening the structure
					$result[$hash] = $entity;
				}
			}
			
			// Return the flattened map of all actively managed entities
			// This can be used for operations that need to process all entities regardless of type
			return $result;
		}
		
		/**
		 * Sorts an array of entities based on their ManyToOne relationships.
		 * Uses topological sorting to ensure that 'parent' entities come first
		 * and 'child' entities later. This is necessary to maintain the integrity
		 * of database relationships when inserting or updating records.
		 *
		 * For example, if Entity B has a foreign key to Entity A, Entity A must be
		 * persisted first to have a valid ID for Entity B to reference.
		 *
		 * @return array<int, object> The sorted entities in the correct insertion/update order.
		 * @throws OrmException When a cycle is detected in the entity relations,
		 * @throws EntityResolutionException
		 * indicating an unresolvable dependency between entities (e.g., A depends on B, B depends on A).
		 */
		private function scheduleEntitiesForPersistence(): array {
			// Fetch the identity map as one linear list
			$flattenedIdentityMap = $this->getFlattenedIdentityMap();
			
			// Build the dependency graph by examining each entity's relationships.
			// $graph[hash] lists the entities that depend on it (children); $inDegree[hash]
			// counts how many parents it still needs processed first. Both default lazily
			// via ??= so every entity gets an entry even if it has no relationships at all.
			$graph = [];
			$inDegree = [];

			foreach ($flattenedIdentityMap as $hash => $entity) {
				$graph[$hash] ??= [];
				$inDegree[$hash] ??= 0;

				// Fetch metadata
				$metadata = $this->getEntityStore()->getMetadata($entity);

				// Get all ManyToOne relationships where this entity is the "many" side
				// These are dependencies where this entity depends on a parent entity
				$manyToOneParents = $metadata->getManyToOneDependencies();

				// Get all OneToOne relationships where this entity is the owning side.
				// All of them hold a real FK column needing a value — 'referencedColumn'
				// only affects bidirectional setter-sync codegen and has nothing to do
				// with whether this entity owns the FK, so a unidirectional OneToOne
				// (no referencedColumn) still needs parent-before-child ordering here
				// exactly like ManyToOne does. See extractParentPrimaryKeyData() and
				// handleDependentEntityClass() for the same reasoning.
				$oneToOneParents = $metadata->getOneToOneDependencies();

				// Process all parent dependencies (both ManyToOne and OneToOne)
				foreach (array_merge($manyToOneParents, $oneToOneParents) as $property => $annotation) {
					// Get the actual parent entity object from the current entity's property
					$parentEntity = $this->propertyHandler->get($entity, $property);

					// Skip if the relationship is not an object (no parent entity assigned)
					if (!is_object($parentEntity)) {
						continue;
					}

					// Skip if the parent is a proxy (lazy-loaded) that hasn't been initialized
					// Including uninitialized proxies could trigger unwanted database queries
					if (($parentEntity instanceof ProxyInterface) && !$parentEntity->isInitialized()) {
						continue;
					}

					// Get a unique identifier for the parent entity
					$parentId = spl_object_hash($parentEntity);

					// Skip parents outside this commit (already persisted and untouched, or
					// unmanaged and not cascaded) — checked against $flattenedIdentityMap
					// rather than $inDegree since, with the single-pass build above, a
					// parent visited later in iteration order wouldn't have an $inDegree
					// entry yet even though it is part of this commit.
					if (!isset($flattenedIdentityMap[$parentId])) {
						continue;
					}

					// Register the dependency in our graph:
					// 1. Add current entity as a dependent (child) of the parent
					// This means: "When processing parentId, we'll need to process hash afterwards"
					$graph[$parentId][] = $hash;

					// 2. Increment the dependency counter for the current entity
					// This means: "This entity depends on one more entity that must be processed first"
					$inDegree[$hash]++;
				}
			}
			
			// Begin topological sorting using Kahn's algorithm
			$queue = [];
			$result = [];
			
			// First, find all entities that have no dependencies (inDegree = 0)
			// These are "root" entities that can be safely processed first
			foreach ($inDegree as $id => $degree) {
				if ($degree === 0) {
					$queue[] = $id;
				}
			}
			
			// Process entities in dependency order
			while (!empty($queue)) {
				// Get the next entity that has no unresolved dependencies
				$current = array_shift($queue);
				
				// Add it to our sorted result
				$result[] = $current;
				
				// For each entity that depends on the current one
				foreach ($graph[$current] as $neighbor) {
					// Decrement its dependency counter since we've processed one of its dependencies
					$inDegree[$neighbor]--;
					
					// If all dependencies for this entity are now satisfied, add it to the processing queue
					if ($inDegree[$neighbor] === 0) {
						$queue[] = $neighbor;
					}
				}
			}
			
			// Detect circular dependencies by checking if we processed all entities
			// If the sorted result doesn't include all entities, there must be a cycle
			if (count($result) !== count($flattenedIdentityMap)) {
				throw new OrmException("There is a cycle in the entity relationships.");
			}
			
			// Convert the sorted list of entity IDs back to the actual entity objects
			// This maintains the correct dependency order for database operations
			return array_map(fn($id) => $flattenedIdentityMap[$id], $result);
		}
		
		/**
		 * Checks if a given entity is present in the identity map.
		 * @param object $entity The entity to check.
		 * @return bool Returns true if the entity is in the identity map, otherwise false.
		 * @throws EntityResolutionException
		 */
		private function isInIdentityMap(object $entity): bool {
			// Get the normalized class name of the entity.
			$normalizedEntityName = $this->getEntityStore()->normalizeEntityClass($entity);
			
			// Check if the object exists in the entity store using its unique hash.
			return isset($this->entitiesByClass[$normalizedEntityName][spl_object_hash($entity)]);
		}
		
		/**
		 * Update the tracking information
		 * @param array<int, object> $changed List of changed entities
		 * @param array<int, object> $deleted List of deleted entities
		 * @return void
		 * @throws EntityResolutionException
		 */
		private function resetAfterCommit(array $changed, array $deleted): void {
			foreach ($changed as $entity) {
				// Get the unique object identifier
				$hash = spl_object_hash($entity);
				
				// Get the normalized class name of the entity
				$class = $this->getEntityStore()->normalizeEntityClass($entity);
				
				// Add primary key to index cache for easy lookup — reindexes a new
				// entity whose components (e.g. a database-generated id) only became
				// available once the insert completed.
				$this->indexEntityByIdentity($class, $entity, $hash);
				
				// Store the original data of the entity for later comparison
				// This helps track changes in the entity over time
				/** @var array<string, mixed> $serialized */
				$serialized = $this->getSerializer()->serialize($entity);
				$this->entitySnapshots[$entity] = $serialized;
			}
			
			// Remove deleted entities from tracking
			foreach ($deleted as $entity) {
				$this->detach($entity);
			}
		}
		
		/**
		 * This function retrieves the parent entity and the corresponding ManyToOne annotation
		 * for the given entity. If the parent entity doesn't exist, null is returned.
		 *
		 * Reads every pair of the relation's resolved column mapping directly off the parent
		 * object — not just the first component, and not only the parent's own identifier
		 * properties, since a singular relation may target a non-PK property. A component
		 * whose value isn't available at all (e.g. a new, uncascaded parent that was never
		 * persisted) is not an error — every pair is still emitted, with a null value, exactly
		 * as before: the caller writes it onto the child's FK column(s), which is a no-op when
		 * they were already null and otherwise clears a stale prior value. Only a *partial*
		 * resolution — some of a composite relation's pairs available and others not — is
		 * reported, since silently writing part of a composite FK while leaving the rest at
		 * whatever it was before would leave the row in an inconsistent state no legitimate
		 * caller intends.
		 * @param object $entity The entity for which to retrieve the parent entity and annotation.
		 * @return array<int, array{entity: object, property: string, value: mixed}> An associative array with 'entity' and 'annotation' as keys, or null if not found.
		 * @throws EntityResolutionException
		 * @throws OrmException When only some of a composite relation's pairs have a resolvable parent value
		 */
		private function extractParentPrimaryKeyData(object $entity): array {
			// Retrieve metadata for entity
			$metadata = $this->getEntityStore()->getMetadata($entity);
			$entityClass = $metadata->className;

			// Loop through each set of annotations for each property of the entity.
			// Each property might have multiple annotations defining its behavior
			$result = [];

			foreach ($metadata->getAnnotations() as $property => $annotations) {
				// Loop through the annotations for a single property of the entity.
				foreach ($annotations as $annotation) {
					// Check if the current annotation is a ManyToOne or OneToOne annotation.
					// Both are owning sides that hold a real FK column needing a value —
					// 'referencedColumn' only affects bidirectional setter sync codegen and
					// has nothing to do with whether this entity owns the FK, so a
					// unidirectional OneToOne (no referencedColumn) still needs its FK
					// column populated here exactly like ManyToOne does.
					if (!($annotation instanceof ManyToOne) && !($annotation instanceof OneToOne)) {
						continue; // Skip this annotation if it's not a relationship to a parent
					}

					// Use the property_handler to retrieve the value of the related parent entity.
					// This is the actual object reference to the parent entity
					$parentEntity = $this->propertyHandler->get($entity, $property);

					// If the parent entity exists, add every one of its mapped column pairs.
					if (!empty($parentEntity) && is_object($parentEntity)) {
						$mapping = $metadata->getRelationColumnMapping($property);

						if ($mapping === null) {
							throw new \LogicException("No resolved column mapping for relation '{$property}' on '{$entityClass}'.");
						}

						// Read the parent's referenced property directly for every pair — covers
						// both a composite PK and a singular relation targeting a non-PK property,
						// neither of which getIdentifiers() (PK-only) would resolve.
						$values = [];

						foreach ($mapping->pairs as $pair) {
							$values[] = $this->propertyHandler->get($parentEntity, $pair->targetProperty);
						}

						$resolvedCount = count(array_filter($values, static fn($value) => $value !== null));

						if ($resolvedCount > 0 && $resolvedCount < count($values)) {
							throw new OrmException(
								"Cannot synchronize relation '{$property}' on '{$entityClass}': parent " .
								get_class($parentEntity) . " has only some of its referenced key components " .
								"available (" . implode(', ', $mapping->targetProperties()) . "). Ensure the " .
								"parent is fully persisted — every key component assigned or generated — " .
								"before this entity is flushed."
							);
						}

						foreach ($mapping->pairs as $index => $pair) {
							// Add it to the result
							$result[] = [
								'entity'   => $parentEntity, // The parent entity itself
								'property' => $pair->localProperty, // The local FK property that defines the relationship
								'value'    => $values[$index] // The parent's referenced property value
							];
						}
					}

					// We don't need to read more annotations for this property.
					// Move on to the next property.
					continue 2; // Skip to the next property in the outer loop
				}
			}

			// Return the found parent entities as an array.
			// This will be used to ensure proper order of operations during persistence
			return $result;
		}
		
		/**
		 * Retrieves the identifiers (primary keys) of the given entity.
		 * @param object $entity The entity from which to retrieve the primary keys.
		 * @return array<string, mixed> An associative array where the keys are the primary key names and
		 *               the values are their corresponding values from the entity.
		 * @throws EntityResolutionException
		 */
		private function getIdentifiers(object $entity): array {
			// Fetch the metadata from the entity store
			$metadata = $this->getEntityStore()->getMetadata($entity);
			
			// Loop through each primary key name
			$result = [];

			foreach ($metadata->identifierKeys as $key) {
				$result[$key] = $this->propertyHandler->get($entity, $key);
			}
			
			return $result;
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
			$metadata = $this->getEntityStore()->getMetadata($dependentEntityClass);
			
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
				$cascadeInfo = $this->getCascadeInfo($dependentEntityClass, $property);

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
		 * Get cascade configuration for a property
		 * @param string $entityClass Entity class name
		 * @param string $property Property name
		 * @return Cascade|null The cascade annotation if found, null otherwise
		 * @throws EntityResolutionException
		 */
		private function getCascadeInfo(string $entityClass, string $property): ?Cascade {
			// Retrieve all annotations for the specified entity class from the entity store
			$metadata = $this->entityStore->getMetadata($entityClass);
			$entityAnnotations = $metadata->getAnnotations();
			
			// Check if the specified property exists in the entity annotations
			// If not, return null immediately since no cascade can exist
			if (!isset($entityAnnotations[$property])) {
				return null;
			}
			
			// Filter annotations to find only those that are instances of the Cascade class
			// This separates cascade annotations from other annotation types
			$cascadeAnnotations = array_filter($entityAnnotations[$property], function ($a) {
				return $a instanceof Cascade;
			});
			
			// If no cascade annotations were found for this property, return null
			if (empty($cascadeAnnotations)) {
				return null;
			}
			
			// Return the first cascade annotation found
			// The reset() function returns the first element of an array without affecting the internal pointer
			return reset($cascadeAnnotations);
		}
		
		/**
		 * Determines if cascading removal should be performed
		 * @param Cascade $cascadeAnnotation The cascade annotation object
		 * @return bool True if cascading removal should be performed
		 */
		private function shouldCascadeRemove(Cascade $cascadeAnnotation): bool {
			return in_array('remove', $cascadeAnnotation->getOperations());
		}
		
		/**
		 * Determines if cascading persist should be performed
		 * @param Cascade $cascadeAnnotation The cascade annotation object
		 * @return bool True if cascading removal should be performed
		 */
		private function shouldCascadePersist(Cascade $cascadeAnnotation): bool {
			return in_array('persist', $cascadeAnnotation->getOperations());
		}
		
		/**
		 * Find and schedule deletion of dependent objects
		 * @param class-string $dependentEntityClass Class name of dependent entity
		 * @param string $relationProperty Object-reference property holding the parent, e.g. "customer"
		 * @param RelationColumnMapping $mapping Resolved local/target column pairs for this relation
		 * @param object $parentEntity The parent entity object
		 * @param bool $parentEffectiveHardDelete Whether the parent is actually being removed, or merely soft-deleted
		 * @return void
		 * @throws EntityResolutionException|Exception\QuelException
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
				$this->scheduleForDelete($dependentObject, $parentEffectiveHardDelete);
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
			$normalizedClass = $this->entityStore->normalizeEntityClass($dependentEntityClass);

			// See cascadeDeleteDependentObjects(): same soft-delete exemption applies here.
			$dependentMetadata = $this->entityStore->getMetadata($dependentEntityClass);

			if (!$parentEffectiveHardDelete && !$dependentMetadata->hasSoftDelete()) {
				return;
			}

			foreach ($this->entitiesByClass[$normalizedClass] ?? [] as $candidate) {
				if ($this->getEntityState($candidate) !== DirtyState::New) {
					continue;
				}

				if ($this->propertyHandler->get($candidate, $relationProperty) === $parentEntity) {
					$this->scheduleForDelete($candidate, $parentEffectiveHardDelete);
				}
			}
		}
		
		/**
		 * Process cascading persists for all entities scheduled for insertion
		 * This method implements the persistence-by-reachability pattern, ensuring
		 * that all entities connected via cascade-persist relationships are properly
		 * handled during the persistence operation.
		 * @return void
		 * @throws EntityResolutionException
		 */
		private function executeCascadingPersists(): void {
			// Get flattened identity map to process all managed entities
			// The flattened map ensures we have a single-dimensional array of all tracked objects
			$entitiesToProcess = $this->getFlattenedIdentityMap();
			
			// Process each entity for cascade persists
			// We need to examine every managed entity to check for cascade relationships
			foreach ($entitiesToProcess as $entity) {
				// Skip if the entity is scheduled for deletion
				// No need to process cascade persists for entities that will be removed anyway
				if ($this->isEntityScheduledForDeletion($entity)) {
					continue;
				}
				
				// Process cascade persist operations for this entity's associations
				// This will identify any related entities that should also be persisted
				$this->executeCascadingPersistsForEntity($entity);
			}
		}
		
		/**
		 * Process cascading persists for a single entity.
		 * This method handles the automatic persistence of related entities when
		 * they are configured with cascade=persist in their relationship annotations.
		 * @param object $entity The entity whose relationships should be checked for cascade persist
		 * @return void
		 * @throws EntityResolutionException
		 */
		private function executeCascadingPersistsForEntity(object $entity): void {
			// Process InverseOf relationships
			$this->processCascadingInverseOfPersists($entity);

			// Process ManyToOne relationships
			$this->processCascadingManyToOnePersists($entity);

			// Process OneToOne relationships
			$this->processCascadingOneToOnePersists($entity);
		}

		/**
		 * Cascades persist to the parent held by a ManyToOne relation — e.g.
		 * persisting a new Order whose ->customer is itself new and unmanaged.
		 * Mirrors processCascadingOneToOnePersists(): both hold a direct
		 * object reference, so both walk the same way.
		 * @param object $entity The entity whose ManyToOne relationships should be processed
		 * @return void
		 * @throws EntityResolutionException
		 */
		private function processCascadingManyToOnePersists(object $entity): void {
			// Fetch metadata of this entity
			$metadata = $this->getEntityStore()->getMetadata($entity);

			// Check each ManyToOne relationship defined in this entity
			foreach ($metadata->getManyToOneDependencies() as $property => $annotation) {
				// Retrieve cascade configuration from metadata for this property
				$cascadeInfo = $this->getCascadeInfo(get_class($entity), $property);

				// Skip this relationship if cascade persist is not enabled
				if (!$cascadeInfo || !$this->shouldCascadePersist($cascadeInfo)) {
					continue;
				}

				// Get the single related entity from the entity's property
				$relatedEntity = $this->propertyHandler->get($entity, $property);

				// Skip if no related entity exists (the property is null)
				if ($relatedEntity === null) {
					continue;
				}

				// Skip uninitialized proxies to prevent lazy loading
				if ($relatedEntity instanceof ProxyInterface && !$relatedEntity->isInitialized()) {
					continue;
				}

				// Check if the related entity is already being tracked
				if (!is_object($relatedEntity) || $this->isInIdentityMap($relatedEntity)) {
					continue;
				}

				// Add the related entity to the identity map for tracking
				$this->persistNew($relatedEntity);

				// Recursively process the related entity's own cascading relationships
				$this->executeCascadingPersistsForEntity($relatedEntity);
			}
		}
		
		/**
		 * Process cascading persists for InverseOf relationships of an entity.
		 * This handles collections of related entities that should be persisted
		 * when the parent entity is persisted.
		 * @param object $entity The entity whose InverseOf relationships should be processed
		 * @return void
		 * @throws EntityResolutionException
		 */
		private function processCascadingInverseOfPersists(object $entity): void {
			// Fetch metadata for this entity
			$metadata = $this->getEntityStore()->getMetadata($entity);
			
			// Check each InverseOf relationship defined in this entity
			foreach ($metadata->getInverseOfDependencies() as $property => $annotation) {
				// Retrieve cascade configuration from metadata for this property
				$cascadeInfo = $this->getCascadeInfo(get_class($entity), $property);
				
				// Skip this relationship if:
				// 1. No cascade configuration exists for it, or
				// 2. Cascade persist is not enabled in the configuration
				if (!$cascadeInfo || !$this->shouldCascadePersist($cascadeInfo)) {
					continue;
				}
				
				// Get the actual collection of related entities from the entity's property
				$collection = $this->propertyHandler->get($entity, $property);
				
				// Skip if the collection property is null (no collection initialized)
				if ($collection === null) {
					continue;
				}
				
				// Skip uninitialized collections to prevent lazy loading
				if ($collection instanceof EntityCollection && !$collection->isInitialized()) {
					continue;
				}
				
				// Skip if collection is not iterable (satisfies PHPStan)
				if (!is_iterable($collection)) {
					continue;
				}
				
				// Iterate through each entity in the collection
				foreach ($collection as $relatedEntity) {
					// Skip if related entity is not an object. Here to satisfy phpstan
					if (!is_object($relatedEntity)) {
						continue;
					}
					
					// Check if the related entity is already being tracked in the identity map
					if ($this->isInIdentityMap($relatedEntity)) {
						continue;
					}
					
					// Add the related entity to the identity map for tracking
					$this->persistNew($relatedEntity);
					
					// Recursively process the related entity's own cascading relationships
					$this->executeCascadingPersistsForEntity($relatedEntity);
				}
			}
		}
		
		/**
		 * Process cascading persists for OneToOne relationships of an entity.
		 * This handles single related entities that should be persisted
		 * when the parent entity is persisted.
		 * @param object $entity The entity whose OneToOne relationships should be processed
		 * @return void
		 * @throws EntityResolutionException
		 */
		private function processCascadingOneToOnePersists(object $entity): void {
			// Fetch metadata of this entity
			$metadata = $this->getEntityStore()->getMetadata($entity);
			
			// Check each OneToOne relationship defined in this entity.
			// All entries are owning-side by definition — non-owning sides are declared with @InverseOf.
			foreach ($metadata->getOneToOneDependencies() as $property => $annotation) {
				// Retrieve cascade configuration from metadata for this property
				$cascadeInfo = $this->getCascadeInfo(get_class($entity), $property);
				
				// Skip this relationship if cascade persist is not enabled
				if (!$cascadeInfo || !$this->shouldCascadePersist($cascadeInfo)) {
					continue;
				}
				
				// Get the single related entity from the entity's property
				$relatedEntity = $this->propertyHandler->get($entity, $property);
				
				// Skip if no related entity exists (the property is null)
				if ($relatedEntity === null) {
					continue;
				}
				
				// Skip uninitialized proxies to prevent lazy loading
				if ($relatedEntity instanceof ProxyInterface && !$relatedEntity->isInitialized()) {
					continue;
				}
				
				// Check if the related entity is already being tracked
				if (!is_object($relatedEntity) || $this->isInIdentityMap($relatedEntity)) {
					continue;
				}
				
				// Add the related entity to the identity map for tracking
				$this->persistNew($relatedEntity);
				
				// Recursively process the related entity's own cascading relationships
				$this->executeCascadingPersistsForEntity($relatedEntity);
			}
		}
	}