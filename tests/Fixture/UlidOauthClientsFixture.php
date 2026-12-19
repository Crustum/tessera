<?php
declare(strict_types=1);

namespace Crustum\Tessera\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;

/**
 * Empty ULID-keyed OAuth clients fixture for custom unique ID coverage.
 */
class UlidOauthClientsFixture extends TestFixture
{
    /**
     * @var string
     */
    public string $table = 'ulid_oauth_clients';

    /**
     * @var array<int, array<string, mixed>>
     */
    public array $records = [];
}
