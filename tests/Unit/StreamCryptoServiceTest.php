<?php

use App\Services\StreamCryptoService;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

function makeMp4Box(string $type, string $body): string
{
    return pack('N', 8 + strlen($body)).$type.$body;
}

function makeDramaBoxEnvelope(string $rawKey, string $masterKey): string
{
    $clientRand = 'client-rand-abcdef12';
    $serverRand = 'server-rand-98765432';

    $clientKey = substr(md5($clientRand), 8, 16);
    $sessionKey = substr(md5($clientRand.$serverRand), 8, 16);

    $encryptedServerRand = openssl_encrypt($serverRand, 'aes-128-cbc', $clientKey, OPENSSL_RAW_DATA, $clientKey);
    $encryptedPlainText = openssl_encrypt(base64_encode($rawKey), 'aes-128-cbc', $sessionKey, OPENSSL_RAW_DATA, $clientKey);

    $envelopeJson = json_encode([
        'ClientRand' => $clientRand,
        'ServerRand' => base64_encode((string) $encryptedServerRand),
        'PlainText' => base64_encode((string) $encryptedPlainText),
    ], JSON_THROW_ON_ERROR);

    $wrapped = openssl_encrypt($envelopeJson, 'aes-128-cbc', $masterKey, OPENSSL_RAW_DATA, $masterKey);

    return base64_encode((string) $wrapped);
}

function makePrivateKeyUdtaBox(string $wrappedKey): string
{
    $key1 = pack('N', 8 + strlen('com.apple.quicktime.title')).'mdta'.'com.apple.quicktime.title';
    $key2 = pack('N', 8 + strlen('com.aliyun.PrivateKeyUri')).'mdta'.'com.aliyun.PrivateKeyUri';
    $keysBox = makeMp4Box('keys', pack('NN', 0, 2).$key1.$key2);

    $data1 = makeMp4Box('data', pack('NN', 1, 0).'Demo Title');
    $item1 = pack('NN', 8 + strlen($data1), 1).$data1;

    $data2 = makeMp4Box('data', pack('NN', 1, 0).$wrappedKey);
    $item2 = pack('NN', 8 + strlen($data2), 2).$data2;

    $ilstBox = makeMp4Box('ilst', $item1.$item2);
    $metaBox = makeMp4Box('meta', pack('N', 0).$keysBox.$ilstBox);

    return makeMp4Box('udta', $metaBox);
}

/**
 * @param  list<array{firstChunk: int, perChunk: int}>  $runs
 * @param  list<int>  $chunkOffsets
 * @param  list<int>  $sampleSizes
 */
function makeTrackBox(
    array $runs,
    array $chunkOffsets,
    array $sampleSizes,
    int $fixedSampleSize = 0,
    bool $useCo64 = false,
): string {
    $stsd = makeMp4Box('stsd', pack('NN', 0, 0));
    $stts = makeMp4Box('stts', pack('NN', 0, 0));

    $stscBody = pack('NN', 0, count($runs));
    foreach ($runs as $run) {
        $stscBody .= pack('NNN', $run['firstChunk'], $run['perChunk'], 1);
    }
    $stsc = makeMp4Box('stsc', $stscBody);

    $sampleCount = count($sampleSizes);
    $stszBody = pack('NNN', 0, $fixedSampleSize, $sampleCount);
    if ($fixedSampleSize === 0) {
        foreach ($sampleSizes as $size) {
            $stszBody .= pack('N', $size);
        }
    }
    $stsz = makeMp4Box('stsz', $stszBody);

    if ($useCo64) {
        $coBody = pack('NN', 0, count($chunkOffsets));
        foreach ($chunkOffsets as $offset) {
            $coBody .= pack('J', $offset);
        }
        $chunkOffsetBox = makeMp4Box('co64', $coBody);
    } else {
        $coBody = pack('NN', 0, count($chunkOffsets));
        foreach ($chunkOffsets as $offset) {
            $coBody .= pack('N', $offset);
        }
        $chunkOffsetBox = makeMp4Box('stco', $coBody);
    }

    $stbl = makeMp4Box('stbl', $stsd.$stts.$stsc.$stsz.$chunkOffsetBox);
    $minf = makeMp4Box('minf', $stbl);
    $mdia = makeMp4Box('mdia', $minf);

    return makeMp4Box('trak', $mdia);
}

