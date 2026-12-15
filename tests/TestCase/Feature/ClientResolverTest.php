<?php
declare(strict_types=1);

namespace Crustum\Tessera\Test\TestCase\Feature;

use Cake\Utility\Text;
use Crustum\Tessera\ClientRepository;
use Crustum\Tessera\Model\Entity\Client;
use Crustum\Tessera\Tessera;
use TestApp\Model\Entity\User;

/**
 * Client resolver Feature coverage.
 */
class ClientResolverTest extends TesseraTestCase
{
    private const CLIENT_URL = 'https://client.example.com/oauth/metadata.json';

    private const CALLBACK = 'https://client.example.com/callback';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Tessera::tokensCan(['read' => 'Read']);
        Tessera::authorizationView(static fn(array $params): array => $params);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Tessera::resolveClientsUsing(null);
        Tessera::$authorizationView = null;
        Tessera::tokensCan([]);

        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testUrlClientIdCanBeResolvedThroughTheAuthorizationCodeFlow(): void
    {
        $client = (new ClientRepository())->createAuthorizationCodeGrantClient(
            'Example',
            [self::CALLBACK],
            confidential: false,
        );

        Tessera::resolveClientsUsing(
            static fn(string|int $id): ?Client => $id === self::CLIENT_URL
                ? Tessera::clientsTable()->get((string)$client->get('id'))
                : null,
        );

        $user = $this->createUser();
        [$code, $verifier, $redirect] = $this->authorize(self::CLIENT_URL, $client->get('redirect_uris')[0], $user);

        $codeRow = Tessera::authCodesTable()->find()->first();
        $this->assertNotNull($codeRow);
        $this->assertSame((string)$client->get('id'), (string)$codeRow->get('client_id'));

        $this->clearSession();
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => $redirect,
            'code' => $code,
            'code_verifier' => $verifier,
        ]);

        $this->assertResponseOk();
        $tokens = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($tokens);
        $this->assertArrayHasKey('access_token', $tokens);

        $tokenRow = Tessera::tokensTable()->find()->where(['client_id' => (string)$client->get('id')])->first();
        $this->assertNotNull($tokenRow);
        $this->assertSame((string)$client->get('id'), (string)$tokenRow->get('client_id'));

        $this->clearSession();
        $this->configRequest([
            'headers' => ['Authorization' => 'Bearer ' . $tokens['access_token']],
        ]);
        $this->get('/token-info');

        $this->assertResponseOk();
        $info = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($info);
        $this->assertSame((string)$client->get('id'), $info['oauth_client_id']);
        $this->assertEquals($user->id, $info['oauth_user_id']);
        $this->assertSame((string)$client->get('id'), $info['oauth_client_id']);

        $this->clearSession();
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => self::CLIENT_URL,
            'refresh_token' => $tokens['refresh_token'],
        ]);

        $this->assertResponseOk();
        $refreshed = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($refreshed);
        $this->assertArrayHasKey('access_token', $refreshed);
        $this->assertSame(1, Tessera::tokensTable()->find()->where(['revoked' => false])->count());
    }

    /**
     * @return void
     */
    public function testRefreshTokenIsRejectedForAUrlResolvingToAnotherClient(): void
    {
        $clients = new ClientRepository();
        $client = $clients->createAuthorizationCodeGrantClient('Example', [self::CALLBACK], confidential: false);
        $other = $clients->createAuthorizationCodeGrantClient('Other', ['https://other.example.com/callback'], confidential: false);

        Tessera::resolveClientsUsing(static fn(string|int $id): ?Client => match ($id) {
            self::CLIENT_URL => Tessera::clientsTable()->get((string)$client->get('id')),
            'https://other.example.com/metadata.json' => Tessera::clientsTable()->get((string)$other->get('id')),
            default => null,
        });

        [$code, $verifier, $redirect] = $this->authorize(self::CLIENT_URL, $client->get('redirect_uris')[0], $this->createUser());

        $this->clearSession();
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => $redirect,
            'code' => $code,
            'code_verifier' => $verifier,
        ]);
        $this->assertResponseOk();
        $tokens = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($tokens);

        $this->clearSession();
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => 'https://other.example.com/metadata.json',
            'refresh_token' => $tokens['refresh_token'],
        ]);

        $this->assertResponseCode(400);
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);
        $this->assertSame('invalid_grant', $json['error']);
    }

    /**
     * @return void
     */
    public function testUnsavedClientIsOnlyPersistedWhenAUserApproves(): void
    {
        $this->resolveUnsavedClient();

        $query = http_build_query([
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => self::CALLBACK,
            'response_type' => 'code',
            'scope' => 'read',
            'code_challenge' => strtr(rtrim(base64_encode(random_bytes(32)), '='), '+/', '-_'),
            'code_challenge_method' => 'S256',
        ]);

        $this->get('/oauth/authorize?' . $query);
        $this->assertResponseCode(302);
        $this->assertStringContainsString('/login', $this->_response->getHeaderLine('Location'));
        $this->assertSame(0, Tessera::clientsTable()->find()->count());

        $user = $this->createUser();
        $this->loginAs($user);

        $this->get('/oauth/authorize?' . $query);
        $this->assertResponseOk();
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);
        $this->assertArrayHasKey('authToken', $json);
        $this->assertSame(0, Tessera::clientsTable()->find()->count());

        $this->syncSession();
        $this->_sendRequest('/oauth/authorize', 'DELETE', ['auth_token' => $json['authToken']]);
        $this->assertResponseCode(302);
        $this->assertSame(0, Tessera::clientsTable()->find()->count());
        $this->assertSame(0, Tessera::authCodesTable()->find()->count());

        [$code, $verifier, $redirect] = $this->authorize(self::CLIENT_URL, self::CALLBACK, $user);

        $client = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($client);
        $this->assertSame(self::CLIENT_URL, $client->get('name'));
        $codeRow = Tessera::authCodesTable()->find()->first();
        $this->assertNotNull($codeRow);
        $this->assertSame((string)$client->get('id'), (string)$codeRow->get('client_id'));

        $this->clearSession();
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => $redirect,
            'code' => $code,
            'code_verifier' => $verifier,
        ]);
        $this->assertResponseOk();
        $tokens = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($tokens);

        $tokenRow = Tessera::tokensTable()->find()->where(['client_id' => (string)$client->get('id')])->first();
        $this->assertNotNull($tokenRow);
        $this->assertSame((string)$client->get('id'), (string)$tokenRow->get('client_id'));

        $this->clearSession();
        $this->configRequest([
            'headers' => ['Authorization' => 'Bearer ' . $tokens['access_token']],
        ]);
        $this->get('/token-info');
        $this->assertResponseOk();
        $info = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($info);
        $this->assertSame((string)$client->get('id'), $info['oauth_client_id']);

        $this->authorize(self::CLIENT_URL, self::CALLBACK, $this->createUser());
        $this->assertSame(1, Tessera::clientsTable()->find()->count());
    }

    /**
     * @return void
     */
    public function testUnsavedClientCannotUseOtherGrants(): void
    {
        $this->resolveUnsavedClient([
            'secret' => 'secret',
            'grant_types' => ['authorization_code', 'implicit', 'password', 'urn:ietf:params:oauth:grant-type:device_code'],
        ]);

        $this->post('/oauth/device/code', ['client_id' => self::CLIENT_URL]);
        $this->assertResponseCode(400);
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);
        $this->assertSame('unauthorized_client', $json['error']);

        $this->assertSame(0, Tessera::clientsTable()->find()->count());

        [$code, $verifier, $redirect] = $this->authorize(self::CLIENT_URL, self::CALLBACK, $this->createUser());

        $client = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($client);

        $this->assertSame(['authorization_code', 'refresh_token'], $client->get('grant_types'));
        $this->assertFalse($client->confidential());
        $this->assertNull($client->get('provider'));

        $this->clearSession();
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => $redirect,
            'code' => $code,
            'code_verifier' => $verifier,
        ]);
        $this->assertResponseOk();
    }

    /**
     * @return void
     */
    public function testUnsavedClientIsThirdParty(): void
    {
        $this->resolveUnsavedClient();

        $repository = new ClientRepository();

        $found = $repository->find(self::CLIENT_URL);
        $this->assertNotNull($found);
        $this->assertFalse($found->firstParty());

        $this->authorize(self::CLIENT_URL, self::CALLBACK, $this->createUser());

        $stored = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($stored);
        $this->assertFalse($stored->firstParty());
    }

    /**
     * @return void
     */
    public function testUnsavedClientIsStoredOnceUnderADeterministicKey(): void
    {
        $this->resolveUnsavedClient(fresh: true);

        [$code, $verifier, $redirect] = $this->authorize(self::CLIENT_URL, self::CALLBACK, $this->createUser());

        $this->authorize(self::CLIENT_URL, self::CALLBACK, $this->createUser());

        $client = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($client);
        $this->assertTrue($client->stateless());

        $this->clearSession();
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => $redirect,
            'code' => $code,
            'code_verifier' => $verifier,
        ]);
        $this->assertResponseOk();

        $keys = Tessera::tokensTable()->find()
            ->select(['client_id'])
            ->distinct()
            ->where(['client_id' => (string)$client->get('id')])
            ->all()
            ->extract('client_id')
            ->toList();
        $this->assertSame([(string)$client->get('id')], array_map(strval(...), $keys));
    }

    /**
     * @return void
     */
    public function testResolverReceivesTheStoredClient(): void
    {
        $received = [];

        Tessera::resolveClientsUsing(static function (string $id, ?Client $stored) use (&$received): ?Client {
            $received[] = $stored?->get('id');

            return $stored ?? Tessera::clientsTable()->newEntity([
                'name' => $id,
                'redirect_uris' => [self::CALLBACK],
            ]);
        });

        $this->authorize(self::CLIENT_URL, self::CALLBACK, $this->createUser());

        $client = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($client);

        $received = [];

        Tessera::resolveClientsUsing(static function (string $id, ?Client $stored) use (&$received): ?Client {
            $received[] = $stored?->get('id');

            if ($stored instanceof Client) {
                $stored->set('revoked', true);

                return Tessera::clientsTable()->saveOrFail($stored);
            }

            return null;
        });

        $this->assertNull((new ClientRepository())->findActive(self::CLIENT_URL));
        $this->assertSame([(string)$client->get('id')], array_map(strval(...), $received));

        $fresh = Tessera::clientsTable()->get((string)$client->get('id'));
        $this->assertTrue((bool)$fresh->get('revoked'));
    }

    /**
     * @return void
     */
    public function testDeletedUnsavedClientIsNotRecreated(): void
    {
        $this->resolveUnsavedClient(fresh: true);

        $this->authorize(self::CLIENT_URL, self::CALLBACK, $this->createUser());

        $stored = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($stored);
        Tessera::clientsTable()->delete($stored);

        $this->assertNull((new ClientRepository())->find(self::CLIENT_URL));
    }

    /**
     * @return void
     */
    public function testCodeIsNotIssuedWhenTheRedirectUriIsNoLongerRegistered(): void
    {
        $this->resolveUnsavedClient(fresh: true);

        $this->loginAs($this->createUser());

        $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => self::CALLBACK,
            'response_type' => 'code',
            'code_challenge' => strtr(rtrim(base64_encode(random_bytes(32)), '='), '+/', '-_'),
            'code_challenge_method' => 'S256',
        ]));
        $this->assertResponseOk();
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);

        $this->resolveUnsavedClient(['redirect_uris' => ['https://client.example.com/other']], fresh: true);

        $this->syncSession();
        $this->post('/oauth/authorize', ['auth_token' => $json['authToken']]);
        $this->assertResponseCode(401);
        $error = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($error);
        $this->assertSame('access_denied', $error['error']);

        $this->assertSame(0, Tessera::authCodesTable()->find()->count());
        $this->assertSame(0, Tessera::clientsTable()->find()->count());
    }

    /**
     * @return void
     */
    public function testCodeIsNotIssuedToAnUnregisteredDefaultRedirectUri(): void
    {
        $this->resolveUnsavedClient(fresh: true);

        $this->loginAs($this->createUser());

        $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => self::CLIENT_URL,
            'response_type' => 'code',
            'code_challenge' => strtr(rtrim(base64_encode(random_bytes(32)), '='), '+/', '-_'),
            'code_challenge_method' => 'S256',
        ]));
        $this->assertResponseOk();
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);

        $this->resolveUnsavedClient(['redirect_uris' => ['https://client.example.com/other']], fresh: true);

        $this->syncSession();
        $this->post('/oauth/authorize', ['auth_token' => $json['authToken']]);
        $this->assertResponseCode(401);
        $error = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($error);
        $this->assertSame('access_denied', $error['error']);

        $this->assertSame(0, Tessera::authCodesTable()->find()->count());
        $this->assertSame(0, Tessera::clientsTable()->find()->count());
    }

    /**
     * @return void
     */
    public function testUnsavedClientOnlyStoresKnownColumns(): void
    {
        Tessera::resolveClientsUsing(static function (string $id, ?Client $stored): ?Client {
            if ($stored instanceof Client) {
                return $stored;
            }

            $client = Tessera::clientsTable()->newEntity([
                'redirect_uris' => [self::CALLBACK],
            ]);
            $client->set('logo_uri', 'https://client.example.com/logo.png');

            return $client;
        });

        $this->authorize(self::CLIENT_URL, self::CALLBACK, $this->createUser());

        $client = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($client);

        $this->assertSame(self::CLIENT_URL, $client->get('name'));
        $this->assertArrayNotHasKey('logo_uri', $client->toArray());
    }

    /**
     * @return void
     */
    public function testResolverIsNotCachedAcrossResolvers(): void
    {
        $repository = new ClientRepository();

        $this->resolveUnsavedClient(['name' => 'First'], fresh: true);
        $this->assertSame('First', (string)$repository->find(self::CLIENT_URL)?->get('name'));

        $this->resolveUnsavedClient(['name' => 'Second'], fresh: true);
        $this->assertSame('Second', (string)$repository->find(self::CLIENT_URL)?->get('name'));
    }

    /**
     * @return void
     */
    public function testDefaultLookupIsUsedWhenTheResolverReturnsNull(): void
    {
        $client = (new ClientRepository())->createAuthorizationCodeGrantClient(
            'Example',
            [self::CALLBACK],
            confidential: false,
        );

        Tessera::resolveClientsUsing(static fn(string|int $id): ?Client => null);

        $this->loginAs($this->createUser());

        $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => (string)$client->get('redirect_uris')[0],
            'response_type' => 'code',
            'code_challenge' => strtr(rtrim(base64_encode(random_bytes(32)), '='), '+/', '-_'),
            'code_challenge_method' => 'S256',
        ]));
        $this->assertResponseCode(401);
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);
        $this->assertSame('invalid_client', $json['error']);

        $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => (string)$client->get('id'),
            'redirect_uri' => (string)$client->get('redirect_uris')[0],
            'response_type' => 'code',
            'code_challenge' => strtr(rtrim(base64_encode(random_bytes(32)), '='), '+/', '-_'),
            'code_challenge_method' => 'S256',
        ]));
        $this->assertResponseOk();
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);
        $this->assertSame((string)$client->get('id'), (string)$json['client']['id']);
    }

    /**
     * @return void
     */
    public function testStatelessIdentifiersAreNotPassedToTheResolver(): void
    {
        $resolved = [];

        Tessera::resolveClientsUsing(static function (string|int $id) use (&$resolved): ?Client {
            $resolved[] = $id;

            return null;
        });

        $clientId = (new ClientRepository())
            ->createStatelessAuthorizationCodeGrantClient('Example', [self::CALLBACK]);

        $this->authorize($clientId, self::CALLBACK, $this->createUser());

        $client = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($client);

        $codeRow = Tessera::authCodesTable()->find()->first();
        $this->assertNotNull($codeRow);
        $this->assertSame((string)$client->get('id'), (string)$codeRow->get('client_id'));
        $this->assertNotContains($clientId, $resolved);
    }

    /**
     * @return void
     */
    public function testIsResolvableIdentifierMatrix(): void
    {
        $repository = new ClientRepository();

        $this->assertFalse($repository->isResolvableIdentifier(self::CLIENT_URL));

        Tessera::resolveClientsUsing(static fn(string $id): ?Client => null);

        $this->assertTrue($repository->isResolvableIdentifier(self::CLIENT_URL));
        $this->assertFalse($repository->isResolvableIdentifier(Text::uuid()));

        $stateless = $repository->createStatelessAuthorizationCodeGrantClient('Example', [self::CALLBACK]);
        $this->assertFalse($repository->isResolvableIdentifier($stateless));

        Tessera::$clientUuids = false;
        try {
            $this->assertFalse($repository->isResolvableIdentifier(self::CLIENT_URL));
        } finally {
            Tessera::$clientUuids = true;
        }
    }

    /**
     * @return void
     */
    public function testUrlClientIdResolvesToStoredClient(): void
    {
        $stored = (new ClientRepository())->createAuthorizationCodeGrantClient(
            'Example',
            [self::CALLBACK],
            confidential: false,
        );

        Tessera::resolveClientsUsing(
            static fn(string $id): ?Client => $id === self::CLIENT_URL
                ? Tessera::clientsTable()->get((string)$stored->get('id'))
                : null,
        );

        $resolved = (new ClientRepository())->find(self::CLIENT_URL);
        $this->assertNotNull($resolved);
        $this->assertFalse($resolved->isNew());
        $this->assertSame((string)$stored->get('id'), (string)$resolved->get('id'));
    }

    /**
     * @return void
     */
    public function testNullResolverResultReturnsNull(): void
    {
        Tessera::resolveClientsUsing(static fn(string $id): ?Client => null);

        $this->assertNull((new ClientRepository())->find(self::CLIENT_URL));
    }

    /**
     * @return void
     */
    public function testUnsavedResolvedClientIsRestrictedToAuthorizationCodeGrant(): void
    {
        Tessera::resolveClientsUsing(static function (string $id): ?Client {
            $table = Tessera::clientsTable();

            return $table->newEntity([
                'name' => 'Resolved ' . $id,
                'secret' => 'should-be-cleared',
                'provider' => 'users',
                'revoked' => false,
                'redirect_uris' => [self::CALLBACK],
                'grant_types' => ['authorization_code', 'client_credentials'],
            ]);
        });

        $resolved = (new ClientRepository())->find(self::CLIENT_URL);
        $this->assertNotNull($resolved);
        $this->assertTrue($resolved->isNew());
        $this->assertNull($resolved->get('secret'));
        $this->assertNull($resolved->get('provider'));
        $this->assertSame(['authorization_code', 'refresh_token'], $resolved->get('grant_types'));
        $this->assertSame(0, Tessera::clientsTable()->find()->count());
    }

    /**
     * Resolve the client URL to an unsaved client with the given attributes.
     *
     * @param array<string, mixed> $attributes Extra entity attributes
     * @param bool $fresh Always build a new unsaved client
     * @return void
     */
    protected function resolveUnsavedClient(array $attributes = [], bool $fresh = false): void
    {
        Tessera::resolveClientsUsing(static fn(string $id, ?Client $stored): ?Client => match (true) {
            $id !== self::CLIENT_URL => null,
            !$fresh && $stored instanceof Client => $stored,
            default => Tessera::clientsTable()->newEntity([
                'name' => self::CLIENT_URL,
                'redirect_uris' => [self::CALLBACK],
                'grant_types' => ['authorization_code', 'refresh_token'],
                ...$attributes,
            ]),
        });
    }

    /**
     * Authorize the given client identifier and return the code, code verifier and redirect URI.
     *
     * @param string $clientId Client identifier
     * @param string $redirect Redirect URI
     * @param \TestApp\Model\Entity\User $user User
     * @return array{string, string, string}
     */
    protected function authorize(string $clientId, string $redirect, User $user): array
    {
        $verifier = Text::uuid() . Text::uuid() . Text::uuid();

        $this->loginAs($user);

        $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'read',
            'state' => Text::uuid(),
            'code_challenge' => strtr(rtrim(base64_encode(hash('sha256', $verifier, true)), '='), '+/', '-_'),
            'code_challenge_method' => 'S256',
        ]));
        $this->assertResponseOk();
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);

        $this->syncSession();
        $this->post('/oauth/authorize', ['auth_token' => $json['authToken']]);
        $this->assertResponseCode(302);

        $location = $this->_response->getHeaderLine('Location');
        parse_str((string)parse_url($location, PHP_URL_QUERY), $params);
        $this->assertArrayHasKey('code', $params);

        return [$params['code'], $verifier, $redirect];
    }
}
