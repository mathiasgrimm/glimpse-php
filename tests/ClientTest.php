<?php

use Composer\InstalledVersions;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use MathiasGrimm\GlimpsePhp\ApiException;
use MathiasGrimm\GlimpsePhp\AuthException;
use MathiasGrimm\GlimpsePhp\Client;
use MathiasGrimm\GlimpsePhp\ForbiddenException;
use MathiasGrimm\GlimpsePhp\ImageFormat;
use MathiasGrimm\GlimpsePhp\ImageInfo;
use MathiasGrimm\GlimpsePhp\ImageResult;
use MathiasGrimm\GlimpsePhp\RateLimitException;
use MathiasGrimm\GlimpsePhp\ScoreStatus;
use MathiasGrimm\GlimpsePhp\SizeEstimate;
use MathiasGrimm\GlimpsePhp\Tests\Fixtures\Images;
use MathiasGrimm\GlimpsePhp\UsageSummary;
use MathiasGrimm\GlimpsePhp\User;
use MathiasGrimm\GlimpsePhp\ValidationException;

function fakeHttp(array $responses = []): Factory
{
    $http = new Factory;

    $responses === [] ? $http->fake() : $http->fake($responses);

    return $http;
}

function client(Factory $http, Closure|string|null $token = 'test-token', string $baseUrl = Client::DEFAULT_BASE_URL): Client
{
    return new Client($http, $token, $baseUrl);
}

test('convert posts the base64 envelope and returns a decoded ImageResult', function () {
    $http = fakeHttp(['*/v1/convert' => Factory::response(fakeTransformResponse(overrides: ['psnr' => 41.27, 'ssimulacra2' => 87.35]))]);

    $result = client($http)->convert(Images::png(), ImageFormat::Jpg);

    expect($result->bytes)->toBe(Images::jpg())
        ->and($result->format)->toBe(ImageFormat::Jpg->value)
        ->and($result->mimeType)->toBe('image/jpeg')
        ->and($result->width)->toBe(1280)
        ->and($result->height)->toBe(720)
        ->and($result->psnr)->toBe(41.27)
        ->and($result->ssimulacra2)->toBe(87.35);

    $http->assertSent(function (Request $request) {
        return $request->url() === 'https://glimpseimg.com/api/v1/convert'
            && $request->hasHeader('Authorization', 'Bearer test-token')
            && $request['input']['type'] === 'BASE64'
            && $request['input']['data'] === Images::PNG_BASE64
            && $request['format'] === ImageFormat::Jpg->value;
    });
});

test('a null psnr in the response stays null', function () {
    $http = fakeHttp(['*/v1/optimize' => Factory::response(fakeTransformResponse(overrides: ['psnr' => null]))]);

    expect(client($http)->optimize(Images::png())->psnr)->toBeNull();
});

test('a response without a psnr field maps to a null psnr', function () {
    // Resize and thumbnail responses do not carry the field at all.
    $http = fakeHttp(['*/v1/resize' => Factory::response(fakeTransformResponse())]);

    expect(client($http)->resize(Images::png(), width: 800)->psnr)->toBeNull();
});

test('an integer psnr in the response is cast to float', function () {
    $http = fakeHttp(['*/v1/optimize' => Factory::response(fakeTransformResponse(overrides: ['psnr' => 42]))]);

    expect(client($http)->optimize(Images::png())->psnr)->toBe(42.0);
});

test('a null or missing ssimulacra2 in the response is null, whatever the psnr is', function (array $overrides) {
    $http = fakeHttp(['*/v1/optimize' => Factory::response(fakeTransformResponse(overrides: $overrides))]);

    $result = client($http)->optimize(Images::png());

    expect($result->ssimulacra2)->toBeNull()
        ->and($result->psnr)->toBe(41.27);
})->with([
    'null' => [['psnr' => 41.27, 'ssimulacra2' => null]],
    'missing' => [['psnr' => 41.27]],
]);

