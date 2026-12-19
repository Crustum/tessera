<?php
declare(strict_types=1);

namespace Crustum\Tessera;

use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Utility\Security;
use Closure;
use Crustum\Tessera\Contracts\OAuthenticatable;
use Crustum\Tessera\Model\Entity\Client;
use Crustum\Tessera\Model\Entity\RefreshToken;
use Crustum\Tessera\Model\Entity\Token;
use InvalidArgumentException;
use LogicException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

/**
 * Application-level OAuth client repository.
 */
class ClientRepository
{
    /**
     * Prefix of stateless client identifiers.
     */
    public const STATELESS_PREFIX = 'tessera_sc_';

    /**
     * UUID namespace used to derive the keys of stateless clients.
     */
    protected const STATELESS_NAMESPACE = 'e62ba4a3-dafc-4450-8638-0e73b8a9aed1';

    /**
     * UUID namespace used to derive the keys of unsaved resolved clients.
     */
    protected const RESOLVED_NAMESPACE = '7f3c1b0e-5a2d-4c8e-9b61-2d4f8a6e0c13';

    /**
     * Find a client by its identifier.
     *
     * @param string|int $id Client identifier
     * @return \Crustum\Tessera\Model\Entity\Client|null
     */
    public function find(string|int $id): ?Client
    {
        if ($this->isStatelessIdentifier($id)) {
            return $this->findStateless((string)$id);
        }

        if ($this->isResolvableIdentifier($id)) {
            return $this->findResolved((string)$id);
        }

        if (Tessera::$clientUuids && !Tessera::client()->isValidUniqueId($id)) {
            return null;
        }

        /** @var \Crustum\Tessera\Model\Entity\Client|null $client */
        $client = Tessera::clientsTable()->find()
            ->where(['id' => $id])
            ->first();

        return $client;
    }

    /**
     * Find a non-revoked client by its identifier.
     *
     * @param string|int $id Client identifier
     * @return \Crustum\Tessera\Model\Entity\Client|null
     */
    public function findActive(string|int $id): ?Client
    {
        $client = $this->find($id);

        return $client instanceof Client && !$client->revoked ? $client : null;
    }

    /**
     * Determine if the given identifier belongs to a stateless client.
     *
     * @param string|int $id Client identifier
     * @return bool
     */
    public function isStatelessIdentifier(string|int $id): bool
    {
        return Tessera::$clientUuids && is_string($id) && str_starts_with($id, static::STATELESS_PREFIX);
    }

    /**
     * Determine if the given identifier should be passed to the client resolver.
     *
     * @param string|int $id Client identifier
     * @return bool
     */
    public function isResolvableIdentifier(string|int $id): bool
    {
        if (!Tessera::$clientResolver instanceof Closure || !Tessera::$clientUuids || $this->isStatelessIdentifier($id)) {
            return false;
        }

        return !Tessera::client()->isValidUniqueId($id);
    }

    /**
     * Get the stored or unsaved client for the given stateless identifier.
     *
     * @param string $id Stateless identifier
     * @return \Crustum\Tessera\Model\Entity\Client|null
     */
    protected function findStateless(string $id): ?Client
    {
        $payload = $this->decodeStatelessIdentifier($id);

        if ($payload === null) {
            return null;
        }

        $table = Tessera::clientsTable();
        $key = Uuid::uuid5(static::STATELESS_NAMESPACE, $payload['jti'])->toString();

        /** @var \Crustum\Tessera\Model\Entity\Client|null $stored */
        $stored = $table->find()->where(['id' => $key])->first();
        if ($stored instanceof Client) {
            return $stored;
        }

        if (DateTime::createFromTimestamp($payload['iat'])->add(Tessera::statelessClientsExpireIn())->isPast()) {
            return null;
        }

        if (
            Tessera::authCodesTable()->exists(['client_id' => $key]) ||
            Tessera::tokensTable()->exists(['client_id' => $key])
        ) {
            return null;
        }

        $columns = $table->getSchema()->columns();

        /** @var \Crustum\Tessera\Model\Entity\Client $client */
        $client = $table->newEmptyEntity();
        foreach (array_diff(array_keys($payload['attributes']), [$table->getPrimaryKey()]) as $field) {
            if (in_array($field, $columns, true)) {
                $client->set($field, $payload['attributes'][$field]);
            }
        }

        $client->set('name', $payload['name']);
        $client->set('secret', null);
        $client->set('provider', null);
        $client->set('revoked', false);
        foreach ($this->redirectAndGrantAttributes($columns, ['authorization_code', 'refresh_token'], $payload['redirect_uris']) as $field => $value) {
            $client->set($field, $value);
        }

        $client->set($table->getPrimaryKey(), $key);

        return $client;
    }

