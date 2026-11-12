<?php

use App\Models\Server;
use App\Models\Site;
use App\Services\Companion\CompanionInstaller;
use App\Services\Companion\CompanionTarballBuilder;
use App\Services\Sites\SiteUserName;
use App\Services\Sites\WpConfigExtractor;
use App\Services\Ssh\SshClient;

it('accepts the system user names Linux and hosting panels create, dots included', function (string $user) {
    expect(SiteUserName::isValid($user))->toBeTrue();
})->with(['example', 'example.com', 'site_user', 'Site-1', '_svc', str_repeat('a', 32)]);

it('rejects names that are not safe or not valid', function (?string $user) {
    expect(SiteUserName::isValid($user))->toBeFalse();
})->with([null, '', '-u', '1abc', 'a b', 'a;b', 'a$b', str_repeat('a', 33), "a\nb", '../x']);

it('lets Companion install proceed for a site user containing a dot', function () {
    $server = Server::factory()->create(['ssh_password' => 'sudo-pass']);
    $site = Site::factory()->create(['server_id' => $server->id, 'is_wordpress' => true, 'site_user' => 'example.com']);

    $method = new ReflectionMethod(CompanionInstaller::class, 'preflight');
    $result = $method->invoke(new CompanionInstaller(Mockery::mock(SshClient::class), Mockery::mock(CompanionTarballBuilder::class)), $site);

    expect($result)->toBeNull();
});

it('refuses to read wp-config.php when the site user is unusable instead of reading it as someone else', function () {
    $server = Server::factory()->create(['ssh_password' => 'sudo-pass']);
    $site = Site::factory()->create(['server_id' => $server->id, 'site_user' => 'bad user', 'wp_path' => '/sites/x.example.com/files']);

    $ssh = Mockery::mock(SshClient::class);
    $ssh->shouldNotReceive('execPrivileged');
    $ssh->shouldNotReceive('exec');

    expect(fn () => (new WpConfigExtractor($ssh))->readWpConfig($site, '/sites/x.example.com/files/wp-config.php'))
        ->toThrow(RuntimeException::class, 'no valid site_user');
});
