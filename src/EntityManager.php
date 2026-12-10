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
	
	use Cake\Database\Connection;
	use Quellabs\ObjectQuel\Exception\EntityNotFoundException;
	use Quellabs\AnnotationReader\Exception\AnnotationReaderException;
	use Quellabs\ObjectQuel\DatabaseAdapter\DatabaseAdapter;
	use Quellabs\ObjectQuel\Exception\EntityResolutionException;
	use Quellabs\ObjectQuel\Execution\ResultProcessor;
	use Quellabs\ObjectQuel\Exception\QuelException;
	use Quellabs\ObjectQuel\ObjectQuel\QuelResult;
	use Quellabs\ObjectQuel\ProxyGenerator\ProxyInterface;
	use Quellabs\ObjectQuel\Execution\QueryBuilder;
	use Quellabs\ObjectQuel\Execution\QueryExecutor;
	use Quellabs\ObjectQuel\Persistence\CascadeHandler;
	use Quellabs\ObjectQuel\Persistence\EntityPersister;
	use Quellabs\ObjectQuel\Planner\QueryPlan\QueryPlan;
	use Quellabs\ObjectQuel\ReflectionManagement\PropertyHandler;
	use Quellabs\ObjectQuel\Validation\EntityToValidation;
	use Quellabs\ObjectQuel\Validation\ValidationInterface;
	use Quellabs\SignalHub\Signal;
	use Quellabs\SignalHub\SignalHub;
	use Quellabs\SignalHub\SignalHubLocator;
	use Quellabs\Support\Tools;
	use Quellabs\ObjectQuel\Digest\SlowQueryLogWriter;
	
	/**
	 * Represents an Entity Manager.
	 */
	class EntityManager {
		
		/**
		 * Signals
		 */
		protected ?Signal $debugQuerySignal;
		
		/**
		 * Writes slow query log entries when a log path is configured.
		 * Null when slow query logging is disabled.
		 */
		protected ?SlowQueryLogWriter $slowQueryLogWriter;
		
		/**
		 * Properties
		 */
		protected Configuration $configuration;
		/** Per-EntityManager hub for orm.* lifecycle signals */
		protected SignalHub $signalHub;
		protected DatabaseAdapter $connection;
		protected UnitOfWork $unitOfWork;
		protected EntityStore $entityStore;
		protected QueryBuilder $queryBuilder;
		protected PropertyHandler $propertyHandler;
		protected QueryExecutor $queryExecutor;
		protected EntityPersister $entityPersister;
		protected CascadeHandler $cascadeHandler;
		
		/**
		 * EntityManager constructor
		 * @param Configuration $configuration
		 * @param Connection $connection CakePHP database connection
		 * @throws AnnotationReaderException
		 */
		public function __construct(Configuration $configuration, Connection $connection) {
			$this->configuration = $configuration;
			$this->signalHub = new SignalHub();
			$this->connection = new DatabaseAdapter($connection);
			$this->entityStore = new EntityStore($configuration);
			$this->unitOfWork = new UnitOfWork($this->signalHub, $this->connection, $this->entityStore);
			$this->queryBuilder = new QueryBuilder($this->entityStore);
			$this->queryExecutor = new QueryExecutor($this);
			$this->entityPersister = new EntityPersister($this);
			$this->cascadeHandler = new CascadeHandler($this);
			$this->propertyHandler = new PropertyHandler();
			
			// Instantiate the slow query log writer if a log path is configured
			$slowQueryLog = $configuration->getSlowQueryLog();
			$this->slowQueryLogWriter = $slowQueryLog !== null
				? new SlowQueryLogWriter($slowQueryLog, $configuration->getSlowQueryThreshold())
				: null;
			
			// Shared by all EntityManagers on the global hub, so it is never unregistered
			$globalHub = SignalHubLocator::getInstance();
			$this->debugQuerySignal = $globalHub->getSignal('debug.database.query');
			
			if ($this->debugQuerySignal === null) {
				$this->debugQuerySignal = new Signal('debug.database.query');
				$globalHub->registerSignal($this->debugQuerySignal);
			}
		}
		
		/**
		 * Returns this EntityManager's own signal hub, holding its orm.* lifecycle signals
		 * @return SignalHub
		 */
		public function getSignalHub(): SignalHub {
			return $this->signalHub;
		}
		
		/**
		 * Returns the DatabaseAdapter
		 * @return DatabaseAdapter
		 */
		public function getConnection(): DatabaseAdapter {
			return $this->connection;
		}
		
		/**
		 * Returns the configuration
		 * @return Configuration
		 */
		public function getConfiguration(): Configuration {
			return $this->configuration;
		}

		/**
		 * Returns the unit of work
		 * @return UnitOfWork
		 */
		public function getUnitOfWork(): UnitOfWork {
			return $this->unitOfWork;
		}
		
		/**
		 * Returns the entity store
		 * @return EntityStore
		 */
		public function getEntityStore(): EntityStore {
			return $this->entityStore;
		}
		
		/**
		 * Returns the property handler
		 * @return PropertyHandler
		 */
		public function getPropertyHandler(): PropertyHandler {
			return $this->propertyHandler;
		}
		
		/**
		 * Persists (inserts) an entity into the database
		 * @param object $entity The entity to be inserted into the database
		 * @throws EntityResolutionException
		 */
		public function persist(object $entity): bool {
			return $this->unitOfWork->persistNew($entity);
		}
		
		/**
		 * Flush all changed entities to the database
		 * If an error occurs, an OrmException is thrown.
		 * @param object|array<int, object>|null $entity
		 * @return void
		 * @throws OrmException
		 */
		public function flush(object|array|null $entity = null): void {
			$this->unitOfWork->commit($this->entityPersister, $entity);
		}
		
		/**
		 * Detach an entity from the EntityManager.
		 * This will remove the entity from the identity map and stop tracking its changes.
		 * @param object $entity The entity to detach.
		 * @throws EntityResolutionException
		 */
		public function detach(object $entity): void {
			$this->unitOfWork->detach($entity);
		}
		
		/**
		 * Detaches every entity and discards all unflushed changes.
		 * @return void
		 */
		public function clear(): void {
			$this->unitOfWork->clear();
		}
		
		/**
		 * Reloads a managed entity from the database, discarding its unflushed changes.
		 * Its relations are reset too, and load again on first access.
		 * @param object $entity
		 * @return void
		 * @throws EntityNotFoundException If the entity's row no longer exists
		 * @throws EntityResolutionException
		 * @throws OrmException If the entity is not managed, not yet inserted, or scheduled for removal
		 * @throws QuelException
		 */
		public function refresh(object $entity): void {
			// Mark the entity, so the hydrator overwrites it
			$entityType = $this->entityStore->normalizeEntityClass($entity);
			$primaryKeys = $this->unitOfWork->beginRefresh($entity);
			
			// Query its row. Like find(), this also matches a soft-deleted one
			try {
				$query = $this->queryBuilder->prepareQuery($entityType, $primaryKeys, null, ['ignoreSoftDelete', 'ignoreRelations']);
				$rows = $this->getAll($query, $primaryKeys);
			} finally {
				$this->unitOfWork->endRefresh();
			}
			
			// No result means the row was deleted
			if ($rows === []) {
				throw new EntityNotFoundException("Cannot refresh {$entityType}: its row no longer exists.");
			}
		}
		
		/**
		 * Execute an ObjectQuel statement — `retrieve`, DDL, or a write verb
		 * (`append`/`replace`/`delete`) alike; all go through this one entry
		 * point. A write verb bypasses the identity map and change tracking
		 * entirely, so its QuelResult carries no fetchable rows, just how many
		 * rows were affected and, when applicable, a generated primary key
		 * (see QuelResult::fromWriteStatement() and objectquel-append-plan.md).
		 * @param string $query The query to execute
		 * @param array<string, mixed> $parameters Initial parameters for the plan
		 * @return QuelResult|null Null for statements with no rows to return (e.g. `create`)
		 * @throws QuelException
		 */
		public function executeQuery(string $query, array $parameters = []): ?QuelResult {
			// Record start time for performance monitoring
			$start = microtime(true);
			
			// Execute the query through the query executor
			$result = $this->queryExecutor->executeQuery($query, $parameters);
			
			// Record end time to calculate execution duration
			$end = microtime(true);
			
			// Write to the slow query log if enabled
			$this->slowQueryLogWriter?->write(
				$query,
				$this->queryExecutor->getLastExecutedSql(),
				$end - $start,
				$result?->recordCount() ?? 0,
			);
			
			// In development mode, emit a debug signal with the full query plan
			// (planner decisions + generated SQL). Skipped entirely in production.
			if ($this->configuration->getDevelopmentMode()) {
				// Fetch data
				$executionTime = round(($end - $start) * 1000, 0, PHP_ROUND_HALF_UP);
				$memoryUsage = memory_get_usage(true) / 1024;
				$memoryPeakUsage = memory_get_peak_usage(true) / 1024;
				
				// Explain the query. QueryExecutor::explainQuery() only supports
				// retrieve statements. DDL/write-verb statements have already been
				// executed above, so explaining them would either require rerunning
				// the write or fabricating a plan. For those statements, fall back
				// to an empty plan rather than letting the unsupported-operation
				// error fail an otherwise successful call.
				try {
					$plan = $this->queryExecutor->explainQuery($query, $parameters);
				} catch (QuelException $e) {
					if ($e->type !== 'not_plannable') {
						throw $e;
					}
					
					$plan = new QueryPlan([], []);
				}
				
				// Emit the query plan + additional query info
				$this->debugQuerySignal?->emit([
					'driver'            => 'objectquel',
					'query'             => Tools::dedent($query),
					'query_plan'        => $plan,
					'bound_parameters'  => $parameters,
					'execution_time_ms' => $executionTime,
					'timestamp'         => date('Y-m-d H:i:s'),
					'memory_usage_kb'   => $memoryUsage,
					'peak_memory_kb'    => $memoryPeakUsage,
				]);
			}
			
			return $result;
		}
		
		/**
		 * Returns planner decisions and generated SQL for a query without executing it.
		 * Combines explain() with a SQL dry-run into one coherent result.
		 * @param string $query The ObjectQuel query string
		 * @param array<string, mixed> $parameters Query parameters
		 * @return QueryPlan Planning decisions and generated SQL
		 * @throws QuelException
		 */
		public function explainQuery(string $query, array $parameters = []): QueryPlan {
			return $this->queryExecutor->explainQuery($query, $parameters);
		}
		
		/**
		 * Retrieves all results from an executed ObjectQuel query.
		 * @param string $query The ObjectQuel query string to execute
		 * @param array<string, mixed> $parameters Optional parameters to bind to the query (default: empty array)
		 * @return array<int, array<string, mixed>> Array of all rows returned by the query, or empty array if no results
		 * @throws QuelException When query execution fails or encounters an error
		 */
		public function getAll(string $query, array $parameters = []): array {
			// Execute the ObjectQuel query with the provided parameters
			// This delegates to the executeQuery method which handles parameter binding and execution
			$rs = $this->executeQuery($query, $parameters);
			
			// Check if the query returned any results
			if ($rs === null || $rs->recordCount() == 0) {
				return [];
			}
			
			// Build result array by iterating through all rows in the result set
			$result = [];
			while ($row = $rs->fetchRow()) {
				$result[] = $row;
			}
			
			// Return the complete array of all fetched rows
			return $result;
		}
		
		/**
		 * Executes an ObjectQuel query and returns an array of objects from the
		 * first column of each result, with duplicates removed.
		 * @param string $query The ObjectQuel query to execute.
		 * @param array<string, mixed> $parameters Optional parameters for the query.
		 * @return array<int, mixed> An array of unique objects from the first column of query results.
		 * @throws QuelException
		 */
		public function getCol(string $query, array $parameters = []): array {
			// Execute the ObjectQuel query with the provided parameters
			$rs = $this->executeQuery($query, $parameters);
			
			// Return an empty array if the query returned no results
			if ($rs === null || $rs->recordCount() == 0) {
				return [];
			}
			
			// Iterate through each row in the result set
			$result = [];
			$keys = null;
			
			while ($row = $rs->fetchRow()) {
				// Get column names from the first row (cached for performance)
				if ($keys === null) {
					$keys = array_keys($row);
				}
				
				// Extract the value from the first column and add to the result array
				$result[] = $row[$keys[0]];
			}
			
			// Remove duplicate objects from the result array before returning
			return ResultProcessor::deDuplicateObjects($result);
		}
		
		/**
		 * Searches for a single entity based on the given entity type and primary key.
		 * A composite primary key takes an associative array keyed by property name
		 * instead of a scalar.
		 * @template T of object
		 * @param class-string<T> $entityType The fully qualified class name of the entity
		 * @param int|string|array<string, int|string> $primaryKey The primary key of the entity
		 * @return T|null The found entity or null if not found
		 * @throws EntityResolutionException If the entity cannot be instantiated or hydrated.
		 * @throws \InvalidArgumentException If $primaryKey is incomplete, unknown, or malformed
		 * @throws QuelException If the underlying query fails.
		 */
		public function find(string $entityType, int|string|array $primaryKey): ?object {
			// Validate and normalize the lookup key into a complete, ordered map —
			// an unknown/missing/null component, or a scalar against a composite
			// key, fails here rather than silently querying with a partial key.
			$primaryKeys = $this->entityStore->getMetadata($entityType)->normalizeIdentifier($primaryKey);

			// Return early if the entity is already tracked and fully initialized
			$existingEntity = $this->unitOfWork->findEntity($entityType, $primaryKeys);
			
			// If the entity exists and is initialized, return it
			if (
				$existingEntity !== null &&
				!($existingEntity instanceof ProxyInterface && !$existingEntity->isInitialized())
			) {
				/** @var T $existingEntity */
				return $existingEntity;
			}
			
			// Fall back to a database query. Pass ignoreSoftDelete so that the PK
			// lookup is never blocked by a soft-delete filter -- the caller explicitly
			// asked for this entity by identity and must receive it regardless of state.
			$query = $this->queryBuilder->prepareQuery($entityType, $primaryKeys, null, ['ignoreSoftDelete']);
			$result = array_column($this->getAll($query, $primaryKeys), 'main');
			
			// Remove all duplicate records
			$result = ResultProcessor::deDuplicateObjects($result);
			
			// If the query returns no results, return null
			if (empty($result)) {
				return null;
			}
			
			/**
			 * Get the results from the query and return the main entity
			 * @var T $entity
			 */
			$entity = $result[0];
			return $entity;
		}
		
		/**
		 * Finds an entity by its primary key or throws an exception if not found.
		 *
		 * Behaves identically to find(), but throws EntityNotFoundException instead
		 * of returning null when no matching entity exists.
		 *
		 * @template T of object
		 * @param class-string<T> $entityType The fully qualified class name of the entity to retrieve.
		 * @param int|string|array<string, int|string> $primaryKey The primary key value to look up.
		 * @return T The resolved entity instance.
		 * @throws EntityNotFoundException    If no entity with the given primary key exists.
		 * @throws EntityResolutionException  If the entity cannot be instantiated or hydrated.
		 * @throws \InvalidArgumentException  If $primaryKey is incomplete, unknown, or malformed
		 * @throws QuelException              If the underlying query fails.
		 */
		public function findOrFail(string $entityType, int|string|array $primaryKey): object {
			$result = $this->find($entityType, $primaryKey);
			
			if ($result === null) {
				throw new EntityNotFoundException("Entity $entityType not found");
			}
			
			return $result;
		}
		
		/**
		 * Searches for entities based on the given entity type and primary key.
		 * @template T
		 * @param class-string<T> $entityType The fully qualified class name of the container
		 * @param array<string, mixed> $searchData Associative array of field names and values to filter by
		 * @param array<string, string>|null $sortBy Associative array of field names and sort directions
		 * @param bool $ignoreSoftDelete When true, also matches soft-deleted rows
		 * @return T[] The found entities
		 * @throws QuelException
		 * @throws EntityResolutionException
		 */
		public function findBy(string $entityType, array $searchData, ?array $sortBy = null, bool $ignoreSoftDelete = false): array {
			// Prepare a query in case the entity is not found
			$flags = $ignoreSoftDelete ? ['ignoreSoftDelete'] : [];
			$query = $this->queryBuilder->prepareQuery($entityType, $searchData, $sortBy, $flags);
			
			// Null-valued keys become "is_null(main.{key})" in $query, with
			// no ":{key}" placeholder, so they must be excluded from binding.
			$boundParameters = array_filter($searchData, static fn(mixed $value): bool => $value !== null);
			
			// Execute query and retrieve result
			$result = $this->getAll($query, $boundParameters);
			
			// Extract the main column from the result
			$filteredResult = array_column($result, "main");
			
			// Return deduplicated results
			return ResultProcessor::deDuplicateObjects($filteredResult);
		}
		
		/**
		 * Searches for entities based on the given entity type and primary key.
		 * @template T of object
		 * @param class-string<T> $entityType The fully qualified class name of the container
		 * @param array<string, mixed> $searchData Associative array of field names and values to filter by
		 * @param array<string, string>|null $sortBy Associative array of field names and sort directions
		 * @param bool $ignoreSoftDelete When true, also matches soft-deleted rows
		 * @return T|null The found entity or null if not found
		 * @throws QuelException
		 * @throws EntityResolutionException
		 */
		public function findOneBy(string $entityType, array $searchData, ?array $sortBy = null, bool $ignoreSoftDelete = false): ?object {
			$results = $this->findBy($entityType, $searchData, $sortBy, $ignoreSoftDelete);
			return $results[0] ?? null;
		}
		
		/**
		 * Schedules an entity for removal
		 * @param object $entity
		 * @param bool $hardDelete When true, forces a real DELETE even if the entity is soft-deletable
		 * @return void
		 * @throws EntityResolutionException
		 */
		public function remove(object $entity, bool $hardDelete = false): void {
			$this->cascadeHandler->remove($entity, $hardDelete);
		}

		/**
		 * Reverts a soft delete on an already-managed $entity, written on the next flush().
		 * @param object $entity
		 * @return void
		 * @throws EntityResolutionException
		 * @throws OrmException If $entity has no soft-delete column
		 */
		public function restore(object $entity): void {
			$this->cascadeHandler->restore($entity);
		}

		/**
		 * Returns the validation rules of a given entity
		 * @param object $entity
		 * @return array<int|string, array<int, ValidationInterface>>
		 */
		public function getValidationRules(object $entity): array {
			$validate = new EntityToValidation($this->entityStore->getAnnotationReader());
			return $validate->convert($entity);
		}
	}