function fakeRangeResponsesForBuffer(string $mp4Buffer): void
{
    $total = strlen($mp4Buffer);

    Http::fake(static function (Request $request) use ($mp4Buffer, $total) {
        $rangeHeader = $request->header('Range')[0] ?? '';
        if (preg_match('/^bytes=(\d+)-(\d+)$/', $rangeHeader, $matches) !== 1) {
            return Http::response('Bad Range', 400);
        }

        $start = (int) $matches[1];
        $end = min((int) $matches[2], $total - 1);
        $slice = substr($mp4Buffer, $start, $end - $start + 1);

        return Http::response($slice, 206, [
            'Content-Range' => "bytes {$start}-{$end}/{$total}",
            'Content-Length' => (string) strlen($slice),
        ]);
    });
}

afterEach(function (): void {
    Carbon::setTestNow();
});

it('detects DramaBox encrypted URLs across supported hosts and markers', function (): void {
    $service = new StreamCryptoService;

    expect($service->isDramaBoxEncrypted('https://hwztakavideo.dramaboxdb.com/12/ep1.encrypt.mp4?Expires=1800000000'))->toBeTrue()
        ->and($service->isDramaBoxEncrypted('https://dramaboxdb.com/video/ep1.ENCRYPT.MP4'))->toBeTrue()
        ->and($service->isDramaBoxEncrypted('https://cdn.dramaboxdb.com/video/ep1.mp4?etavirp_nuyila=1'))->toBeTrue()
        ->and($service->isDramaBoxEncrypted('https://cdn.dramaboxdb.com/video/ep1.mp4?etavirp_nuyila'))->toBeTrue()
        ->and($service->isDramaBoxEncrypted('https://cdn.storeel.app/stream/ep5.encrypt.mp4'))->toBeTrue()
        ->and($service->isDramaBoxEncrypted('https://storeel.app/stream/ep5.mp4?foo=bar&etavirp_nuyila=abc'))->toBeTrue()
        ->and($service->isDramaBoxEncrypted('https://cdn.dramaboxdb.com/video/ep1.mp4?Expires=1800000000'))->toBeFalse()
        ->and($service->isDramaBoxEncrypted('https://example.com/video/ep1.encrypt.mp4?etavirp_nuyila=1'))->toBeFalse()
        ->and($service->isDramaBoxEncrypted('not-a-valid-url'))->toBeFalse();
});