test('an unchanged image has a ssimulacra2 of 100 and no psnr', function () {
    // The JSON number may arrive as an integer.
    $http = fakeHttp(['*/v1/optimize' => Factory::response(fakeTransformResponse(overrides: ['psnr' => null, 'ssimulacra2' => 100]))]);

    $result = client($http)->optimize(Images::png());

    // An older API sends no statuses, and they are never derived from a score.
    expect($result->ssimulacra2)->toBe(100.0)
        ->and($result->psnr)->toBeNull()
        ->and($result->psnrStatus)->toBeNull()
        ->and($result->ssimulacra2Status)->toBeNull();
});

test('a ssimulacra2 of zero or below is kept', function (int|float $score) {
    $http = fakeHttp(['*/v1/optimize' => Factory::response(fakeTransformResponse(overrides: ['ssimulacra2' => $score]))]);

    expect(client($http)->optimize(Images::png())->ssimulacra2)->toBe((float) $score);
})->with([0, -12.5]);

test('each score has its own status', function (string $operation, array $scores, ?ScoreStatus $psnrStatus, ?ScoreStatus $ssimulacra2Status) {
    $http = fakeHttp(["*/v1/{$operation}" => Factory::response(fakeTransformResponse(overrides: $scores))]);

    $result = $operation === 'convert'
        ? client($http)->convert(Images::png(), ImageFormat::Jpg)
        : client($http)->optimize(Images::png());

    expect($result->psnrStatus)->toBe($psnrStatus)
        ->and($result->ssimulacra2Status)->toBe($ssimulacra2Status)
        ->and($result->psnr)->toBe($scores['psnr'])
        ->and($result->ssimulacra2)->toBe($scores['ssimulacra2'] ?? null);
})->with(['optimize', 'convert'])->with([
    'measured, failed' => [['psnr' => 41.27, 'psnr_status' => 'MEASURED', 'ssimulacra2' => null, 'ssimulacra2_status' => 'FAILED'], ScoreStatus::Measured, ScoreStatus::Failed],
    'failed, measured' => [['psnr' => null, 'psnr_status' => 'FAILED', 'ssimulacra2' => 87.35, 'ssimulacra2_status' => 'MEASURED'], ScoreStatus::Failed, ScoreStatus::Measured],
    'measured, unsupported' => [['psnr' => 41.27, 'psnr_status' => 'MEASURED', 'ssimulacra2' => null, 'ssimulacra2_status' => 'UNSUPPORTED'], ScoreStatus::Measured, ScoreStatus::Unsupported],
    'unsupported, unsupported' => [['psnr' => null, 'psnr_status' => 'UNSUPPORTED', 'ssimulacra2' => null, 'ssimulacra2_status' => 'UNSUPPORTED'], ScoreStatus::Unsupported, ScoreStatus::Unsupported],
    'identical, identical' => [['psnr' => null, 'psnr_status' => 'IDENTICAL', 'ssimulacra2' => 100.0, 'ssimulacra2_status' => 'IDENTICAL'], ScoreStatus::Identical, ScoreStatus::Identical],
    'measured, measured at 100' => [['psnr' => 98.12, 'psnr_status' => 'MEASURED', 'ssimulacra2' => 100.0, 'ssimulacra2_status' => 'MEASURED'], ScoreStatus::Measured, ScoreStatus::Measured],
    'not requested, measured' => [['psnr' => null, 'ssimulacra2' => 87.35, 'ssimulacra2_status' => 'MEASURED'], null, ScoreStatus::Measured],
    'identical, not requested' => [['psnr' => null, 'psnr_status' => 'IDENTICAL'], ScoreStatus::Identical, null],
]);

test('a response without statuses maps to null statuses', function (string $operation) {
    // Resize and thumbnail never send them, an older API sends them nowhere.
    $http = fakeHttp(["*/v1/{$operation}" => Factory::response(fakeTransformResponse())]);

    $result = match ($operation) {
        'resize' => client($http)->resize(Images::png(), width: 800),
        'thumbnail' => client($http)->thumbnail(Images::png(), 100, 100),
        'optimize' => client($http)->optimize(Images::png()),
        'convert' => client($http)->convert(Images::png(), ImageFormat::Jpg),
    };

    expect($result->psnrStatus)->toBeNull()
        ->and($result->ssimulacra2Status)->toBeNull();
})->with(['resize', 'thumbnail', 'optimize', 'convert']);

