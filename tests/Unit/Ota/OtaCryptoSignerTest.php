<?php

use App\Services\Ota\OtaCryptoSigner;

it('generates a valid ECDSA P-256 keypair whose SPKI DER decodes cleanly and signs canonical messages', function (): void {
    $signer = new OtaCryptoSigner;
    $keyPair = $signer->generateKeyPair();

    $der = base64_decode($keyPair['public_key_der_base64'], true);
    expect($der)->toBeString()->not->toBe('');

    $reconstructedPem = "-----BEGIN PUBLIC KEY-----\n"
        .chunk_split(base64_encode($der), 64, "\n")
        ."-----END PUBLIC KEY-----\n";

    $publicKey = openssl_pkey_get_public($reconstructedPem);
    expect($publicKey)->not->toBeFalse();

    $details = openssl_pkey_get_details($publicKey);
    expect($details)->toBeArray()
        ->and($details['type'])->toBe(OPENSSL_KEYTYPE_EC)
        ->and($details['ec']['curve_name'] ?? null)->toBe('prime256v1')
        ->and($signer->publicKeyDerBase64($keyPair['private_key_pem']))->toBe($keyPair['public_key_der_base64']);

    $sha256Upper = strtoupper(hash('sha256', 'release-archive-bytes'));
    $message = $signer->canonicalMessage(
        project: 'reelflux-mobile',
        arc: 'production',
        fingerprint: str_repeat('a', 64),
        algorithm: '1',
        release: '01950000-0000-7000-8000-000000000001',
        sha256: $sha256Upper,
        size: 4096,
        publishedAt: '2026-12-26T10:20:30Z',
    );

    expect($message)->toBe(implode("\n", [
        'nativephp-ota-release-v2',
        'reelflux-mobile',
        'production',
        str_repeat('a', 64),
        '1',
        '01950000-0000-7000-8000-000000000001',
        strtolower($sha256Upper),
        '4096',
        '2026-12-26T10:20:30Z',
    ]));

    $signature = $signer->sign($message, $keyPair['private_key_pem']);
    $rawSignature = base64_decode($signature, true);

    expect($rawSignature)->toBeString()
        ->and(ord($rawSignature[0]))->toBe(0x30)
        ->and($signer->verify($signature, $keyPair['public_key_der_base64'], $message))->toBeTrue();
});

it('rejects a signature when any canonical message field changes', function (string $field, mixed $mutatedValue): void {
    $signer = new OtaCryptoSigner;
    $keyPair = $signer->generateKeyPair();

    $base = [
        'project' => 'reelflux-mobile',
        'arc' => 'production',
        'fingerprint' => str_repeat('1', 64),
        'algorithm' => '1',
        'release' => '01950000-0000-7000-8000-000000000001',
        'sha256' => str_repeat('2', 64),
        'size' => 12345,
        'publishedAt' => '2026-12-26T00:00:00Z',
    ];

    $originalMessage = $signer->canonicalMessage(...$base);
    $signature = $signer->sign($originalMessage, $keyPair['private_key_pem']);

    $tampered = $base;
    $tampered[$field] = $mutatedValue;
    $tamperedMessage = $signer->canonicalMessage(...$tampered);

    expect($signer->verify($signature, $keyPair['public_key_der_base64'], $tamperedMessage))->toBeFalse();
})->with([
    'project' => ['project', 'other-project'],
    'arc' => ['arc', 'staging'],
    'fingerprint' => ['fingerprint', str_repeat('9', 64)],
    'algorithm' => ['algorithm', '2'],
    'release' => ['release', '01950000-0000-7000-8000-000000000002'],
    'sha256' => ['sha256', str_repeat('3', 64)],
    'size' => ['size', 12346],
]);

it('rejects a replayed release whose published_at alone was changed to a newer date', function (): void {
    $signer = new OtaCryptoSigner;
    $keyPair = $signer->generateKeyPair();
    $messageAt = fn (string $publishedAt): string => $signer->canonicalMessage(
        project: 'reelflux-mobile',
        arc: 'production',
        fingerprint: str_repeat('1', 64),
        algorithm: '1',
        release: '01950000-0000-7000-8000-000000000001',
        sha256: str_repeat('2', 64),
        size: 12345,
        publishedAt: $publishedAt,
    );

    $signature = $signer->sign($messageAt('2026-12-01T00:00:00Z'), $keyPair['private_key_pem']);

    expect($signer->verify($signature, $keyPair['public_key_der_base64'], $messageAt('2026-12-01T00:00:00Z')))->toBeTrue()
        ->and($signer->verify($signature, $keyPair['public_key_der_base64'], $messageAt('2027-12-01T00:00:00Z')))->toBeFalse();
});

