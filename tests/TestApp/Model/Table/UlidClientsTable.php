<?php
declare(strict_types=1);

namespace TestApp\Model\Table;

use Cake\Validation\Validator;
use Crustum\Tessera\Model\Table\ClientsTable;

/**
 * ULID-keyed OAuth clients table for custom unique ID coverage.
 */
class UlidClientsTable extends ClientsTable
{
    /**
     * @inheritDoc
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable('ulid_oauth_clients');
        $this->getSchema()->setColumnType('id', 'string');
    }

    /**
     * Validate ULID identifiers instead of UUIDs.
     *
     * @param \Cake\Validation\Validator $validator Validator
     * @return \Cake\Validation\Validator
     */
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->scalar('id')
            ->requirePresence('id', 'create')
            ->add('id', 'ulid', [
                'rule' => ['custom', '/^[0-9A-HJKMNP-TV-Z]{26}$/'],
                'message' => 'The provided value must be a ULID.',
            ]);

        $validator
            ->scalar('name')
            ->maxLength('name', 255)
            ->requirePresence('name', 'create')
            ->notEmptyString('name');

        return $validator;
    }
}
