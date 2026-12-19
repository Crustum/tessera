<?php
declare(strict_types=1);

namespace Crustum\Tessera\Bridge;

use Crustum\Tessera\ClientRepository as ClientModelRepository;
use Crustum\Tessera\Model\Entity\Client as ClientModel;
use Crustum\Tessera\Support\UserId;
use Crustum\Tessera\Tessera;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RedirectUriValidators\RedirectUriValidator;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;

/**
 * League OAuth2 authorization code repository.
 */
class AuthCodeRepository implements AuthCodeRepositoryInterface
{
    /**
     * @inheritDoc
     */
    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCode();
    }

    /**
     * Persist the authorization code.
     *
     * @param \League\OAuth2\Server\Entities\AuthCodeEntityInterface $authCodeEntity Auth code
     * @return void
     * @throws \League\OAuth2\Server\Exception\OAuthServerException When the client cannot be resolved
     */
    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $clients = new ClientModelRepository();
        $identifier = $authCodeEntity->getClient()->getIdentifier();

        if ($clients->isStatelessIdentifier($identifier) || $clients->isResolvableIdentifier($identifier)) {
            $redirectUri = $authCodeEntity->getRedirectUri();
            if ($redirectUri === null) {
                $uris = (array)$authCodeEntity->getClient()->getRedirectUri();
                $redirectUri = $uris[0] ?? null;
            }

            /** @var \Crustum\Tessera\Model\Entity\Client|null $record */
            $record = $clients->findActive($identifier);

            if (!$record instanceof ClientModel) {
                throw OAuthServerException::accessDenied('The client could not be resolved.');
            }

            $this->ensureRedirectUriIsRegistered($record->redirect_uris ?? [], $redirectUri);

            $client = (new ClientRepository($clients))->persistClientEntity($authCodeEntity->getClient());

            $this->ensureRedirectUriIsRegistered($client->getRedirectUri(), $redirectUri);

            $authCodeEntity->setClient($client);
        }

        $table = Tessera::authCodesTable();
        $code = $table->newEntity([
            'user_id' => UserId::normalize($authCodeEntity->getUserIdentifier()),
            'client_id' => $authCodeEntity->getClient()->getIdentifier(),
            'scopes' => $this->scopeIdentifiers($authCodeEntity->getScopes()),
            'revoked' => false,
            'expires' => $authCodeEntity->getExpiryDateTime(),
        ]);
        $code->set('id', $authCodeEntity->getIdentifier());

        $table->saveOrFail($code);
    }

    /**
     * Ensure the given redirect URI is registered for the client.
     *
     * @param list<string>|string $redirectUris Registered URIs
     * @param string|null $redirectUri Requested URI
     * @return void
     * @throws \League\OAuth2\Server\Exception\OAuthServerException When the URI is not registered
     */
    protected function ensureRedirectUriIsRegistered(array|string $redirectUris, ?string $redirectUri): void
    {
        if ($redirectUri === null || !(new RedirectUriValidator($redirectUris))->validateRedirectUri($redirectUri)) {
            throw OAuthServerException::accessDenied('The redirect URI is no longer registered for the client.');
        }
    }

    /**
     * @inheritDoc
     */
    public function revokeAuthCode(string $codeId): void
    {
        Tessera::authCodesTable()->updateAll(
            ['revoked' => true],
            ['id' => $codeId],
        );
    }

    /**
     * @inheritDoc
     */
    public function isAuthCodeRevoked(string $codeId): bool
    {
        return !Tessera::authCodesTable()->exists([
            'id' => $codeId,
            'revoked' => false,
        ]);
    }

    /**
     * Extract scope identifier strings from League scope entities.
     *
     * @param array<\League\OAuth2\Server\Entities\ScopeEntityInterface> $scopes Scopes
     * @return list<string>
     */
    protected function scopeIdentifiers(array $scopes): array
    {
        $ids = [];
        foreach ($scopes as $scope) {
            $ids[] = $scope->getIdentifier();
        }

        return $ids;
    }
}