it('parses faststart DramaBox MP4 moov boxes and unwraps the AES-128 sample key', function (): void {
    $service = new StreamCryptoService;
    $rawKey = '0123456789abcdef';
    $masterKey = '6eba09062155dcd2';
    $wrappedKey = makeDramaBoxEnvelope($rawKey, $masterKey);

    $ftyp = makeMp4Box('ftyp', "isom\x00\x00\x02\x00isommp41");

    // Pre-calculate moov length using placeholder offsets of identical byte width (32-bit stco).
    $udta = makePrivateKeyUdtaBox($wrappedKey);
    $videoTrakPlaceholder = makeTrackBox(
        runs: [['firstChunk' => 1, 'perChunk' => 2], ['firstChunk' => 2, 'perChunk' => 1]],
        chunkOffsets: [0, 0],
        sampleSizes: [40, 12, 32],
    );
    $audioTrakPlaceholder = makeTrackBox(
        runs: [['firstChunk' => 1, 'perChunk' => 1]],
        chunkOffsets: [0],
        sampleSizes: [24],
    );
    $moovPlaceholder = makeMp4Box('moov', $udta.$videoTrakPlaceholder.$audioTrakPlaceholder);

    $moovStart = strlen($ftyp);
    $moovEnd = $moovStart + strlen($moovPlaceholder);
    $mdatPayloadStart = $moovEnd + 8;

    $videoChunk1Offset = $mdatPayloadStart;
    $audioChunk1Offset = $mdatPayloadStart + 52;
    $videoChunk2Offset = $mdatPayloadStart + 76;

    $videoTrak = makeTrackBox(
        runs: [['firstChunk' => 1, 'perChunk' => 2], ['firstChunk' => 2, 'perChunk' => 1]],
        chunkOffsets: [$videoChunk1Offset, $videoChunk2Offset],
        sampleSizes: [40, 12, 32],
    );
    $audioTrak = makeTrackBox(
        runs: [['firstChunk' => 1, 'perChunk' => 1]],
        chunkOffsets: [$audioChunk1Offset],
        sampleSizes: [24],
    );
    $moov = makeMp4Box('moov', $udta.$videoTrak.$audioTrak);

    $plainSample1 = '0123456789ABCDEFfedcba9876543210TRAILING';
    $encSample1 = openssl_encrypt(substr($plainSample1, 0, 32), 'aes-128-ecb', $rawKey, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING).substr($plainSample1, 32);
    $plainSample2 = 'short12bytes';
    $audioSample = str_repeat('A', 24);
    $videoSample3 = str_repeat('V', 32);

    $mdat = makeMp4Box('mdat', $encSample1.$plainSample2.$audioSample.$videoSample3);
    $mp4Buffer = $ftyp.$moov.$mdat;

    fakeRangeResponsesForBuffer($mp4Buffer);

    $url = 'https://hwztakavideo.dramaboxdb.com/series/ep1.encrypt.mp4?Expires=1900000000';
    $config = $service->buildDramaBoxLoopbackConfig($url, ['X-Custom' => '1']);

    expect($config)->not->toBeNull()
        ->and($config['mode'])->toBe('dramabox')
        ->and($config['headers'])->toMatchArray([
            'User-Agent' => StreamCryptoService::USER_AGENT,
            'X-Custom' => '1',
        ])
        ->and($config['dramaBox']['totalSize'])->toBe(strlen($mp4Buffer))
        ->and($config['dramaBox']['moovStart'])->toBe($moovStart)
        ->and($config['dramaBox']['moovEnd'])->toBe($moovEnd)
        ->and($config['dramaBox']['keyBase64'])->toBe(base64_encode($rawKey))
        ->and($config['dramaBox'])->not->toHaveKey('samples')
        ->and($config['dramaBox']['samplesBase64'])->toBe(base64_encode(
            pack('JN', $videoChunk1Offset, 40)
            .pack('JN', $audioChunk1Offset, 24)
            .pack('JN', $videoChunk2Offset, 32),
        ));

    // Verify end-to-end AES-128-ECB sample decryption using the unwrapped key.
    $unwrappedKey = base64_decode($config['dramaBox']['keyBase64'], true);
    $decrypted = $service->decryptDramaBoxSample($encSample1, (string) $unwrappedKey);
    expect($decrypted)->toBe($plainSample1);

    // Faststart moov fits in the first 64 KB range request, so only 1 HTTP call is needed.
    Http::assertSentCount(1);
});

it('fetches tail moov after large mdat and supports co64 fixed-size tracks on storeel.app', function (): void {
    $service = new StreamCryptoService;
    $rawKey = 'fedcba9876543210';
    $storeelMaster = 'd240c6a9a2d68888';
    $wrappedKey = makeDramaBoxEnvelope($rawKey, $storeelMaster);

    $ftyp = makeMp4Box('ftyp', "isom\x00\x00\x02\x00isommp41");
    $mdatPayload = str_repeat("\xAB", 70000);
    $mdat = makeMp4Box('mdat', $mdatPayload);

    $mdatPayloadStart = strlen($ftyp) + 8;
    $udta = makePrivateKeyUdtaBox($wrappedKey);
    $trak = makeTrackBox(
        runs: [['firstChunk' => 1, 'perChunk' => 2]],
        chunkOffsets: [$mdatPayloadStart, $mdatPayloadStart + 64],
        sampleSizes: [32, 32, 32, 32],
        fixedSampleSize: 32,
        useCo64: true,
    );
    $moov = makeMp4Box('moov', $udta.$trak);

    $mp4Buffer = $ftyp.$mdat.$moov;
    $moovStart = strlen($ftyp) + strlen($mdat);
    $moovEnd = $moovStart + strlen($moov);

    fakeRangeResponsesForBuffer($mp4Buffer);

    $url = 'https://cdn.storeel.app/videos/ep9.encrypt.mp4';
    $config = $service->buildDramaBoxLoopbackConfig($url);

    expect($config)->not->toBeNull()
        ->and($config['dramaBox']['totalSize'])->toBe(strlen($mp4Buffer))
        ->and($config['dramaBox']['moovStart'])->toBe($moovStart)
        ->and($config['dramaBox']['moovEnd'])->toBe($moovEnd)
        ->and($config['dramaBox']['keyBase64'])->toBe(base64_encode($rawKey))
        ->and($config['dramaBox'])->not->toHaveKey('samples')
        ->and($config['dramaBox']['samplesBase64'])->toBe(base64_encode(
            pack('JN', $mdatPayloadStart, 32)
            .pack('JN', $mdatPayloadStart + 32, 32)
            .pack('JN', $mdatPayloadStart + 64, 32)
            .pack('JN', $mdatPayloadStart + 96, 32),
        ));

    // Head range (0..65535), moov header probe, and moov body fetch.
    Http::assertSentCount(3);
});