test('a status that this version cannot read is null and keeps the scores', function (mixed $status) {
    $http = fakeHttp(['*/v1/optimize' => Factory::response(fakeTransformResponse(overrides: [
        'psnr' => 41.27,
        'psnr_status' => $status,
        'ssimulacra2' => 87.35,
        'ssimulacra2_status' => $status,
    ]))]);

    $result = client($http)->optimize(Images::png());

    expect($result->psnrStatus)->toBeNull()
        ->and($result->ssimulacra2Status)->toBeNull()
        ->and($result->psnr)->toBe(41.27)
        ->and($result->ssimulacra2)->toBe(87.35);
})->with([
    'unknown' => ['SKIPPED'],
    'lowercase' => ['measured'],
    'empty' => [''],
    'null' => [null],
    'integer' => [1],
    'boolean' => [true],
    'array' => [['MEASURED']],
]);

test('a score of zero keeps its status', function () {
    $http = fakeHttp(['*/v1/optimize' => Factory::response(fakeTransformResponse(overrides: [
        'psnr' => 0,
        'psnr_status' => 'MEASURED',
        'ssimulacra2' => 0,
        'ssimulacra2_status' => 'MEASURED',
    ]))]);

    $result = client($http)->optimize(Images::png());

    expect($result->psnr)->toBe(0.0)
        ->and($result->psnrStatus)->toBe(ScoreStatus::Measured)
        ->and($result->ssimulacra2)->toBe(0.0)
        ->and($result->ssimulacra2Status)->toBe(ScoreStatus::Measured);
});

test('older constructor calls stay valid and default the scores to null', function () {
    // Locks backward compatibility: callers built against pre-3.1 pass no
    // scores, and callers built against 3.1 to 3.3 pass only psnr. Callers built
    // against 3.4 pass both scores and no statuses.
    $withoutScores = new ImageResult('bytes', 'jpg', 'image/jpeg', 100, 20, 10);
    $withPsnr = new ImageResult('bytes', 'jpg', 'image/jpeg', 100, 20, 10, 41.27);

    $withScores = new ImageResult('bytes', 'jpg', 'image/jpeg', 100, 20, 10, 41.27, 87.35);

    expect($withoutScores->psnr)->toBeNull()
        ->and($withoutScores->ssimulacra2)->toBeNull()
        ->and($withPsnr->psnr)->toBe(41.27)
        ->and($withPsnr->ssimulacra2)->toBeNull()
        ->and($withScores->psnr)->toBe(41.27)
        ->and($withScores->ssimulacra2)->toBe(87.35)
        ->and($withScores->psnrStatus)->toBeNull()
        ->and($withScores->ssimulacra2Status)->toBeNull();
});

test('convert sends optimize and quality when given', function () {
    $http = fakeHttp(['*/v1/convert' => Factory::response(fakeTransformResponse())]);

    client($http)->convert(Images::png(), ImageFormat::Jpg, optimize: true, quality: 60);

    $http->assertSent(fn (Request $request) => $request['optimize'] === true
        && $request['quality'] === 60);
});

test('convert omits optimize and quality from the payload by default', function () {
    $http = fakeHttp(['*/v1/convert' => Factory::response(fakeTransformResponse())]);

    client($http)->convert(Images::png(), ImageFormat::Jpg);

    $http->assertSent(fn (Request $request) => ! array_key_exists('optimize', $request->data())
        && ! array_key_exists('quality', $request->data()));
});

test('resize sends optimize and quality when given', function () {
    $http = fakeHttp(['*/v1/resize' => Factory::response(fakeTransformResponse())]);

    client($http)->resize(Images::png(), width: 800, optimize: true, quality: 60);

    $http->assertSent(fn (Request $request) => $request['width'] === 800
        && $request['optimize'] === true
        && $request['quality'] === 60);
});

