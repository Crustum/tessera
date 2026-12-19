<?php
declare(strict_types=1);

namespace Crustum\Tessera\Test\TestCase\Unit\Controller;

use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\TestSuite\TestCase;
use Crustum\Tessera\Controller\AccessTokenController;
use Crustum\Tessera\Exception\OAuthServerException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException as LeagueException;

/**
 * AccessTokenController unit tests.
 */
class AccessTokenControllerTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * @return void
     */
    public function testATokenCanBeIssued(): void
    {
        $request = new ServerRequest();
        $controller = new AccessTokenController($request);
        $controller->setRequest($request);

        $psrResponse = new Response();
        $psrResponse->getBody()->write(json_encode(['access_token' => 'access-token']));

        $server = Double::for(AuthorizationServer::class);
        $server->allows('respondToAccessTokenRequest')
            ->with($request, Argument::type(Response::class))
            ->returns($psrResponse);

        $response = $controller->issueToken($server);

        $this->assertSame('{"access_token":"access-token"}', (string)$response->getBody());
    }

    /**
     * @return void
     */
    public function testExceptionsAreHandled(): void
    {
        $request = new ServerRequest();
        $controller = new AccessTokenController($request);
        $controller->setRequest($request);

        $server = Double::for(AuthorizationServer::class);
        $server->allows('respondToAccessTokenRequest')
            ->with($request, Argument::type(Response::class))
            ->throws(LeagueException::invalidCredentials());

        $this->expectException(OAuthServerException::class);

        $controller->issueToken($server);
    }
}
