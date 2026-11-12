<?php

namespace Modules\Kinsta;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Modules\Core\Support\SshConnector;
use phpseclib3\Net\SSH2;
use Throwable;

/**
 * SSH password for a Kinsta environment.
 *
 * Kinsta's generate-password call REPLACES the environment's SSH/SFTP
 * password. Calling it for every command (the old behaviour) rotated the
 * password on each run and broke anyone else's saved credentials for that
 * environment. So, unless an operator configured a fixed password, one is
 * generated the first time an environment is used and kept, encrypted, in
 * app_settings. It is only regenerated when the kept one stops working.
 */
class KinstaSshPasswordStore
{
    public function __construct(
        private readonly KinstaClient $client,
        private readonly ?string $configuredPassword,
    ) {}

    /**
     * Connect to the environment, regenerating a kept password once if the
     * environment no longer accepts it (someone reset it in MyKinsta).
     *
     * @param  array{host: string, port: int, username: string}  $info
     */
    public function connect(SshConnector $connector, string $environmentId, array $info, int $execTimeout): SSH2
    {
        $fresh = false;
        $password = $this->password($environmentId, $fresh);

        try {
            return $connector->connect(
                host: $info['host'],
                port: $info['port'],
                username: $info['username'],
                password: $password,
                execTimeout: $execTimeout,
            );
        } catch (Throwable $e) {
            if ($fresh || $this->usesConfiguredPassword()) {
                throw $e;
            }

            $this->forget($environmentId);
            $password = $this->password($environmentId, $fresh);

            return $connector->connect(
                host: $info['host'],
                port: $info['port'],
                username: $info['username'],
                password: $password,
                execTimeout: $execTimeout,
            );
        }
    }

    /**
     * The configured password, the kept one, or a newly generated (and then
     * kept) one. $generated is set when the call created a new password.
     */
    public function password(string $environmentId, bool &$generated = false): string
    {
        $generated = false;
        if ($this->usesConfiguredPassword()) {
            return (string) $this->configuredPassword;
        }

        $kept = $this->kept($environmentId);
        if ($kept !== null) {
            return $kept;
        }

        // Two jobs reaching a new environment at once must not each generate
        // a password, the second one silently invalidating the first.
        return Cache::lock("kinsta-ssh-password:{$environmentId}", 60)->block(30, function () use ($environmentId, &$generated) {
            $kept = $this->kept($environmentId);
            if ($kept !== null) {
                return $kept;
            }

            $this->client->setSshStatus($environmentId, true);
            $password = $this->client->generateSshPassword($environmentId);

            AppSetting::query()->updateOrCreate(
                ['key' => self::settingKey($environmentId)],
                ['value' => ['password' => Crypt::encryptString($password), 'generated_at' => now()->toIso8601String()]],
            );
            $generated = true;

            return $password;
        });
    }

    public function forget(string $environmentId): void
    {
        AppSetting::query()->where('key', self::settingKey($environmentId))->delete();
    }

    private function kept(string $environmentId): ?string
    {
        $value = AppSetting::query()->where('key', self::settingKey($environmentId))->value('value');
        $encrypted = is_array($value) ? ($value['password'] ?? null) : null;
        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (Throwable) {
            return null; // APP_KEY rotated: treat as missing
        }
    }

    private function usesConfiguredPassword(): bool
    {
        return $this->configuredPassword !== null && $this->configuredPassword !== '';
    }

    private static function settingKey(string $environmentId): string
    {
        return 'kinsta.ssh_password.'.$environmentId;
    }
}
