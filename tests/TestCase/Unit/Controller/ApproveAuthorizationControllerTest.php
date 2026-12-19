<?php
declare(strict_types=1);

namespace Crustum\Tessera\Test\TestCase\Unit\Controller;

use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\TestSuite\TestCase;
use Crustum\Tessera\Controller\ApproveAuthorizationController;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;

/**
 * ApproveAuthorizationController unit tests.
 */
class ApproveAuthorizationControllerTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * @return void
     */
    public function testCompleteAuthorizationRequest(): void
    {
        $server = Double::for(AuthorizationServer::class);

        $authRequest = new AuthorizationRequest();
        $authRequest->setGrantTypeId('authorization_code');

        $request = new ServerRequest();
        $request = $request->withParsedBody(['auth_token' => 'foo']);

        $session = $request->getSession();
        $session->write('authToken', 'foo');
        $session->write('authRequest', serialize($authRequest));

        $controller = new ApproveAuthorizationController($request);
        $controller->setRequest($request);

        $psrResponse = new Response();
        $psrResponse->getBody()->write('response');

        $server->allows('completeAuthorizationRequest')
            ->with(
                Argument::satisfies(
                    static fn(AuthorizationRequest $request): bool => $request->isAuthorizationApproved(),
                ),
                Argument::type(Response::class),
            )
            ->returns($psrResponse);

        $response = $controller->approve($server);

        $this->assertSame('response', (string)$response->getBody());
    }
}
