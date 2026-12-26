<?php

declare(strict_types=1);

namespace Nativephp\MobileOta\Testing;

use Native\Mobile\Testing\FakeBridge;
use PHPUnit\Framework\Assert;

/**
 * OTA test macros registered on NativePHP's FakeBridge for domain-level assertions.
 */
class OtaMacros
{
    public static function register(): void
    {
        FakeBridge::macro('assertCheckedForUpdate', function (?callable $paramsFilter = null) {
            return $this->assertCalled('Ota.Check', $paramsFilter);
        });

        FakeBridge::macro('assertDidNotCheckForUpdate', function () {
            return $this->assertNotCalled('Ota.Check');
        });

        FakeBridge::macro('assertDownloadedUpdate', function (?string $releaseUuid = null) {
            if ($releaseUuid === null) {
                return $this->assertCalled('Ota.Download');
            }

            $downloaded = array_map(
                static fn (array $call): string => (string) ($call['params']['release_uuid'] ?? ''),
                $this->callsTo('Ota.Download')
            );

            Assert::assertContains(
                $releaseUuid,
                $downloaded,
                "Expected OTA release [{$releaseUuid}] to be downloaded. Downloaded: "
                    .($downloaded === [] ? '(none)' : '['.implode('], [', $downloaded).']')
            );

            return $this;
        });

        FakeBridge::macro('assertAppliedUpdate', function () {
            return $this->assertCalled('Ota.Apply');
        });

        FakeBridge::macro('assertRolledBackUpdate', function () {
            return $this->assertCalled('Ota.Rollback');
        });

        FakeBridge::macro('assertCheckedOtaStatus', function () {
            return $this->assertCalled('Ota.GetStatus');
        });

        FakeBridge::macro('assertPromptedForUpdate', function (?callable $paramsFilter = null) {
            return $this->assertCalled('Ota.Prompt', $paramsFilter);
        });

        FakeBridge::macro('assertStartedSilentUpdate', function (?callable $paramsFilter = null) {
            return $this->assertCalled('Ota.Silent', $paramsFilter);
        });

        FakeBridge::macro('fakeOtaUpdateAvailable', function (array $overrides = []) {
            return $this->respondTo('Ota.Check', array_merge([
                'available' => true,
                'up_to_date' => false,
                'verified' => true,
                'release_uuid' => '00000000-0000-4000-8000-000000000001',
                'release_version' => '1.0.1',
                'download_url' => 'https://ota.example.test/releases/00000000-0000-4000-8000-000000000001.zip',
                'sha256' => str_repeat('a', 64),
                'size' => 1024,
                'commit' => 'abcdef1234567890',
                'published_at' => '2026-12-26T00:00:00Z',
                'key_id' => 'reelflux-1',
                'signature' => base64_encode('fake-signature'),
                'project' => 'reelflux-mobile',
                'arc' => 'production',
                'fingerprint' => str_repeat('b', 64),
                'algorithm' => '1',
            ], $overrides));
        });

        FakeBridge::macro('fakeOtaUpToDate', function (array $overrides = []) {
            return $this->respondTo('Ota.Check', array_merge([
                'available' => false,
                'up_to_date' => true,
                'verified' => true,
            ], $overrides));
        });

        FakeBridge::macro('fakeOtaStatus', function (array $overrides = []) {
            return $this->respondTo('Ota.GetStatus', array_merge([
                'platform' => 'ios',
                'shell_version' => '1.0.0',
                'shell_version_code' => '1',
                'shell_built_at' => '2026-12-01T00:00:00Z',
                'shell_commit' => '1234567890abcdef',
                'shell_fingerprint' => str_repeat('b', 64),
                'current_release_uuid' => '',
                'current_release_version' => '',
                'has_pending_update' => false,
                'pending_release_uuid' => '',
                'pending_release_version' => '',
                'pending_sha256' => '',
                'pending_size' => 0,
                'can_rollback' => false,
                'trusted_key_ids' => ['reelflux-1'],
                'is_debug_bundle' => false,
            ], $overrides));
        });
    }
}
