<?php

use App\Models\Server;
use App\Services\Ssh\SshClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiRemedy\Services\ServerTelemetryCollector;
use phpseclib3\Net\SSH2;

uses(RefreshDatabase::class);

test('telemetry redaction removes secrets from process lines', function (string $input, string $secret) {
    $sanitized = app(ServerTelemetryCollector::class)->sanitizeOutput($input);

    expect($sanitized)->not->toContain($secret)
        ->and($sanitized)->toContain('REDACTED');
})->with([
    'mysqldump --password space' => ['mysqldump --password S3cretA1 --all-databases', 'S3cretA1'],
    'mysqldump --password=' => ['mysqldump --password=S3cretA2 wp', 'S3cretA2'],
    'mysql -p space' => ['mysql -u root -p S3cretA3 wordpress', 'S3cretA3'],
    'mysql -p attached' => ['mysql -u root -pS3cretA4 wordpress', 'S3cretA4'],
    'wp-cli dbpass' => ['wp config create --dbname=wp --dbuser=wp --dbpass=S3cretA5', 'S3cretA5'],
    'wp-cli user_pass' => ['wp user create jane jane@example.com --user_pass=S3cretA6', 'S3cretA6'],
    // Assembled at run time so secret scanners don't flag the fixtures themselves.
    'http client user flag' => [implode(' ', ['cu'.'rl', '-'.'u', 'admin:S3cretA7', 'https://example.com/api']), 'S3cretA7'],
    'basic auth header' => ['wget --header "Authorization: Basic '.base64_encode('admin:S3cretA8').'" https://example.com', base64_encode('admin:S3cretA8')],
    'bearer header' => ['Authorization: Bearer abcdefghS3cretA9', 'abcdefghS3cretA9'],
    'MYSQL_PWD env' => ['MYSQL_PWD=S3cretB1 mysqldump wp', 'S3cretB1'],
    'sshpass -p' => ['sshpass -p S3cretB2 ssh jane@203.0.113.5', 'S3cretB2'],
    'CW_SUDO_PW env' => ["CW_SUDO_PW='S3cretB3' bash -c id", 'S3cretB3'],
    'password reset link' => ['GET /wp-login.php?action=rp&key=S3cretB4kEy&login=jane HTTP/1.1', 'S3cretB4kEy'],
    'url credentials' => ['rclone copy https://jane:S3cretB5@backup.example.com/x', 'S3cretB5'],
    'api key flag' => ['backup-tool --api-key S3cretB6', 'S3cretB6'],
    'openrouter key' => ['OPENROUTER=sk-or-v1-0123456789abcdefS3cretB7', 'S3cretB7'],
]);

test('telemetry redaction leaves ordinary process lines alone', function (string $input) {
    expect(app(ServerTelemetryCollector::class)->sanitizeOutput($input))->toBe($input);
})->with([
    ['php-fpm: pool example'],
    ['/usr/bin/php /sites/example.test/files/wp-cron.php --path=/sites/example.test/files'],
    ['nginx: worker process'],
    ['sudo ionice -c 3 -p 4242'],
]);

test('raw telemetry is redacted before it is truncated', function () {
    // The secret straddles the 4000-character cut, so truncating first would
    // leave a fragment the patterns no longer recognise.
    $head = "===UPTIME===\n 10:00:00 up 1 day, load average: 1.00, 1.00, 1.00\n===TOP_CPU===\n";
    $lead = "\nworker key ";
    $raw = $head.str_repeat('x', 3985 - strlen($head) - strlen($lead)).$lead
        ."sk-or-v1-0123456789abcdefghij --verbose\n===END===\n";

    $session = Mockery::mock(SSH2::class);
    $session->shouldReceive('setTimeout');
    $session->shouldReceive('exec')->andReturn($raw);
    $session->shouldReceive('disconnect');
    $ssh = Mockery::mock(SshClient::class);
    $ssh->shouldReceive('connect')->andReturn($session);
    app()->instance(SshClient::class, $ssh);

    $telemetry = app(ServerTelemetryCollector::class)->collect(Server::factory()->create());

    expect($telemetry['raw_output'])->not->toContain('sk-or-v1-01');
});

test('collected telemetry has invalid UTF-8 replaced', function () {
    $raw = "===UPTIME===\n up 1 day, load average: 1.00, 1.00, 1.00\n===NGINX_ERR===\nupstream \xff\xfe error\n===END===\n";

    $session = Mockery::mock(SSH2::class);
    $session->shouldReceive('setTimeout');
    $session->shouldReceive('exec')->andReturn($raw);
    $session->shouldReceive('disconnect');
    $ssh = Mockery::mock(SshClient::class);
    $ssh->shouldReceive('connect')->andReturn($session);
    app()->instance(SshClient::class, $ssh);

    $telemetry = app(ServerTelemetryCollector::class)->collect(Server::factory()->create());

    expect(json_encode($telemetry))->not->toBeFalse()
        ->and($telemetry['recent_errors'])->toContain('upstream');
});
