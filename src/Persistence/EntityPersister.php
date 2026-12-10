<?php

	namespace Quellabs\ObjectQuel\Persistence;

	use Quellabs\ObjectQuel\EntityManager;
	use Quellabs\ObjectQuel\Exception\EntityResolutionException;
	use Quellabs\ObjectQuel\OrmException;

	/**
	 * Writes single entities to the database, on behalf of UnitOfWork::commit().
	 */
	class EntityPersister {

		/** @var InsertPersister Inserts new entities */
		private InsertPersister $insertPersister;

		/** @var UpdatePersister Updates changed entities */
		private UpdatePersister $updatePersister;

		/** @var DeletePersister Deletes removed entities */
		private DeletePersister $deletePersister;

		/**
		 * EntityPersister constructor
		 * @param EntityManager $entityManager
		 */
		public function __construct(EntityManager $entityManager) {
			$this->insertPersister = new InsertPersister($entityManager);
			$this->updatePersister = new UpdatePersister($entityManager);
			$this->deletePersister = new DeletePersister($entityManager);
		}

		/**
		 * Inserts a new entity.
		 * @param object $entity
		 * @return void
		 * @throws EntityResolutionException
		 * @throws OrmException
		 */
		public function insert(object $entity): void {
			$this->insertPersister->persist($entity);
		}

		/**
		 * Updates a changed entity.
		 * @param object $entity
		 * @return void
		 * @throws EntityResolutionException
		 * @throws OrmException
		 */
		public function update(object $entity): void {
			$this->updatePersister->persist($entity);
		}

		/**
		 * Deletes an entity.
		 * @param object $entity
		 * @param bool $hardDelete When true, forces a real DELETE even if the entity is soft-deletable
		 * @return void
		 * @throws EntityResolutionException
		 * @throws OrmException
		 */
		public function delete(object $entity, bool $hardDelete): void {
			$this->deletePersister->persist($entity, $hardDelete);
		}
	}