    /**
     * Decode the payload of the given stateless identifier.
     *
     * @param string $id Stateless identifier
     * @return array{jti: string, name: string, redirect_uris: list<string>, attributes: array<string, mixed>, iat: int}|null
     */
    protected function decodeStatelessIdentifier(string $id): ?array
    {
        $token = substr($id, strlen(static::STATELESS_PREFIX));
        $cipher = base64_decode(strtr($token, '-_', '+/'), true);

        if (!is_string($cipher) || $cipher === '') {
            return null;
        }

        if (rtrim(strtr(base64_encode($cipher), '+/', '-_'), '=') !== $token) {
            return null;
        }

        try {
            $json = Security::decrypt($cipher, Security::getSalt());
        } catch (Throwable) {
            return null;
        }

        if (!is_string($json) || $json === '') {
            return null;
        }

        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (
            !is_array($payload) ||
            ($payload['typ'] ?? null) !== 'tessera_client' ||
            !is_string($payload['jti'] ?? null) ||
            $payload['jti'] === '' ||
            !is_string($payload['name'] ?? null) ||
            !is_array($payload['redirect_uris'] ?? null) ||
            !is_array($payload['attributes'] ?? null) ||
            !is_int($payload['iat'] ?? null)
        ) {
            return null;
        }

        /** @var array{jti: string, name: string, redirect_uris: list<string>, attributes: array<string, mixed>, iat: int} $payload */
        return $payload;
    }

    /**
     * Get the client for the given identifier using the client resolver.
     *
     * @param string $id Custom identifier
     * @return \Crustum\Tessera\Model\Entity\Client|null
     */
    protected function findResolved(string $id): ?Client
    {
        $table = Tessera::clientsTable();
        $key = Uuid::uuid5(static::RESOLVED_NAMESPACE, $id)->toString();
        $resolver = Tessera::$clientResolver;
        if (!$resolver instanceof Closure) {
            return null;
        }

        /** @var \Crustum\Tessera\Model\Entity\Client|null $stored */
        $stored = $table->find()->where(['id' => $key])->first();
        $client = $resolver($id, $stored);

        if ($client instanceof Client && !$client->isNew()) {
            return $client;
        }

        if ($stored instanceof Client || !$client instanceof Client) {
            return $stored;
        }

        return $this->prepareResolved($client, $id, $key);
    }

    /**
     * Restrict the given unsaved resolved client to the authorization code grant.
     *
     * @param \Crustum\Tessera\Model\Entity\Client $client Resolved client
     * @param string $id Custom identifier
     * @param string $key Derived storage key
     * @return \Crustum\Tessera\Model\Entity\Client|null
     * @throws \LogicException When the grants column is missing
     */
    protected function prepareResolved(Client $client, string $id, string $key): ?Client
    {
        $table = Tessera::clientsTable();
        $columns = $table->getSchema()->columns();

        if (!in_array('grant_types', $columns, true)) {
            throw new LogicException('Unsaved resolved clients require the "grant_types" column.');
        }

        if (
            Tessera::authCodesTable()->exists(['client_id' => $key]) ||
            Tessera::tokensTable()->exists(['client_id' => $key])
        ) {
            return null;
        }

        foreach (array_diff(array_keys($client->toArray()), $columns) as $field) {
            $client->unset((string)$field);
        }

        $client->set('name', $client->get('name') ?? $id);
        $client->set('secret', null);
        $client->set('provider', null);
        $client->set('revoked', (bool)$client->get('revoked'));
        foreach ($this->redirectAndGrantAttributes($columns, ['authorization_code', 'refresh_token'], (array)$client->get('redirect_uris')) as $field => $value) {
            $client->set($field, $value);
        }

        $client->set($table->getPrimaryKey(), $key);

        return $client;
    }

    /**
     * Find a non-revoked client owned by the given user.
     *
     * @param string|int $clientId Client identifier
     * @param \Crustum\Tessera\Contracts\OAuthenticatable $user Owner
     * @return \Crustum\Tessera\Model\Entity\Client|null
     */
    public function findForUser(string|int $clientId, OAuthenticatable $user): ?Client
    {
        /** @var \Crustum\Tessera\Model\Entity\Client|null $client */
        $client = Tessera::clientsTable()->find()
            ->where([
                'id' => $clientId,
                $this->ownerColumn() => $user->getIdentifier(),
                'revoked' => false,
            ])
            ->first();

        return $client;
    }

    /**
     * List non-revoked clients owned by the given user, ordered by name.
     *
     * @param \Crustum\Tessera\Contracts\OAuthenticatable $user Owner
     * @return list<\Crustum\Tessera\Model\Entity\Client>
     */
    public function forUser(OAuthenticatable $user): array
    {
        /** @var list<\Crustum\Tessera\Model\Entity\Client> $clients */
        $clients = Tessera::clientsTable()->find()
            ->where([
                $this->ownerColumn() => $user->getIdentifier(),
                'revoked' => false,
            ])
            ->orderBy(['name' => 'ASC'])
            ->all()
            ->toList();

        return $clients;
    }