test('resize omits optimize and quality from the payload by default', function () {
    $http = fakeHttp(['*/v1/resize' => Factory::response(fakeTransformResponse())]);

    client($http)->resize(Images::png(), width: 800);

    $http->assertSent(fn (Request $request) => ! array_key_exists('optimize', $request->data())
        && ! array_key_exists('quality', $request->data()));
});

test('optimize omits quality from the payload when not given', function () {
    $http = fakeHttp(['*/v1/optimize' => Factory::response(fakeTransformResponse())]);

    client($http)->optimize(Images::png());

    $http->assertSent(fn (Request $request) => ! array_key_exists('quality', $request->data()));
});

test('thumbnail sends width, height, and quality when given', function () {
    $http = fakeHttp(['*/v1/thumbnail' => Factory::response(fakeTransformResponse())]);

    client($http)->thumbnail(Images::png(), width: 100, height: 50, quality: 42);

    $http->assertSent(fn (Request $request) => $request['width'] === 100
        && $request['height'] === 50
        && $request['quality'] === 42);
});

test('info returns a typed ImageInfo', function () {
    $http = fakeHttp(['*/v1/info' => Factory::response(fakeInfoResponse())]);

    $info = client($http)->info(Images::png());

    expect($info)->toBeInstanceOf(ImageInfo::class)
        ->and($info->format)->toBe('jpg')
        ->and($info->mimeType)->toBe('image/jpeg')
        ->and($info->width)->toBe(1280)
        ->and($info->height)->toBe(720)
        ->and($info->type)->toBe('TRUECOLOR')
        ->and($info->colorspace)->toBe('SRGB')
        ->and($info->depth)->toBe(8)
        ->and($info->channelDepths)->toBe(['red' => 8, 'green' => 8, 'blue' => 8])
        ->and($info->size)->toBe(812000)
        ->and($info->resolution->x)->toBe(72.0)
        ->and($info->resolution->y)->toBe(72.0)
        ->and($info->units)->toBe('PIXELS_PER_INCH')
        ->and($info->gamma)->toBe(0.4545)
        ->and($info->interlace)->toBe('NONE')
        ->and($info->compression)->toBe('JPEG')
        ->and($info->compressionQuality)->toBe(92)
        ->and($info->orientation)->toBe('TOP_LEFT')
        ->and($info->renderingIntent)->toBe('PERCEPTUAL')
        ->and($info->iterations)->toBe(0)
        ->and($info->colors)->toBe(187028)
        ->and($info->chromaticity['white'])->toBe(['x' => 0.3127, 'y' => 0.329])
        ->and($info->backgroundColor)->toBe('srgb(255,255,255)')
        ->and($info->borderColor)->toBe('srgb(223,223,223)')
        ->and($info->frames)->toBe(1)
        ->and($info->hasAlpha)->toBeFalse()
        ->and($info->statistics['red']['mean'])->toBe(0.4823)
        ->and($info->properties['exif:Make'])->toBe('Canon');
});

test('info preserves null for the nullable metadata fields', function () {
    $http = fakeHttp(['*/v1/info' => Factory::response(fakeInfoResponse([
        'type' => null,
        'colorspace' => null,
        'units' => null,
        'interlace' => null,
        'compression' => null,
        'orientation' => null,
        'rendering_intent' => null,
    ]))]);

    $info = client($http)->info(Images::png());

    expect($info->type)->toBeNull()
        ->and($info->colorspace)->toBeNull()
        ->and($info->units)->toBeNull()
        ->and($info->interlace)->toBeNull()
        ->and($info->compression)->toBeNull()
        ->and($info->orientation)->toBeNull()
        ->and($info->renderingIntent)->toBeNull();
});

