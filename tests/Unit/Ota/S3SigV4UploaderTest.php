<?php

use App\Services\Ota\S3SigV4Uploader;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

uses(TestCase::class);

it('matches the official AWS S3 Signature Version 4 PUT Object test vector', function (): void {
    $uploader = new S3SigV4Uploader(
        endpoint: 'https://examplebucket.s3.amazonaws.com',
        bucket: 'examplebucket',
        accessKeyId: 'AKIAIOSFODNN7EXAMPLE',
        secretAccessKey: 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
        region: 'us-east-1',
    );

    $payloadSha256 = hash('sha256', 'Welcome to Amazon S3.');
    expect($payloadSha256)->toBe('44ce7dd67c959e0d3524ffac1771dfbba87d2b6b4b4e99e42034a8b803f8b072');

    $signedAtUtc = new DateTimeImmutable('2013-05-24 00:00:00', new DateTimeZone('UTC'));
    $signedAtIst = $signedAtUtc->setTimezone(new DateTimeZone('Asia/Kolkata'));

    $headers = [
        'Host' => 'examplebucket.s3.amazonaws.com',
        'Date' => 'Fri, 24 May 2013 00:00:00 GMT',
        'x-amz-storage-class' => 'REDUCED_REDUNDANCY',
        'x-amz-content-sha256' => $payloadSha256,
        'x-amz-date' => '20130524T000000Z',
    ];

    $expectedOfficialAwsVector = 'AWS4-HMAC-SHA256 '
        .'Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,'
        .'SignedHeaders=date;host;x-amz-content-sha256;x-amz-date;x-amz-storage-class,'
        .'Signature=98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd';

    expect($uploader->authorization('PUT', '/test$file.text', $headers, $payloadSha256, $signedAtUtc))
        ->toBe($expectedOfficialAwsVector)
        ->and($uploader->authorization('PUT', '/test$file.text', $headers, $payloadSha256, $signedAtIst))
        ->toBe($expectedOfficialAwsVector);
});

it('auto-selects region auto and deduplicates the bucket path on Cloudflare R2 endpoints', function (): void {
    $r2 = new S3SigV4Uploader(
        endpoint: 'https://account123.r2.cloudflarestorage.com/reelflux-ota/',
        bucket: 'reelflux-ota',
        accessKeyId: 'r2-access-key',
        secretAccessKey: 'r2-secret-key',
    );

    $timestamp = new DateTimeImmutable('2026-12-26 00:00:00', new DateTimeZone('UTC'));
    $auth = $r2->authorization(
        'PUT',
        '/reelflux-ota/manifest.json',
        [
            'host' => 'account123.r2.cloudflarestorage.com',
            'x-amz-content-sha256' => hash('sha256', '{}'),
            'x-amz-date' => '20261226T000000Z',
        ],
        hash('sha256', '{}'),
        $timestamp,
    );

    expect($r2->objectUrl('releases/v1.zip'))
        ->toBe('https://account123.r2.cloudflarestorage.com/reelflux-ota/releases/v1.zip')
        ->and($auth)->toContain('Credential=r2-access-key/20261226/auto/s3/aws4_request');

    $minioWithSubpath = new S3SigV4Uploader(
        endpoint: 'http://localhost:9000/s3-api',
        bucket: 'reelflux-ota',
        accessKeyId: 'minio-key',
        secretAccessKey: 'minio-secret',
    );

    $minioAuth = $minioWithSubpath->authorization(
        'PUT',
        '/s3-api/reelflux-ota/manifest.json',
        [
            'host' => 'localhost:9000',
            'x-amz-content-sha256' => hash('sha256', '{}'),
            'x-amz-date' => '20261226T000000Z',
        ],
        hash('sha256', '{}'),
        $timestamp,
    );

    expect($minioWithSubpath->objectUrl('/releases/v1.zip'))
        ->toBe('http://localhost:9000/s3-api/reelflux-ota/releases/v1.zip')
        ->and($minioAuth)->toContain('Credential=minio-key/20261226/us-east-1/s3/aws4_request');
});

it('retries HTTP 503 and 429 responses and succeeds on a later attempt', function (): void {
    Sleep::fake();

    Http::fake([
        'https://account123.r2.cloudflarestorage.com/*' => Http::sequence()
            ->push('<Error><Code>SlowDown</Code></Error>', 503)
            ->push('rate limited', 429)
            ->push('', 200),
    ]);

    $uploader = new S3SigV4Uploader(
        endpoint: 'https://account123.r2.cloudflarestorage.com/reelflux-ota',
        bucket: 'reelflux-ota',
        accessKeyId: 'r2-access-key',
        secretAccessKey: 'r2-secret-key',
    );

    $uploader->putString('project/prod/fp/manifest.json', '{"ok":true}', 'application/json', 'no-cache, max-age=60');

    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://account123.r2.cloudflarestorage.com/reelflux-ota/project/prod/fp/manifest.json'
        && $request->hasHeader('Cache-Control', 'no-cache, max-age=60')
        && $request->hasHeader('x-amz-content-sha256', hash('sha256', '{"ok":true}')));
});