    /**
     * Resolve the owner column for client lookups, supporting the legacy `user_id` column.
     *
     * @return string
     */
    protected function ownerColumn(): string
    {
        $schema = Tessera::clientsTable()->getSchema();
        $column = $schema->getColumn('user_id');

        return $column !== null ? 'user_id' : 'owner_id';
    }

    /**
     * Resolve the latest personal-access client for a user provider.
     *
     * @param string $provider User provider name
     * @return \Crustum\Tessera\Model\Entity\Client
     * @throws \RuntimeException When no matching personal-access client exists
     */
    public function personalAccessClient(string $provider): Client
    {
        $defaultProvider = Configure::read('Tessera.provider')
            ?? Configure::read('Tessera.usersTable')
            ?? 'Users';

        $query = Tessera::clientsTable()->find()
            ->where(['revoked' => false]);

        if ($provider === $defaultProvider) {
            $query->andWhere([
                'OR' => [
                    ['provider IS' => null],
                    ['provider' => $provider],
                ],
            ]);
        } else {
            $query->andWhere(['provider' => $provider]);
        }

        $clients = $query->orderBy(['created' => 'DESC'])->all();

        foreach ($clients as $client) {
            if ($client instanceof Client && $client->hasGrantType('personal_access')) {
                return $client;
            }
        }

        throw new RuntimeException(
            "Personal access client not found for '{$provider}' user provider. Please create one.",
        );
    }

    /**
     * Persist a new OAuth client with the given grant types and owner.
     *
     * @param string $name Client name
     * @param list<string> $grantTypes Grant types
     * @param list<string> $redirectUris Redirect URIs
     * @param string|null $provider Provider name
     * @param bool $confidential Whether the client has a secret
     * @param \Crustum\Tessera\Contracts\OAuthenticatable|null $user Owner
     * @return \Crustum\Tessera\Model\Entity\Client
     */
    protected function create(
        string $name,
        array $grantTypes,
        array $redirectUris = [],
        ?string $provider = null,
        bool $confidential = true,
        ?OAuthenticatable $user = null,
    ): Client {
        $table = Tessera::clientsTable();
        $columns = $table->getSchema()->columns();
        $client = $table->newEntity([
            'name' => $name,
            'secret' => $confidential ? Security::randomString(40) : null,
            'provider' => $provider,
            'revoked' => false,
            ...$this->redirectAndGrantAttributes($columns, $grantTypes, $redirectUris),
        ]);

        if ($user instanceof OAuthenticatable) {
            $client->set('owner_id', (string)$user->getIdentifier());
            $client->set('owner_type', $user::class);
        }

        return $table->saveOrFail($client);
    }

    /**
     * Get the redirect URI and grant type attributes for the given columns.
     *
     * @param list<string> $columns Table columns
     * @param list<string> $grantTypes Grant types
     * @param list<string> $redirectUris Redirect URIs
     * @return array<string, mixed>
     */
    protected function redirectAndGrantAttributes(array $columns, array $grantTypes, array $redirectUris): array
    {
        return [
            ...(in_array('redirect_uris', $columns, true) ? [
                'redirect_uris' => $redirectUris,
            ] : [
                'redirect' => implode(',', $redirectUris),
            ]),
            ...(in_array('grant_types', $columns, true) ? [
                'grant_types' => $grantTypes,
            ] : [
                'password_client' => in_array('password', $grantTypes, true),
                'personal_access_client' => in_array('personal_access', $grantTypes, true),
            ]),
        ];
    }