test('usage fetches the summary with the configured token', function () {
    $http = fakeHttp(['*/v1/usage' => Factory::response(['data' => [
        'period' => ['from' => '2026-07-01T00:00:00+00:00', 'to' => '2026-07-31T23:59:59+00:00'],
        'operations' => 68,
        'bytes_saved' => 62111321,
        'average_reduction' => 45,
        'by_operation' => ['convert' => 40, 'optimize' => 28],
    ]])]);

    $usage = client($http)->usage();

    expect($usage)->toBeInstanceOf(UsageSummary::class)
        ->and($usage->period->from->format(DATE_ATOM))->toBe('2026-07-01T00:00:00+00:00')
        ->and($usage->period->to->format(DATE_ATOM))->toBe('2026-07-31T23:59:59+00:00')
        ->and($usage->operations)->toBe(68)
        ->and($usage->bytesSaved)->toBe(62111321)
        ->and($usage->averageReduction)->toBe(45)
        ->and($usage->byOperation)->toBe(['convert' => 40, 'optimize' => 28]);

    $http->assertSent(fn (Request $request) => $request->url() === 'https://glimpseimg.com/api/v1/usage'
        && $request->method() === 'GET'
        && $request->hasHeader('Authorization', 'Bearer test-token'));
});

test('usage rejects a response without period dates', function () {
    $http = fakeHttp(['*/v1/usage' => Factory::response(['data' => [
        'operations' => 68,
        'bytes_saved' => 62111321,
        'average_reduction' => 45,
        'by_operation' => ['convert' => 40, 'optimize' => 28],
    ]])]);

    expect(fn () => client($http)->usage())
        ->toThrow(ApiException::class, "The API response is missing the 'from' date.");
});

test('usage rejects a response with a malformed period date', function () {
    $http = fakeHttp(['*/v1/usage' => Factory::response(['data' => [
        'period' => ['from' => '2026-07-01T00:00:00+00:00', 'to' => 'not-a-date'],
        'operations' => 68,
        'bytes_saved' => 62111321,
        'average_reduction' => 45,
        'by_operation' => [],
    ]])]);

    expect(fn () => client($http)->usage())
        ->toThrow(ApiException::class, "The API response carries an invalid 'to' date.");
});

test('user verifies an explicit token without touching the configured one', function () {
    $http = fakeHttp(['*/user' => Factory::response([
        'id' => 7,
        'name' => 'Mathias',
        'email' => 'mathias@example.com',
        'created_at' => '2025-11-03T09:30:00.000000Z',
    ])]);

    $user = client($http)->user('candidate-token');

    expect($user)->toBeInstanceOf(User::class)
        ->and($user->id)->toBe(7)
        ->and($user->name)->toBe('Mathias')
        ->and($user->email)->toBe('mathias@example.com')
        ->and($user->createdAt)->toBeInstanceOf(DateTimeImmutable::class)
        ->and($user->createdAt->format('Y-m-d H:i:s'))->toBe('2025-11-03 09:30:00');

    $http->assertSent(fn (Request $request) => $request->url() === 'https://glimpseimg.com/api/user'
        && $request->hasHeader('Authorization', 'Bearer candidate-token'));
});

test('user rejects a response without a created_at date', function () {
    $http = fakeHttp(['*/user' => Factory::response([
        'id' => 7,
        'name' => 'Mathias',
        'email' => 'mathias@example.com',
    ])]);

    expect(fn () => client($http)->user('candidate-token'))
        ->toThrow(ApiException::class, "The API response is missing the 'created_at' date.");
});

test('user rejects a response with a malformed created_at date', function () {
    $http = fakeHttp(['*/user' => Factory::response([
        'id' => 7,
        'name' => 'Mathias',
        'email' => 'mathias@example.com',
        'created_at' => 'not-a-date',
    ])]);

    expect(fn () => client($http)->user('candidate-token'))
        ->toThrow(ApiException::class, "The API response carries an invalid 'created_at' date.");
});

test('a missing token fails before any HTTP request', function () {
    $http = fakeHttp();

    expect(fn () => client($http, token: null)->optimize(Images::png()))
        ->toThrow(AuthException::class, 'Not authenticated.');

    $http->assertNothingSent();
});

