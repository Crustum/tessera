<?php
declare(strict_types=1);

namespace Crustum\Tessera\Test\TestCase\Feature;

use Cake\Cache\Cache;
use Cake\ORM\TableRegistry;
use Cake\Utility\Security;
use Cake\Utility\Text;
use Crustum\Tessera\ClientRepository;
use Crustum\Tessera\ClientRepository as ClientModelRepository;
use Crustum\Tessera\Model\Entity\Client;
use Crustum\Tessera\Tessera;
use DateInterval;
use LogicException;
use TestApp\Model\Entity\User;

/**
 * Stateless authorization-code client Feature coverage.
 */
class StatelessClientTest extends TesseraTestCase
{
    private const REDIRECT = 'https://client.example.com/callback';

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
        Tessera::$clientUuids = true;
        Tessera::$implicitGrantEnabled = false;
        Tessera::$statelessClientsExpireIn = null;
        Tessera::$authorizationView = null;
        Tessera::tokensCan([]);
        \Cake\Chronos\Chronos::setTestNow();

        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testStatelessClientCompletesTheAuthorizationCodeFlow(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->assertStringStartsWith(ClientRepository::STATELESS_PREFIX, $clientId);
        $this->assertSame(0, Tessera::clientsTable()->find()->count());

        $user = $this->createUser();
        [$code, $verifier] = $this->authorize($clientId, $user);

        $client = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($client);
        $this->assertSame('Example', $client->get('name'));
        $this->assertSame([self::REDIRECT], $client->get('redirect_uris'));
        $this->assertSame(['authorization_code', 'refresh_token'], $client->get('grant_types'));
        $this->assertNull($client->get('secret'));

        $codeRow = Tessera::authCodesTable()->find()->first();
        $this->assertNotNull($codeRow);
        $this->assertSame((string)$client->get('id'), (string)$codeRow->get('client_id'));

        $this->clearSession();
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => $code,
            'code_verifier' => $verifier,
        ]);

        $this->assertResponseOk();
        $tokens = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($tokens);
        $this->assertArrayHasKey('access_token', $tokens);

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

        $this->clearSession();
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
        ]);

        $this->assertResponseOk();
        $refreshed = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($refreshed);
        $this->assertArrayHasKey('access_token', $refreshed);
        $this->assertArrayHasKey('refresh_token', $refreshed);
    }

    /**
     * @return void
     */
    public function testNothingIsStoredUntilTheUserApproves(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId));
        $this->assertResponseCode(302);
        $this->assertStringContainsString('/login', $this->_response->getHeaderLine('Location'));
        $this->assertSame(0, Tessera::clientsTable()->find()->count());

        $this->loginAs($this->createUser());

        $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId));
        $this->assertResponseOk();
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);
        $this->assertSame('Example', $json['client']['name']);
        $this->assertArrayHasKey('authToken', $json);
        $this->assertSame(0, Tessera::clientsTable()->find()->count());

        $this->syncSession();
        $this->_sendRequest('/oauth/authorize', 'DELETE', ['auth_token' => $json['authToken']]);
        $this->assertResponseCode(302);
        $this->assertSame(0, Tessera::clientsTable()->find()->count());
        $this->assertSame(0, Tessera::authCodesTable()->find()->count());
    }

    /**
     * @return void
     */
    public function testTheSameIdentifierReusesTheStoredClient(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->authorize($clientId, $this->createUser());
        $this->authorize($clientId, $this->createUser());

        $this->assertSame(1, Tessera::clientsTable()->find()->count());
        $this->assertSame(1, Tessera::authCodesTable()->find()->select(['client_id'])->distinct()->count());
    }

    /**
     * @return void
     */
    public function testEquivalentEncodingsOfAnIdentifierUseTheSameClient(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->authorize($clientId, $this->createUser());

        $stored = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($stored);
        $stored->set('revoked', true);
        Tessera::clientsTable()->saveOrFail($stored);

        $raw = base64_decode(strtr(substr($clientId, strlen(ClientRepository::STATELESS_PREFIX)), '-_', '+/'), true);
        $this->assertIsString($raw);
        $outer = json_decode($raw, true);

        $variants = [
            $clientId . '==',
            substr($clientId, 0, 10) . '.' . substr($clientId, 10),
            ClientRepository::STATELESS_PREFIX . rtrim(strtr(base64_encode((string)json_encode($outer, JSON_PRETTY_PRINT)), '+/', '-_'), '='),
        ];

        foreach ($variants as $variant) {
            $this->assertNull($this->clients()->findActive($variant));
        }

        $this->assertSame(1, Tessera::clientsTable()->find()->count());
    }

    /**
     * @return void
     */
    public function testEachRegistrationGetsItsOwnClient(): void
    {
        $first = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);
        $second = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->assertNotSame($first, $second);

        $this->authorize($first, $this->createUser());
        $this->authorize($second, $this->createUser());

        $this->assertSame(2, Tessera::clientsTable()->find()->count());
    }

    /**
     * @return void
     */
    public function testRevokedClientCannotBeUsed(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        [$code, $verifier] = $this->authorize($clientId, $this->createUser());

        $stored = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($stored);
        $stored->set('revoked', true);
        Tessera::clientsTable()->saveOrFail($stored);

        $this->clearSession();
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => $code,
            'code_verifier' => $verifier,
        ]);

        $this->assertResponseCode(401);
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);
        $this->assertSame('invalid_client', $json['error']);

        $this->loginAs($this->createUser());
        $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId));
        $this->assertResponseCode(401);
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);
        $this->assertSame('invalid_client', $json['error']);

        $this->assertSame(1, Tessera::clientsTable()->find()->count());
    }

    /**
     * @return void
     */
    public function testDeletedClientCannotBeUsed(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->authorize($clientId, $this->createUser());

        $stored = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($stored);
        Tessera::clientsTable()->delete($stored);

        $this->loginAs($this->createUser());
        $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId));
        $this->assertResponseCode(401);
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);
        $this->assertSame('invalid_client', $json['error']);

        $this->assertSame(0, Tessera::clientsTable()->find()->count());
    }

    /**
     * @return void
     */
    public function testDeletedClientWithActiveTokensIsNotRestored(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);
        $user = $this->createUser();

        [$code, $verifier] = $this->authorize($clientId, $user);

        $this->clearSession();
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => $code,
            'code_verifier' => $verifier,
        ]);
        $this->assertResponseOk();

        Tessera::authCodesTable()->deleteAll([]);
        $stored = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($stored);
        Tessera::clientsTable()->delete($stored);

        $this->loginAs($user);
        $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId));
        $this->assertResponseCode(401);
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);
        $this->assertSame('invalid_client', $json['error']);

        $this->assertSame(0, Tessera::clientsTable()->find()->count());
    }

    /**
     * @return void
     */
    public function testRefreshTokensOfADeletedClientAreNotAcceptedWhenTheClientIsRestored(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        [$code, $verifier] = $this->authorize($clientId, $this->createUser());

        $this->clearSession();
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => $code,
            'code_verifier' => $verifier,
        ]);
        $this->assertResponseOk();
        $tokens = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($tokens);

        $stored = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($stored);
        Tessera::tokensTable()->deleteAll(['client_id' => $stored->get('id')]);
        Tessera::authCodesTable()->deleteAll(['client_id' => $stored->get('id')]);
        Tessera::clientsTable()->delete($stored);

        $this->authorize($clientId, $this->createUser());

        $this->clearSession();
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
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
    public function testInvalidIdentifiersAreRejected(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);
        $encode = static fn(array|string $payload): string => ClientRepository::STATELESS_PREFIX . rtrim(strtr(base64_encode(Security::encrypt(is_string($payload) ? $payload : (string)json_encode($payload), Security::getSalt())), '+/', '-_'), '=');

        $identifiers = [
            ClientRepository::STATELESS_PREFIX,
            ClientRepository::STATELESS_PREFIX . 'foo',
            substr($clientId, 0, -4) . 'AAAA',
            $encode(['typ' => 'other', 'name' => 'Example', 'redirect_uris' => [self::REDIRECT], 'attributes' => [], 'iat' => time()]),
            $encode(['typ' => 'tessera_client', 'name' => 'Example', 'redirect_uris' => self::REDIRECT, 'attributes' => [], 'iat' => time()]),
            $encode('not json'),
        ];

        $this->loginAs($this->createUser());

        foreach ($identifiers as $identifier) {
            $this->assertNull($this->clients()->find($identifier));

            $this->get('/oauth/authorize?' . $this->authorizeQuery($identifier));
            $this->assertResponseCode(401);
            $json = json_decode((string)$this->_response->getBody(), true);
            $this->assertIsArray($json);
            $this->assertSame('invalid_client', $json['error']);
        }

        $this->assertSame(0, Tessera::clientsTable()->find()->count());
    }

    /**
     * @return void
     */
    public function testUnapprovedIdentifiersExpire(): void
    {
        Tessera::statelessClientsExpireIn(new DateInterval('P1D'));

        $unapproved = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);
        $approved = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->authorize($approved, $this->createUser());

        \Cake\I18n\DateTime::setTestNow(\Cake\I18n\DateTime::now()->addDays(2));

        try {
            $this->assertNull($this->clients()->find($unapproved));
            $this->assertNotNull($this->clients()->find($approved));

            $this->authorize($approved, $this->createUser());
            $this->assertSame(1, Tessera::clientsTable()->find()->count());
        } finally {
            \Cake\I18n\DateTime::setTestNow();
        }
    }

    /**
     * @return void
     */
    public function testUnsavedClientCannotUseOtherGrants(): void
    {
        Tessera::enableImplicitGrant();

        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->post('/oauth/device/code', ['client_id' => $clientId]);
        $this->assertResponseCode(400);
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);
        $this->assertSame('unauthorized_client', $json['error']);

        $this->loginAs($this->createUser());

        $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'token',
            'scope' => 'read',
        ]));
        $this->assertResponseCode(400);
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);
        $this->assertSame('unauthorized_client', $json['error']);

        $this->assertSame(0, Tessera::clientsTable()->find()->count());
    }

    /**
     * @return void
     */
    public function testConcurrentFirstApprovalsUseOneClient(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->loginAs($this->createUser());

        $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId));
        $this->assertResponseOk();
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);

        $unsaved = $this->clients()->find($clientId);
        $this->assertNotNull($unsaved);
        $this->assertTrue($unsaved->isNew());

        $connection = Tessera::clientsTable()->getConnection();
        $connection->insert('oauth_clients', [
            'id' => $unsaved->get('id'),
            'name' => 'Example',
            'secret' => null,
            'provider' => null,
            'redirect_uris' => (string)json_encode([self::REDIRECT]),
            'grant_types' => (string)json_encode(['authorization_code', 'refresh_token']),
            'revoked' => false,
            'created' => null,
            'modified' => null,
        ], [
            'revoked' => 'boolean',
        ]);

        $this->syncSession();
        $this->post('/oauth/authorize', ['auth_token' => $json['authToken']]);
        $this->assertResponseCode(302);

        $this->assertSame(1, Tessera::clientsTable()->find()->count());
        $codeRow = Tessera::authCodesTable()->find()->first();
        $this->assertNotNull($codeRow);
        $this->assertSame((string)$unsaved->get('id'), (string)$codeRow->get('client_id'));
    }

    /**
     * @return void
     */
    public function testAttributesAreOnlyStoredForExistingColumns(): void
    {
        $connection = Tessera::clientsTable()->getConnection();
        $connection->execute('ALTER TABLE oauth_clients ADD COLUMN logo_uri VARCHAR(255)');
        Cache::clear('_cake_model_');
        TableRegistry::getTableLocator()->clear();

        try {
            $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT], [
                'id' => 'not-the-key',
                'logo_uri' => 'https://client.example.com/logo.png',
                'unknown' => 'value',
                'secret' => 'secret',
                'revoked' => true,
                'grant_types' => ['client_credentials'],
            ]);

            $this->authorize($clientId, $this->createUser());

            $client = Tessera::clientsTable()->find()->first();
            $this->assertNotNull($client);
            $this->assertTrue((bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string)$client->get('id')));
            $this->assertSame('https://client.example.com/logo.png', $client->get('logo_uri'));
            $this->assertNull($client->get('secret'));
            $this->assertFalse((bool)$client->get('revoked'));
            $this->assertSame(['authorization_code', 'refresh_token'], $client->get('grant_types'));
        } finally {
            $connection->execute('ALTER TABLE oauth_clients DROP COLUMN logo_uri');
            Cache::clear('_cake_model_');
            TableRegistry::getTableLocator()->clear();
        }
    }

    /**
     * @return void
     */
    public function testStatelessClientsRequireUuids(): void
    {
        Tessera::$clientUuids = false;

        $this->assertFalse($this->clients()->isStatelessIdentifier(ClientRepository::STATELESS_PREFIX . 'foo'));

        $this->expectException(LogicException::class);

        $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);
    }

    /**
     * @return void
     */
    public function testStatelessClientsRequireTheGrantTypesColumn(): void
    {
        $connection = Tessera::clientsTable()->getConnection();
        $connection->execute('ALTER TABLE oauth_clients DROP COLUMN grant_types');
        Cache::clear('_cake_model_');
        TableRegistry::getTableLocator()->clear();

        try {
            $this->expectException(LogicException::class);

            $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);
        } finally {
            $connection->execute('ALTER TABLE oauth_clients ADD COLUMN grant_types JSON NOT NULL');
            Cache::clear('_cake_model_');
            TableRegistry::getTableLocator()->clear();
        }
    }

    /**
     * @return void
     */
    public function testStatelessClientsAreNeverFirstParty(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $unsaved = $this->clients()->find($clientId);
        $this->assertNotNull($unsaved);
        $this->assertTrue($unsaved->stateless());
        $this->assertFalse($unsaved->firstParty());

        $this->authorize($clientId, $this->createUser());

        $stored = Tessera::clientsTable()->find()->first();
        $this->assertNotNull($stored);
        $this->assertTrue($stored->stateless());
        $this->assertFalse($stored->firstParty());

        $regular = (new ClientRepository())->createAuthorizationCodeGrantClient('Regular', [self::REDIRECT]);
        $this->assertFalse($regular->stateless());
        $this->assertTrue($regular->firstParty());
    }

    /**
     * @return void
     */
    public function testFirstPartySkipsAuthorizationStillPromptsStatelessClients(): void
    {
        Tessera::useClientModel(StatelessFirstPartyClient::class);
        TableRegistry::getTableLocator()->clear();

        try {
            $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

            $this->loginAs($this->createUser());

            $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId));
            $this->assertResponseOk();
            $json = json_decode((string)$this->_response->getBody(), true);
            $this->assertIsArray($json);
            $this->assertSame('Example', $json['client']['name']);

            $this->assertSame(0, Tessera::authCodesTable()->find()->count());
        } finally {
            Tessera::useClientModel(Client::class);
            TableRegistry::getTableLocator()->clear();
        }
    }

    /**
     * @return \Crustum\Tessera\ClientRepository
     */
    protected function clients(): ClientModelRepository
    {
        return new ClientModelRepository();
    }

    /**
     * @param string $clientId Client identifier
     * @param string $challenge Code challenge
     * @return string
     */
    protected function authorizeQuery(string $clientId, string $challenge = ''): string
    {
        if ($challenge === '') {
            $challenge = strtr(rtrim(base64_encode(random_bytes(32)), '='), '+/', '-_');
        }

        return http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'scope' => 'read',
            'state' => Text::uuid(),
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);
    }

    /**
     * Authorize the given client identifier and return the code and code verifier.
     *
     * @param string $clientId Client identifier
     * @param \TestApp\Model\Entity\User $user User
     * @return array{string, string}
     */
    protected function authorize(string $clientId, User $user): array
    {
        $verifier = Text::uuid() . Text::uuid() . Text::uuid();
        $challenge = strtr(rtrim(base64_encode(hash('sha256', $verifier, true)), '='), '+/', '-_');

        $this->loginAs($user);

        $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId, $challenge));
        $this->assertResponseOk();
        $json = json_decode((string)$this->_response->getBody(), true);
        $this->assertIsArray($json);

        $this->syncSession();
        $this->post('/oauth/authorize', ['auth_token' => $json['authToken']]);
        $this->assertResponseCode(302);

        $location = $this->_response->getHeaderLine('Location');
        parse_str((string)parse_url($location, PHP_URL_QUERY), $params);
        $this->assertArrayHasKey('code', $params);

        return [$params['code'], $verifier];
    }
}

/**
 * Client model that skips authorization for first-party clients.
 */
class StatelessFirstPartyClient extends Client
{
    /**
     * @param object $user Authenticated user identity
     * @param list<\Crustum\Tessera\Scope> $scopes Requested scopes
     * @return bool
     */
    public function skipsAuthorization(object $user, array $scopes): bool
    {
        return $this->firstParty();
    }
}
