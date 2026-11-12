<?php

use App\Models\Server;
use App\Models\Site;
use App\Services\Sites\SiteMySqlClient;
use App\Services\Sites\WpConfigExtractor;
use App\Services\Ssh\SshClient;

function mysqlFailureSite(array $overrides = []): Site
{
    $server = Server::factory()->create();

    return Site::factory()->create(array_merge([
        'server_id' => $server->id,
        'db_name' => 'wp_db',
        'db_user' => 'wp_user',
        'db_password' => 'pw',
        'db_host' => 'localhost',
    ], $overrides));
}

it('treats a non-zero mysql exit as an error, not as an empty result', function (string $raw) {
    $site = mysqlFailureSite();
    test()->mock(SshClient::class)->shouldReceive('execWithStdin')->andReturn($raw);

    expect(fn () => app(SiteMySqlClient::class)->listTables($site, 'wp_'))->toThrow(RuntimeException::class);
})->with([
    'command not found' => ["bash: line 1: mysql: command not found\n__CLOCKWORK_MYSQL_EXIT__:127\n"],
    'unknown option' => ["mysql: unknown option '--disable-local-infile'\n__CLOCKWORK_MYSQL_EXIT__:7\n"],
    'no sentinel at all' => ["mktemp: failed to create file\n"],
]);

it('returns rows when mysql exits 0', function () {
    $site = mysqlFailureSite();
    test()->mock(SshClient::class)->shouldReceive('execWithStdin')->andReturn("Tables_in_wp_db (wp\\_%)\nwp_options\n__CLOCKWORK_MYSQL_EXIT__:0\n");

    expect(app(SiteMySqlClient::class)->listTables($site, 'wp_'))->toBe(['wp_options']);
});

it('accepts a db_host containing an underscore', function () {
    $site = mysqlFailureSite(['db_host' => 'mysql_primary']);
    test()->mock(SshClient::class)->shouldReceive('execWithStdin')->andReturn("v\n8.0\n__CLOCKWORK_MYSQL_EXIT__:0\n");

    expect(app(SiteMySqlClient::class)->ping($site)['ok'])->toBeTrue();
});

it('decodes escaped quotes and backslashes in wp-config.php string values', function () {
    $parsed = (new WpConfigExtractor(Mockery::mock(SshClient::class)))->parse(<<<'PHP'
<?php
define( 'DB_NAME', 'wp_db' );
define( 'DB_USER', "say \"hi\"" );
define( 'DB_PASSWORD', 'it\'s \\ here' );
define( 'DB_HOST', 'localhost' );
PHP);

    expect($parsed['db_password'])->toBe("it's \\ here")
        ->and($parsed['db_user'])->toBe('say "hi"');
});