test('a token closure is resolved on every request', function () {
    $http = fakeHttp(['*/v1/optimize' => Factory::response(fakeTransformResponse())]);

    $tokens = ['first-token', 'second-token'];
    $client = client($http, token: function () use (&$tokens) {
        return array_shift($tokens);
    });

    $client->optimize(Images::png());
    $client->optimize(Images::png());

    $http->assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer first-token'));
    $http->assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer second-token'));
});

test('a token closure returning null fails at call time', function () {
    $http = fakeHttp();

    expect(fn () => client($http, token: fn () => null)->optimize(Images::png()))
        ->toThrow(AuthException::class, 'Not authenticated.');

    $http->assertNothingSent();
});

test('analyze posts metadata only, with no image payload', function () {
    $http = fakeHttp(['*/v1/analyze' => Factory::response(fakeAnalyzeResponse())]);

    $estimates = client($http)->analyze(ImageFormat::Jpg, 2_500_000, 4032, 3024, 80);

    expect($estimates)->toHaveCount(4)
        ->and($estimates[0])->toBeInstanceOf(SizeEstimate::class)
        ->and($estimates[0]->format)->toBe('jpg')
        ->and($estimates[0]->size)->toBe(812000)
        ->and($estimates[0]->saved)->toBe(1688000)
        ->and($estimates[0]->savedPercent)->toBe(67.5)
        ->and($estimates[0]->quality)->toBe(85)
        ->and($estimates[1]->saved)->toBe(-3600000)
        ->and($estimates[1]->savedPercent)->toBe(-144.0)
        ->and($estimates[1]->quality)->toBeNull()
        ->and($estimates[3]->format)->toBe('avif');

    $http->assertSent(function (Request $request) {
        return $request->url() === 'https://glimpseimg.com/api/v1/analyze'
            && $request->hasHeader('Authorization', 'Bearer test-token')
            && ! array_key_exists('input', $request->data())
            && $request['format'] === ImageFormat::Jpg->value
            && $request['size'] === 2_500_000
            && $request['width'] === 4032
            && $request['height'] === 3024
            && $request['quality'] === 80;
    });
});

test('analyze omits dimensions, quality, sample, and frames from the payload when null', function () {
    $http = fakeHttp(['*/v1/analyze' => Factory::response(fakeAnalyzeResponse())]);

    client($http)->analyze(ImageFormat::Png, 1_000_000);

    $http->assertSent(fn (Request $request) => ! array_key_exists('width', $request->data())
        && ! array_key_exists('height', $request->data())
        && ! array_key_exists('quality', $request->data())
        && ! array_key_exists('sample_bpp', $request->data())
        && ! array_key_exists('frames', $request->data()));
});

test('analyze sends the sample bpp when given', function () {
    $http = fakeHttp(['*/v1/analyze' => Factory::response(fakeAnalyzeResponse())]);

    client($http)->analyze(ImageFormat::Jpg, 2_500_000, 4032, 3024, sampleBpp: 0.7066);

    $http->assertSent(fn (Request $request) => $request['sample_bpp'] === 0.7066);
});

test('analyze sends the frame count when given', function () {
    $http = fakeHttp(['*/v1/analyze' => Factory::response(fakeAnalyzeResponse())]);

    client($http)->analyze(ImageFormat::Gif, 24_000, 64, 64, frames: 20);

    $http->assertSent(fn (Request $request) => $request['frames'] === 20);
});

test('a 401 response maps to AuthException', function () {
    $http = fakeHttp(['*/v1/optimize' => Factory::response(['message' => 'Unauthenticated.'], 401)]);

    expect(fn () => client($http)->optimize(Images::png()))
        ->toThrow(AuthException::class, 'Invalid or missing token.');
});

test('a 422 response maps to ValidationException carrying the errors map', function () {
    $http = fakeHttp(['*/v1/convert' => Factory::response([
        'message' => 'The format field is invalid.',
        'errors' => ['format' => ['The format field is invalid.']],
    ], 422)]);

    try {
        client($http)->convert(Images::png(), ImageFormat::Png);
        $this->fail('Expected a ValidationException.');
    } catch (ValidationException $e) {
        expect($e->getMessage())->toBe('The format field is invalid.')
            ->and($e->errors)->toBe(['format' => ['The format field is invalid.']]);
    }
});