it('accepts only real ISO-8601 UTC timestamps as published_at', function (string $publishedAt, bool $isValid): void {
    $build = fn (): string => (new OtaCryptoSigner)->canonicalMessage(
        project: 'reelflux-mobile',
        arc: 'production',
        fingerprint: str_repeat('1', 64),
        algorithm: '1',
        release: '01950000-0000-7000-8000-000000000001',
        sha256: str_repeat('2', 64),
        size: 12345,
        publishedAt: $publishedAt,
    );

    if ($isValid) {
        expect($build())->toEndWith("\n12345\n{$publishedAt}");
    } else {
        expect($build)->toThrow(InvalidArgumentException::class, 'ISO-8601 UTC');
    }
})->with([
    'whole seconds' => ['2026-12-26T00:00:00Z', true],
    'fraction' => ['2026-12-26T23:59:59.123456Z', true],
    'leap day' => ['2028-02-29T00:00:00Z', true],
    'offset instead of Z' => ['2026-12-26T00:00:00+05:30', false],
    'no time zone' => ['2026-12-26T00:00:00', false],
    'space separator' => ['2026-12-26 00:00:00Z', false],
    'date only' => ['2026-12-26', false],
    'words' => ['tomorrow', false],
    'day that does not exist' => ['2026-02-30T00:00:00Z', false],
    'hour that does not exist' => ['2026-12-26T24:00:00Z', false],
    'too many fraction digits' => ['2026-12-26T00:00:00.1234567Z', false],
]);

it('rejects empty values and control-character injection in canonical message fields', function (string $field, string $badValue): void {
    $signer = new OtaCryptoSigner;

    $fields = [
        'project' => 'reelflux-mobile',
        'arc' => 'production',
        'fingerprint' => str_repeat('a', 64),
        'algorithm' => '1',
        'release' => '01950000-0000-7000-8000-000000000001',
        'sha256' => str_repeat('b', 64),
        'size' => 100,
        'publishedAt' => '2026-12-26T00:00:00Z',
    ];
    $fields[$field] = $badValue;

    expect(fn (): string => $signer->canonicalMessage(...$fields))
        ->toThrow(InvalidArgumentException::class, 'control characters');
})->with([
    'newline in project' => ['project', "reelflux-mobile\nproduction"],
    'carriage return in arc' => ['arc', "prod\rution"],
    'null byte in fingerprint' => ['fingerprint', str_repeat('a', 63)."\x00"],
    'tab in algorithm' => ['algorithm', "1\t"],
    'unit separator in release' => ['release', "rel\x1F1"],
    'DEL in sha256' => ['sha256', str_repeat('b', 63)."\x7F"],
    'trailing newline in published_at' => ['publishedAt', "2026-12-26T00:00:00Z\n"],
    'empty published_at' => ['publishedAt', ''],
    'empty project' => ['project', ''],
    'empty release' => ['release', ''],
]);

it('rejects signatures from a different P-256 keypair, malformed inputs, and non-P-256 keys', function (): void {
    $signer = new OtaCryptoSigner;
    $first = $signer->generateKeyPair();
    $second = $signer->generateKeyPair();

    $message = $signer->canonicalMessage(
        project: 'reelflux-mobile',
        arc: 'production',
        fingerprint: str_repeat('c', 64),
        algorithm: '1',
        release: '01950000-0000-7000-8000-000000000001',
        sha256: str_repeat('d', 64),
        size: 512,
        publishedAt: '2026-12-26T00:00:00Z',
    );

    $wrongKeySignature = $signer->sign($message, $second['private_key_pem']);
    expect($signer->verify($wrongKeySignature, $first['public_key_der_base64'], $message))->toBeFalse()
        ->and($signer->verify('!!!not-base64!!!', $first['public_key_der_base64'], $message))->toBeFalse()
        ->and($signer->verify('', $first['public_key_der_base64'], $message))->toBeFalse()
        ->and($signer->verify($wrongKeySignature, 'not-a-valid-key', $message))->toBeFalse()
        ->and($signer->verify($wrongKeySignature, '', $message))->toBeFalse();

    $rsaKey = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    expect($rsaKey)->not->toBeFalse();
    expect(openssl_pkey_export($rsaKey, $rsaPrivatePem))->toBeTrue();
    $rsaDetails = openssl_pkey_get_details($rsaKey);
    expect($rsaDetails)->toBeArray();
    $rsaPublicDerBase64 = (string) preg_replace('/-----[^-]+-----|\s+/', '', $rsaDetails['key']);

    expect(fn (): string => $signer->sign($message, $rsaPrivatePem))
        ->toThrow(InvalidArgumentException::class, 'P-256');
    expect(fn (): string => $signer->publicKeyDerBase64($rsaPrivatePem))
        ->toThrow(InvalidArgumentException::class, 'P-256');

    openssl_sign($message, $rsaSignature, $rsaKey, OPENSSL_ALGO_SHA256);
    expect($signer->verify(base64_encode($rsaSignature), $rsaPublicDerBase64, $message))->toBeFalse();

    $p384Key = openssl_pkey_new([
        'private_key_type' => OPENSSL_KEYTYPE_EC,
        'curve_name' => 'secp384r1',
    ]);
    expect($p384Key)->not->toBeFalse();
    expect(openssl_pkey_export($p384Key, $p384PrivatePem))->toBeTrue();
    $p384Details = openssl_pkey_get_details($p384Key);
    expect($p384Details)->toBeArray();
    $p384PublicDerBase64 = (string) preg_replace('/-----[^-]+-----|\s+/', '', $p384Details['key']);

    expect(fn (): string => $signer->sign($message, $p384PrivatePem))
        ->toThrow(InvalidArgumentException::class, 'P-256');

    openssl_sign($message, $p384Signature, $p384Key, OPENSSL_ALGO_SHA256);
    expect($signer->verify(base64_encode($p384Signature), $p384PublicDerBase64, $message))->toBeFalse();
});
