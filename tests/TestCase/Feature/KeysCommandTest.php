<?php
declare(strict_types=1);

namespace Crustum\Tessera\Test\TestCase\Feature;

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;

/**
 * KeysCommand Feature coverage.
 */
class KeysCommandTest extends TesseraTestCase
{
    use ConsoleIntegrationTestTrait;

    /**
     * @return void
     */
    public function testPrivateAndPublicKeysAreGenerated(): void
    {
        $this->assertFileExists(self::PUBLIC_KEY);
        $this->assertFileExists(self::PRIVATE_KEY);

        $privateKey = openssl_pkey_get_private((string)file_get_contents(self::PRIVATE_KEY));
        $publicKey = openssl_pkey_get_public((string)file_get_contents(self::PUBLIC_KEY));

        $this->assertNotFalse($privateKey);
        $this->assertNotFalse($publicKey);
        $this->assertTrue(openssl_sign('tessera', $signature, $privateKey, OPENSSL_ALGO_SHA256));
        $this->assertSame(1, openssl_verify('tessera', $signature, $publicKey, OPENSSL_ALGO_SHA256));
    }

    /**
     * @return void
     */
    public function testPrivateAndPublicKeysShouldNotBeGeneratedTwice(): void
    {
        $this->exec('tessera keys');
        $this->assertExitError();
        $this->assertErrorContains(
            'Encryption keys already exist. Use the --force option to overwrite them.',
        );
    }
}