test('a 403 response maps to ForbiddenException with the API message', function () {
    $http = fakeHttp(['*/v1/convert' => Factory::response(['message' => 'Invalid ability provided.'], 403)]);

    expect(fn () => client($http)->convert(Images::png(), ImageFormat::Jpg))
        ->toThrow(ForbiddenException::class, 'Invalid ability provided.');
});

test('a 403 response without a message gets the fallback text', function () {
    $http = fakeHttp(['*/v1/convert' => Factory::response([], 403)]);

    expect(fn () => client($http)->convert(Images::png(), ImageFormat::Jpg))
        ->toThrow(ForbiddenException::class, 'This token may not call this endpoint.');
});

test('a 429 response maps to RateLimitException carrying Retry-After', function () {
    $http = fakeHttp(['*/v1/analyze' => Factory::response(['message' => 'Too Many Requests'], 429, ['Retry-After' => '17'])]);

    try {
        client($http)->analyze(ImageFormat::Jpg, 2_500_000);
        $this->fail('Expected a RateLimitException.');
    } catch (RateLimitException $e) {
        expect($e->getMessage())->toBe('Too Many Requests')
            ->and($e->retryAfterSeconds)->toBe(17);
    }
});

test('a 429 response without a Retry-After header yields a null delay', function () {
    $http = fakeHttp(['*/v1/analyze' => Factory::response(['message' => 'Too Many Requests'], 429)]);

    try {
        client($http)->analyze(ImageFormat::Jpg, 2_500_000);
        $this->fail('Expected a RateLimitException.');
    } catch (RateLimitException $e) {
        expect($e->retryAfterSeconds)->toBeNull();
    }
});

test('a 429 response prefers the API message over the fallback', function () {
    $http = fakeHttp(['*/v1/analyze' => Factory::response(['message' => 'Shared token limit reached.'], 429)]);

    expect(fn () => client($http)->analyze(ImageFormat::Jpg, 2_500_000))
        ->toThrow(RateLimitException::class, 'Shared token limit reached.');
});

test('Retry-After parsing clamps and rounds odd delay values', function (string $header, ?int $expected) {
    $http = fakeHttp(['*/v1/analyze' => Factory::response([], 429, ['Retry-After' => $header])]);

    try {
        client($http)->analyze(ImageFormat::Jpg, 2_500_000);
        $this->fail('Expected a RateLimitException.');
    } catch (RateLimitException $e) {
        expect($e->retryAfterSeconds)->toBe($expected);
    }
})->with([
    'negative clamps to zero' => ['-5', 0],
    'fractional rounds up' => ['2.5', 3],
    'garbage yields null' => ['soon', null],
]);

test('an HTTP-date Retry-After resolves to the remaining seconds', function () {
    $http = fakeHttp(['*/v1/analyze' => Factory::response([], 429, [
        'Retry-After' => gmdate('D, d M Y H:i:s \G\M\T', time() + 30),
    ])]);

    try {
        client($http)->analyze(ImageFormat::Jpg, 2_500_000);
        $this->fail('Expected a RateLimitException.');
    } catch (RateLimitException $e) {
        expect($e->retryAfterSeconds)->toBeGreaterThanOrEqual(28)
            ->and($e->retryAfterSeconds)->toBeLessThanOrEqual(30);
    }
});

test('the new exceptions stay catchable as ApiException', function () {
    $limited = fakeHttp(['*/v1/analyze' => Factory::response([], 429)]);
    $forbidden = fakeHttp(['*/v1/convert' => Factory::response([], 403)]);

    expect(fn () => client($limited)->analyze(ImageFormat::Jpg, 2_500_000))->toThrow(ApiException::class)
        ->and(fn () => client($forbidden)->convert(Images::png(), ImageFormat::Jpg))->toThrow(ApiException::class);
});

