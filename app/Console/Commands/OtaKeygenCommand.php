<?php

namespace App\Console\Commands;

use App\Services\Ota\OtaCryptoSigner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

class OtaKeygenCommand extends Command
{
    private const string SYNC_COMMAND = 'nativephp:ota:sync-keys';

    protected $signature = 'ota:keygen
                            {--key-id=reelflux-1 : Name of the key pair}
                            {--force : Replace an existing key pair with the same name}';

    protected $description = 'Create the ECDSA P-256 key pair that signs OTA releases';

    public function handle(OtaCryptoSigner $signer): int
    {
        $keyId = (string) $this->option('key-id');

        // A name of only digits would become an integer key in public-keys.json.
        if (preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $keyId) !== 1) {
            $this->components->error('The key ID must start with a letter and can contain only letters, digits, hyphens and underscores.');

            return self::FAILURE;
        }

        $directory = base_path('.ota');
        $privateKeyPath = "{$directory}/{$keyId}.pem";

        if (is_file($privateKeyPath) && ! $this->option('force')) {
            $this->components->error("{$privateKeyPath} already exists. Use --force to replace it, or --key-id to add a second key.");

            return self::FAILURE;
        }

        // Read the registry first, so a damaged file stops the command before it changes a key.
        $publicKeys = $this->publicKeys($directory);

        File::ensureDirectoryExists($directory, 0700);
        File::put($directory.'/.gitignore', "*\n!.gitignore\n!public-keys.json\n");

        if (is_file($privateKeyPath)) {
            $backupPath = "{$directory}/{$keyId}.".now()->format('YmdHis').'.pem';
            File::move($privateKeyPath, $backupPath);
            $this->components->warn("The old key is now {$backupPath}. Installed apps accept only the old key until they get a new app build.");
        }

        $keyPair = $signer->generateKeyPair();
        $this->writePrivateKey($privateKeyPath, $keyPair['private_key_pem']);

        $publicKeys[$keyId] = $keyPair['public_key_der_base64'];
        ksort($publicKeys, SORT_STRING);
        File::replace(
            $directory.'/public-keys.json',
            json_encode($publicKeys, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
            0644,
        );

        $this->components->twoColumnDetail('Private key', $privateKeyPath);
        $this->components->twoColumnDetail('Public key', $keyPair['public_key_der_base64']);
        $this->components->warn('Make a backup of the private key. Without it, you cannot update installed apps.');
        $this->warnAboutStoreBuildLeaks();

        return $this->syncTrustedKeys();
    }

    /**
     * @return array<string, string>
     */
    private function publicKeys(string $directory): array
    {
        $path = $directory.'/public-keys.json';

        return is_file($path) ? File::json($path, JSON_THROW_ON_ERROR) : [];
    }

    private function writePrivateKey(string $path, string $contents): void
    {
        $previousMask = umask(0077);

        try {
            if (file_put_contents($path, $contents) === false || ! chmod($path, 0600)) {
                throw new RuntimeException("Cannot write the private key to {$path}.");
            }
        } finally {
            umask($previousMask);
        }
    }

    /**
     * The NativePHP store build copies hidden project directories and unknown
     * .env keys into the app, unless config/nativephp.php excludes them.
     */
    private function warnAboutStoreBuildLeaks(): void
    {
        $excludedFiles = array_map(
            fn (string $path): string => trim($path, '/'),
            config('nativephp.cleanup_exclude_files', []),
        );

        if (! in_array('.ota', $excludedFiles, true)) {
            $this->components->error("Do not make an app build yet: it would contain the private key. Add '.ota' to cleanup_exclude_files in config/nativephp.php.");
        }

        $publisherKeys = [
            'OTA_S3_SECRET_ACCESS_KEY' => 'OTA_S3_*',
            'OTA_SIGNING_PRIVATE_KEY' => 'OTA_SIGNING_*',
            'OTA_CF_ACCOUNT_ID' => 'OTA_CF_*',
            'OTA_R2_BUCKET' => 'OTA_R2_*',
            'CLOUDFLARE_API_TOKEN' => 'CLOUDFLARE_*',
        ];

        foreach ($publisherKeys as $key => $pattern) {
            if (! Str::is(config('nativephp.cleanup_env_keys', []), $key)) {
                $this->components->error("An app build would contain {$key}. Add '{$pattern}' to cleanup_env_keys in config/nativephp.php.");
            }
        }
    }

    /**
     * Put the public keys into the native sources now. The sources are part of
     * the shell fingerprint, so a later sync would change it.
     */
    private function syncTrustedKeys(): int
    {
        if ($this->getApplication()?->has(self::SYNC_COMMAND)) {
            return $this->call(self::SYNC_COMMAND);
        }

        $this->components->info(
            'The nativephp/mobile-ota plugin is not installed. After you install it, run php artisan '
            .self::SYNC_COMMAND.' and then make a new app build.',
        );

        return self::SUCCESS;
    }
}