    /**
     * Create a stateless authorization-code grant client and get its identifier.
     *
     * @param string $name Client name
     * @param list<string> $redirectUris Redirect URIs
     * @param array<string, mixed> $attributes Extra attributes
     * @return string
     * @throws \LogicException When UUIDs or the grants column are missing
     */
    public function createStatelessAuthorizationCodeGrantClient(
        string $name,
        array $redirectUris,
        array $attributes = [],
    ): string {
        if (!Tessera::$clientUuids) {
            throw new LogicException('Stateless clients require client UUIDs.');
        }

        $columns = Tessera::clientsTable()->getSchema()->columns();

        if (!in_array('grant_types', $columns, true)) {
            throw new LogicException('Stateless clients require the "grant_types" column.');
        }

        $payload = json_encode([
            'typ' => 'tessera_client',
            'jti' => Security::randomString(40),
            'name' => $name,
            'redirect_uris' => [...$redirectUris],
            'attributes' => $attributes,
            'iat' => DateTime::now()->getTimestamp(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        try {
            $cipher = Security::encrypt($payload, Security::getSalt());
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new LogicException('Stateless clients require an encryption salt.', 0, $invalidArgumentException);
        }

        return static::STATELESS_PREFIX . rtrim(strtr(base64_encode($cipher), '+/', '-_'), '=');
    }

    /**
     * Create a personal-access grant client.
     *
     * @param string $name Client name
     * @param string|null $provider Provider name
     * @return \Crustum\Tessera\Model\Entity\Client
     */
    public function createPersonalAccessGrantClient(string $name, ?string $provider = null): Client
    {
        return $this->create($name, ['personal_access'], [], $provider);
    }

    /**
     * Create a password grant client (with refresh token).
     *
     * @param string $name Client name
     * @param string|null $provider Provider name
     * @param bool $confidential Whether the client has a secret
     * @return \Crustum\Tessera\Model\Entity\Client
     */
    public function createPasswordGrantClient(
        string $name,
        ?string $provider = null,
        bool $confidential = false,
    ): Client {
        return $this->create($name, ['password', 'refresh_token'], [], $provider, $confidential);
    }

    /**
     * Create a client-credentials grant client.
     *
     * @param string $name Client name
     * @return \Crustum\Tessera\Model\Entity\Client
     */
    public function createClientCredentialsGrantClient(string $name): Client
    {
        return $this->create($name, ['client_credentials']);
    }

    /**
     * Create an implicit grant client.
     *
     * @param string $name Client name
     * @param list<string> $redirectUris Redirect URIs
     * @return \Crustum\Tessera\Model\Entity\Client
     */
    public function createImplicitGrantClient(string $name, array $redirectUris): Client
    {
        return $this->create($name, ['implicit'], $redirectUris, null, false);
    }

    /**
     * Create a device-authorization grant client.
     *
     * @param string $name Client name
     * @param bool $confidential Whether the client has a secret
     * @param \Crustum\Tessera\Contracts\OAuthenticatable|null $user Owner
     * @return \Crustum\Tessera\Model\Entity\Client
     */
    public function createDeviceAuthorizationGrantClient(
        string $name,
        bool $confidential = true,
        ?OAuthenticatable $user = null,
    ): Client {
        return $this->create(
            $name,
            ['urn:ietf:params:oauth:grant-type:device_code', 'refresh_token'],
            [],
            null,
            $confidential,
            $user,
        );
    }

    /**
     * Create an authorization-code grant client (optionally with device flow).
     *
     * @param string $name Client name
     * @param list<string> $redirectUris Redirect URIs
     * @param bool $confidential Whether the client has a secret
     * @param \Crustum\Tessera\Contracts\OAuthenticatable|null $user Owner
     * @param bool $enableDeviceFlow Whether to enable device code grant
     * @return \Crustum\Tessera\Model\Entity\Client
     */
    public function createAuthorizationCodeGrantClient(
        string $name,
        array $redirectUris,
        bool $confidential = true,
        ?OAuthenticatable $user = null,
        bool $enableDeviceFlow = false,
    ): Client {
        $grantTypes = ['authorization_code', 'refresh_token'];

        if ($enableDeviceFlow) {
            $grantTypes[] = 'urn:ietf:params:oauth:grant-type:device_code';
        }

        return $this->create($name, $grantTypes, $redirectUris, null, $confidential, $user);
    }

    /**
     * Update a client's name and redirect URIs.
     *
     * @param \Crustum\Tessera\Model\Entity\Client $client Client
     * @param string $name Name
     * @param list<string> $redirectUris Redirect URIs
     * @return bool
     */
    public function update(Client $client, string $name, array $redirectUris): bool
    {
        $client->set('name', $name);
        $client->set('redirect_uris', $redirectUris);

        return (bool)Tessera::clientsTable()->save($client);
    }

    /**
     * Issue a new client secret and persist it.
     *
     * @param \Crustum\Tessera\Model\Entity\Client $client Client
     * @return bool
     */
    public function regenerateSecret(Client $client): bool
    {
        $client->set('secret', Security::randomString(40));

        return (bool)Tessera::clientsTable()->save($client);
    }

    /**
     * Revoke the client and all of its access and refresh tokens.
     *
     * @param \Crustum\Tessera\Model\Entity\Client $client Client
     * @return void
     */
    public function delete(Client $client): void
    {
        $tokens = Tessera::tokensTable()->find()
            ->contain(['RefreshTokens'])
            ->where(['client_id' => $client->id])
            ->all();

        foreach ($tokens as $token) {
            if (!$token instanceof Token) {
                continue;
            }

            $refresh = $token->get('refresh_token');
            if ($refresh instanceof RefreshToken) {
                Tessera::refreshTokensTable()->revoke($refresh);
            }

            Tessera::tokensTable()->revoke($token);
        }

        $client->set('revoked', true);
        Tessera::clientsTable()->saveOrFail($client);
    }
}