test('other failures map to ApiException with the status code', function () {
    $http = fakeHttp(['*/v1/optimize' => Factory::response(['message' => 'Server Error'], 500)]);

    expect(fn () => client($http)->optimize(Images::png()))
        ->toThrow(ApiException::class, 'API error (500): Server Error');
});

test('a custom base url points requests at a different host', function () {
    $http = fakeHttp(['*/v1/info' => Factory::response(['data' => []])]);

    client($http, baseUrl: 'https://glimpseimg.test/api')->info(Images::png());

    $http->assertSent(fn (Request $request) => $request->url() === 'https://glimpseimg.test/api/v1/info');
});

test('a trailing slash on the base url is normalized away', function () {
    $http = fakeHttp(['*/v1/info' => Factory::response(['data' => []])]);

    client($http, baseUrl: 'https://glimpseimg.test/api/')->info(Images::png());

    $http->assertSent(fn (Request $request) => $request->url() === 'https://glimpseimg.test/api/v1/info');
});

test('a custom user agent applies only to that client', function () {
    $http = fakeHttp(['*/v1/info' => Factory::response(['data' => []])]);

    (new Client($http, 'custom-token', userAgent: 'glimpse-cli/v1.7.2'))->info(Images::png());
    (new Client($http, 'default-token'))->info(Images::png());

    $http->assertSentCount(2);
    $http->assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer custom-token')
        && $request->hasHeader('User-Agent', 'glimpse-cli/v1.7.2'));
    $http->assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer default-token')
        && ! $request->hasHeader('User-Agent', 'glimpse-cli/v1.7.2'));
});

test('the default user agent includes the installed SDK version', function () {
    $http = fakeHttp(['*/v1/info' => Factory::response(['data' => []])]);
    $version = InstalledVersions::getPrettyVersion('mathiasgrimm/glimpse-php');

    client($http)->info(Images::png());

    expect($version)->toBeString()->not->toBeEmpty();
    $http->assertSent(fn (Request $request) => $request->hasHeader('User-Agent', 'glimpse-php/'.$version));
});

test('explicitly supplied public tokens work with every image method', function (string $operation) {
    $response = match ($operation) {
        'info' => fakeInfoResponse(),
        'analyze' => fakeAnalyzeResponse(),
        default => fakeTransformResponse(),
    };
    $http = fakeHttp(['*/v1/'.$operation => Factory::response($response)]);
    $client = client($http, 'supplied-public-token');
    $result = match ($operation) {
        'convert' => $client->convert(Images::png(), ImageFormat::Jpg),
        'resize' => $client->resize(Images::png(), width: 6),
        'analyze' => $client->analyze(ImageFormat::Png, 1000),
        default => $client->{$operation}(Images::png()),
    };
    expect($result)->not->toBeNull();
    $http->assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer supplied-public-token'));
    $http->assertSentCount(1);
})->with(['convert', 'optimize', 'resize', 'thumbnail', 'info', 'analyze']);

test('transform rate limiting preserves the exception contract without automatic retries', function (string $operation, ?string $retryAfter) {
    $http = fakeHttp(['*/v1/'.$operation => Factory::response(['message' => 'Please try later.'], 429, $retryAfter === null ? [] : ['Retry-After' => $retryAfter])]);
    $client = client($http, 'supplied-public-token');

    try {
        match ($operation) {
            'convert' => $client->convert(Images::png(), ImageFormat::Jpg),
            'resize' => $client->resize(Images::png(), width: 6),
            default => $client->{$operation}(Images::png()),
        };
        test()->fail('Expected a rate limit exception.');
    } catch (RateLimitException $exception) {
        expect($exception->getMessage())->toBe('Please try later.')
            ->and($exception->retryAfterSeconds)->toBe($retryAfter === null ? null : (int) $retryAfter);
    }

    $http->assertSentCount(1);
})->with(['convert', 'optimize', 'resize', 'thumbnail', 'info'])->with([null, '5', '61']);