it('returns null when DramaBox metadata cannot be fetched or unwrapped', function (): void {
    $service = new StreamCryptoService;

    // Non-DramaBox URL makes zero HTTP calls.
    Http::fake();
    expect($service->buildDramaBoxLoopbackConfig('https://example.com/plain.mp4'))->toBeNull();
    Http::assertNothingSent();

    // Upstream ignoring Range and returning 200 fails safely.
    Http::fake([
        '*' => Http::response('full-body', 200),
    ]);
    expect($service->buildDramaBoxLoopbackConfig('https://cdn.dramaboxdb.com/ep1.encrypt.mp4'))->toBeNull();

    // Missing PrivateKeyUri fails safely.
    $ftyp = makeMp4Box('ftyp', "isom\x00\x00\x02\x00");
    $moovWithoutKey = makeMp4Box('moov', makeTrackBox(
        runs: [['firstChunk' => 1, 'perChunk' => 1]],
        chunkOffsets: [100],
        sampleSizes: [32],
    ));
    fakeRangeResponsesForBuffer($ftyp.$moovWithoutKey);
    expect($service->buildDramaBoxLoopbackConfig('https://cdn.dramaboxdb.com/ep2.encrypt.mp4'))->toBeNull();

    // Wrong master key (wrapped with storeel key on dramaboxdb URL) fails safely.
    $badEnvelope = makeDramaBoxEnvelope('0123456789abcdef', 'd240c6a9a2d68888');
    $moovWrongKey = makeMp4Box('moov', makePrivateKeyUdtaBox($badEnvelope));
    fakeRangeResponsesForBuffer($ftyp.$moovWrongKey);
    expect($service->buildDramaBoxLoopbackConfig('https://cdn.dramaboxdb.com/ep3.encrypt.mp4'))->toBeNull();
});

it('detects ShortMax streams and builds shortmax loopback config', function (): void {
    $service = new StreamCryptoService;

    expect($service->isShortMaxStream('https://video.shorttv.live/hls-enc/ep1/index.m3u8'))->toBeTrue()
        ->and($service->isShortMaxStream('https://cdn.example.com/hls-encrypted-full/ep1.m3u8'))->toBeTrue()
        ->and($service->isShortMaxStream('https://cdn.dramadizilerim.xyz/https/video.shorttv.live/a/b.m3u8'))->toBeTrue()
        ->and($service->isShortMaxStream('https://cdn.shortmax.app/v1/master.m3u8'))->toBeTrue()
        ->and($service->isShortMaxStream('https://cdn.example.com/master.m3u8', 'ShortMax'))->toBeTrue()
        ->and($service->isShortMaxStream('https://cdn.example.com/master.m3u8', 'shorttv'))->toBeTrue()
        ->and($service->isShortMaxStream('https://cdn.shortmax.app/v1/episode1.mp4', 'ShortMax'))->toBeFalse()
        ->and($service->isShortMaxStream('https://video.shorttv.live/videos/ep1.mp4?exp=123'))->toBeFalse()
        ->and($service->isShortMaxStream('https://s1.shortdizilab.com/master.m3u8', 'DramaBox'))->toBeFalse()
        ->and($service->isShortMaxStream('https://cdn.example.com/plain.m3u8'))->toBeFalse();

    $config = $service->buildShortMaxLoopbackConfig(
        'https://cdn.dramadizilerim.xyz/https/video.shorttv.live/a/b.m3u8',
        ['X-Trace' => 'ok'],
    );

    expect($config)->toBe([
        'mode' => 'shortmax',
        'headers' => [
            'User-Agent' => StreamCryptoService::USER_AGENT,
            'Origin' => 'https://dramatip.net',
            'Referer' => 'https://dramatip.net/',
            'X-Trace' => 'ok',
        ],
    ]);
});

