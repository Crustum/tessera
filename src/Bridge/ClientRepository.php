<?php
declare(strict_types=1);

namespace Crustum\Tessera\Bridge;

use Authentication\PasswordHasher\DefaultPasswordHasher;
use Authentication\PasswordHasher\PasswordHasherInterface;
use Crustum\Tessera\ClientRepository as ClientModelRepository;
use Crustum\Tessera\Model\Entity\Client as ClientModel;
use Crustum\Tessera\Tessera;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use Throwable;

/**
 * League OAuth2 client repository.
 */
class ClientRepository implements ClientRepositoryInterface
{
    /**
     * Adapt Tessera client persistence to the League client repository.
     *
     * @param \Crustum\Tessera\ClientRepository $clients App client repository
     * @param \Authentication\PasswordHasher\PasswordHasherInterface $hasher Password hasher
     */
    public function __construct(
        protected ClientModelRepository $clients,
        protected PasswordHasherInterface $hasher = new DefaultPasswordHasher(),
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        $record = $this->clients->findActive($clientIdentifier);

        if (!$record instanceof ClientModel) {
            return null;
        }

        if (!$record->isNew()) {
            return $this->fromClientModel($record);
        }

        return new Client(
            $clientIdentifier,
            $record->name,
            $record->redirect_uris ?? [],
            false,
            $record->provider,
            array_values(array_intersect((array)$record->get('grant_types'), ['authorization_code'])),
        );
    }

    /**
     * Store the given client if it has not been stored yet.
     *
     * @param \League\OAuth2\Server\Entities\ClientEntityInterface $client Client entity
     * @return \League\OAuth2\Server\Entities\ClientEntityInterface
     * @throws \League\OAuth2\Server\Exception\OAuthServerException When the client cannot be resolved
     */
    public function persistClientEntity(ClientEntityInterface $client): ClientEntityInterface
    {
        if (
            !$this->clients->isStatelessIdentifier($client->getIdentifier()) &&
            !$this->clients->isResolvableIdentifier($client->getIdentifier())
        ) {
            return $client;
        }

        $record = $this->clients->findActive($client->getIdentifier());

        if (!$record instanceof ClientModel) {
            throw OAuthServerException::accessDenied('The client could not be resolved.');
        }

        if ($record->isNew()) {
            try {
                Tessera::clientsTable()->saveOrFail($record);
            } catch (Throwable) {
                /** @var \Crustum\Tessera\Model\Entity\Client|null $stored */
                $stored = Tessera::clientsTable()->find()
                    ->where(['id' => $record->get('id'), 'revoked' => false])
                    ->first();

                if (!$stored instanceof ClientModel) {
                    throw OAuthServerException::accessDenied('The client could not be resolved.');
                }

                $record = $stored;
            }
        }

        return $this->fromClientModel($record);
    }

    /**
     * Load the personal access client for a user provider as a League entity.
     *
     * @param string $provider User provider name
     * @return \League\OAuth2\Server\Entities\ClientEntityInterface|null
     */
    public function getPersonalAccessClientEntity(string $provider): ?ClientEntityInterface
    {
        return $this->fromClientModel(
            $this->clients->personalAccessClient($provider),
        );
    }

    /**
     * @inheritDoc
     */
    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        $record = $this->clients->findActive($clientIdentifier);

        return $record instanceof ClientModel
            && $clientSecret !== null
            && $clientSecret !== ''
            && $this->hasher->check($clientSecret, (string)$record->get('secret'));
    }

    /**
     * Map a Tessera client entity to a League client entity.
     *
     * @param \Crustum\Tessera\Model\Entity\Client $model Client entity
     * @return \League\OAuth2\Server\Entities\ClientEntityInterface
     */
    protected function fromClientModel(ClientModel $model): ClientEntityInterface
    {
        return new Client(
            (string)$model->id,
            $model->name,
            $model->redirect_uris,
            $model->confidential(),
            $model->provider,
            $model->grant_types,
        );
    }
}