it('does not retry HTTP 403 and throws immediately with the S3 error details', function (): void {
    Sleep::fake();

    Http::fake([
        'https://account123.r2.cloudflarestorage.com/*' => Http::response(
            '<Error><Code>AccessDenied</Code><Message>Access Denied</Message></Error>',
            403,
        ),
    ]);

    $uploader = new S3SigV4Uploader(
        endpoint: 'https://account123.r2.cloudflarestorage.com',
        bucket: 'reelflux-ota',
        accessKeyId: 'bad-key',
        secretAccessKey: 'bad-secret',
    );

    expect(fn () => $uploader->putString('releases/fail.zip', 'zip-bytes', 'application/zip', 'public, max-age=31536000, immutable'))
        ->toThrow(RuntimeException::class, 'HTTP 403 AccessDenied: Access Denied');

    Http::assertSentCount(1);
});

it('stops retrying temporary failures after 3 attempts and throws', function (): void {
    Sleep::fake();

    Http::fake([
        'https://account123.r2.cloudflarestorage.com/*' => Http::response(
            '<Error><Code>InternalError</Code><Message>Retry later</Message></Error>',
            500,
        ),
    ]);

    $uploader = new S3SigV4Uploader(
        endpoint: 'https://account123.r2.cloudflarestorage.com',
        bucket: 'reelflux-ota',
        accessKeyId: 'r2-access-key',
        secretAccessKey: 'r2-secret-key',
    );

    expect(fn () => $uploader->putString('releases/exhaust.zip', 'zip-bytes', 'application/zip', 'public, max-age=31536000, immutable'))
        ->toThrow(RuntimeException::class, 'HTTP 500 InternalError: Retry later');

    Http::assertSentCount(3);
});

function fakeR2Uploader(): S3SigV4Uploader
{
    return new S3SigV4Uploader(
        endpoint: 'https://account123.r2.cloudflarestorage.com',
        bucket: 'reelflux-ota',
        accessKeyId: 'r2-access-key',
        secretAccessKey: 'r2-secret-key',
    );
}

it('reads object existence from a signed HEAD request', function (int $status, bool $exists): void {
    Http::fake(['https://account123.r2.cloudflarestorage.com/*' => Http::response('', $status)]);

    expect(fakeR2Uploader()->exists('releases/v1.zip'))->toBe($exists);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        $uploader = fakeR2Uploader();
        $amzDate = $request->header('x-amz-date')[0];
        $emptySha256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

        return $request->method() === 'HEAD'
            && $request->url() === 'https://account123.r2.cloudflarestorage.com/reelflux-ota/releases/v1.zip'
            && $request->hasHeader('Authorization', $uploader->authorization(
                'HEAD',
                '/reelflux-ota/releases/v1.zip',
                [
                    'host' => 'account123.r2.cloudflarestorage.com',
                    'x-amz-content-sha256' => $emptySha256,
                    'x-amz-date' => $amzDate,
                ],
                $emptySha256,
                new DateTimeImmutable($amzDate),
            ));
    });
})->with([
    'HTTP 200' => [200, true],
    'HTTP 404' => [404, false],
]);

it('retries temporary failures of the existence check', function (): void {
    Sleep::fake();
    Http::fake([
        'https://account123.r2.cloudflarestorage.com/*' => Http::sequence()
            ->push('', 503)
            ->push('', 429)
            ->push('', 404),
    ]);

    expect(fakeR2Uploader()->exists('releases/v1.zip'))->toBeFalse();
    Http::assertSentCount(3);
});

it('throws when the existence check gives no clear answer', function (int $status, int $attempts): void {
    Sleep::fake();
    Http::fake(['https://account123.r2.cloudflarestorage.com/*' => Http::response('', $status)]);

    expect(fn (): bool => fakeR2Uploader()->exists('releases/v1.zip'))
        ->toThrow(RuntimeException::class, "Existence check of releases/v1.zip failed: HTTP {$status}");
    Http::assertSentCount($attempts);
})->with([
    'forbidden' => [403, 1],
    'redirect' => [301, 1],
    'server error on each attempt' => [500, 3],
]);