it('detects GoodShort streams, normalizes hex or base64 AES-128 keys, and builds loopback config', function (): void {
    $service = new StreamCryptoService;
    $rawKey = '0123456789abcdef';
    $base64Key = base64_encode($rawKey);
    $hexKey = bin2hex($rawKey);

    expect($service->isGoodShortStream('https://v2-akm.goodreels.com/video/ep1/playlist.m3u8'))->toBeTrue()
        ->and($service->isGoodShortStream('https://cdn.example.com/playlist.m3u8', 'GoodShort'))->toBeTrue()
        ->and($service->isGoodShortStream('https://v2-akm.goodreels.com/video/ep1.mp4', 'GoodShort'))->toBeFalse()
        ->and($service->isGoodShortStream('https://cdn.example.com/playlist.m3u8', 'DramaBox'))->toBeFalse();

    expect($service->normalizeHlsKeyBase64($base64Key))->toBe($base64Key)
        ->and($service->normalizeHlsKeyBase64($hexKey))->toBe($base64Key)
        ->and($service->normalizeHlsKeyBase64(strtoupper($hexKey)))->toBe($base64Key)
        ->and($service->normalizeHlsKeyBase64('short-key'))->toBeNull()
        ->and($service->normalizeHlsKeyBase64(''))->toBeNull()
        ->and($service->normalizeHlsKeyBase64(null))->toBeNull();

    expect($service->buildGoodShortLoopbackConfig(
        'https://v2-akm.goodreels.com/video/ep1/playlist.m3u8',
        $hexKey,
        ['X-Test' => '1'],
    ))->toBe([
        'mode' => 'hls',
        'headers' => [
            'User-Agent' => StreamCryptoService::USER_AGENT,
            'X-Test' => '1',
        ],
        'hlsKeyBase64' => $base64Key,
    ]);

    expect($service->buildGoodShortLoopbackConfig(
        'https://v2-akm.goodreels.com/video/ep1/playlist.m3u8',
        'invalid-key',
    ))->toBeNull();
});

it('detects Vigloo and CloudFront signed HLS streams needing query propagation', function (): void {
    $service = new StreamCryptoService;

    expect($service->requiresQueryPropagation('https://edge.vigloo.com/ep1/master.m3u8?Policy=abc&Signature=def'))->toBeTrue()
        ->and($service->requiresQueryPropagation('https://cdn.example.com/ep1/master.m3u8?exp=1798000000', 'Vigloo'))->toBeTrue()
        ->and($service->requiresQueryPropagation('https://cdn.example.com/ep1/master.m3u8?Key-Pair-Id=K123&Signature=abc'))->toBeTrue()
        ->and($service->requiresQueryPropagation('https://edge.vigloo.com/ep1/master.m3u8'))->toBeFalse()
        ->and($service->requiresQueryPropagation('https://edge.vigloo.com/ep1/video.mp4?exp=1798000000', 'Vigloo'))->toBeFalse()
        ->and($service->requiresQueryPropagation('https://cdn.flareshort.com/ep1/master.m3u8?exp=1798000000', 'FlareShort'))->toBeFalse();

    expect($service->buildQueryPropagationLoopbackConfig(
        'https://edge.vigloo.com/ep1/master.m3u8?exp=1798000000',
    ))->toBe([
        'mode' => 'hls',
        'headers' => [
            'User-Agent' => StreamCryptoService::USER_AGENT,
            'Origin' => 'https://www.vigloo.com',
        ],
        'propagateQuery' => true,
    ]);
});

it('maps upstream CDN headers for every supported host', function (): void {
    $service = new StreamCryptoService;

    expect($service->upstreamHeadersForUrl('https://cdn.flareshort.com/hls/1.m3u8'))->toBe([
        'User-Agent' => StreamCryptoService::USER_AGENT,
        'Referer' => 'https://reelsolis.com/',
    ]);

    expect($service->upstreamHeadersForUrl('https://s2.shortdizilab.com/v/master.m3u8'))->toBe([
        'User-Agent' => StreamCryptoService::USER_AGENT,
        'Referer' => 'https://dramatip.net/',
    ]);

    expect($service->upstreamHeadersForUrl('https://hls-store.b-cdn.net/vod/ep1.m3u8'))->toBe([
        'User-Agent' => StreamCryptoService::USER_AGENT,
        'Referer' => 'https://dramatip.net/',
    ]);

    expect($service->upstreamHeadersForUrl('https://media.VIGLOO.com/playlist.m3u8'))->toBe([
        'User-Agent' => StreamCryptoService::USER_AGENT,
        'Origin' => 'https://www.vigloo.com',
    ]);

    expect($service->upstreamHeadersForUrl('https://cdn.dramadizilerim.xyz/https/video.shorttv.live/ep.m3u8'))->toBe([
        'User-Agent' => StreamCryptoService::USER_AGENT,
        'Origin' => 'https://dramatip.net',
        'Referer' => 'https://dramatip.net/',
    ]);

    expect($service->upstreamHeadersForUrl('https://unknown-cdn.example.com/stream.m3u8'))->toBe([
        'User-Agent' => StreamCryptoService::USER_AGENT,
    ]);

    expect($service->upstreamHeadersForUrl('invalid-url'))->toBe([
        'User-Agent' => StreamCryptoService::USER_AGENT,
    ]);
});

it('extracts stream expiry timestamps from query params, CloudFront policies, SigV4, hex times, and JWTs', function (): void {
    $service = new StreamCryptoService;

    expect($service->extractStreamExpiry('https://cdn.example.com/v.m3u8?Expires=1798000000&sig=abc'))->toBe(1798000000)
        ->and($service->extractStreamExpiry('https://cdn.example.com/v.m3u8?exp=1798001234'))->toBe(1798001234)
        ->and($service->extractStreamExpiry('https://cdn.example.com/v.m3u8?x-expires=1798005678'))->toBe(1798005678)
        ->and($service->extractStreamExpiry('https://cdn.example.com/v.m3u8?auth_key=1798009999-0-0-deadbeef'))->toBe(1798009999);

    // CloudFront Policy JSON using URL-safe substitution (- + / ~ _ =)
    $policyJson = '{"Statement":[{"Resource":"https://cdn.vigloo.com/*","Condition":{"DateLessThan":{"AWS:EpochTime":1798011111}}}]}';
    $cfPolicy = strtr(base64_encode($policyJson), ['+' => '-', '=' => '_', '/' => '~']);
    expect($service->extractStreamExpiry("https://cdn.vigloo.com/p.m3u8?Policy={$cfPolicy}&Signature=xyz"))->toBe(1798011111);

    // S3 SigV4
    $expectedSigV4 = gmmktime(12, 0, 0, 12, 25, 2026) + 3600;
    expect($service->extractStreamExpiry('https://s3.example.com/v.mp4?X-Amz-Date=20261225T120000Z&X-Amz-Expires=3600&X-Amz-Signature=abc'))
        ->toBe($expectedSigV4);

    // Hex timestamps (txTime & wsTime)
    $hexEpoch = 1798022222;
    $hex = dechex($hexEpoch);
    expect($service->extractStreamExpiry("https://cdn.example.com/v.m3u8?txSecret=abc&txTime={$hex}"))->toBe($hexEpoch)
        ->and($service->extractStreamExpiry('https://cdn.example.com/v.m3u8?wsTime='.strtoupper($hex).'&wsSecret=123'))->toBe($hexEpoch);

    // JWT token expiry fallback
    $jwtHeader = rtrim(strtr(base64_encode('{"alg":"HS256","typ":"JWT"}'), '+/', '-_'), '=');
    $jwtPayload = rtrim(strtr(base64_encode('{"sub":"ep1","exp":1798033333}'), '+/', '-_'), '=');
    expect($service->extractStreamExpiry("https://cdn.example.com/v.m3u8?token={$jwtHeader}.{$jwtPayload}.sig123"))
        ->toBe(1798033333);

    // Unsigned URL
    expect($service->extractStreamExpiry('https://cdn.example.com/plain.m3u8'))->toBeNull();
});

it('evaluates stream expiration with configurable skew window', function (): void {
    $service = new StreamCryptoService;
    Carbon::setTestNow(Carbon::createFromTimestampUTC(1798000000));

    expect($service->isStreamExpired(null))->toBeFalse()
        ->and($service->isStreamExpired(1797999999))->toBeTrue()
        ->and($service->isStreamExpired(1798000030))->toBeTrue()
        ->and($service->isStreamExpired(1798000031))->toBeFalse()
        ->and($service->isStreamExpired(1798000050, 60))->toBeTrue()
        ->and($service->isStreamExpired(1798000061, 60))->toBeFalse();
});
