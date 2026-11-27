<?php

declare(strict_types=1);

use AudioTranscription\Client;
use AudioTranscription\Config;
use AudioTranscription\DTO\Run;
use AudioTranscription\Exception\ApiException;
use AudioTranscription\Exception\MissingApiKeyException;
use AudioTranscription\Exception\RateLimitException;
use AudioTranscription\Exception\SpendingLimitException;
use AudioTranscription\Language;
use AudioTranscription\RunStatus;
use AudioTranscription\SubtitleFormat;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/** @return array<string, mixed> */
function sentBody(RequestInterface $request): array
{
    /** @var array<string, mixed> */
    return json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
}

test('transcribe runs the actor and maps the dataset', function () {
    $history = [];
    $client = makeClient([
        runResponse(),
        jsonResponse(200, [loadFixture('transcript_full'), loadFixture('transcript_failed')]),
    ], $history);

    $result = $client->transcribe(['https://example.com/podcast.mp3', 'https://example.com/page.html']);

    expect($result)->toHaveCount(2)
        ->and($result[0]->isSuccessful())->toBeTrue()
        ->and($result[1]->isFailed())->toBeTrue()
        ->and($history)->toHaveCount(2);

    $post = $history[0]['request'];
    expect($post->getMethod())->toBe('POST')
        ->and($post->getUri()->getPath())->toBe('/v2/acts/bite-sized-insights~transcription/runs')
        ->and($post->getHeaderLine('Authorization'))->toBe('Bearer test-token')
        ->and(sentBody($post))->toBe([
            'urls' => ['https://example.com/podcast.mp3', 'https://example.com/page.html'],
            'language' => 'auto',
            'maxMinutesPerFile' => 60,
        ]);

    $get = $history[1]['request'];
    expect($get->getMethod())->toBe('GET')
        ->and($get->getUri()->getPath())->toBe('/v2/datasets/ds1/items')
        ->and($get->getHeaderLine('Authorization'))->toBe('Bearer test-token');
});

test('transcribe sends all options', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history);

    $client->transcribe(
        urls: ['https://example.com/a.mp3'],
        language: Language::German,
        translateToEnglish: true,
        subtitleFormats: [SubtitleFormat::Srt, SubtitleFormat::Vtt],
        diarize: true,
        numSpeakers: 3,
        maxMinutesPerFile: 15,
        withSummary: true,
        withTags: true,
        with5w1h: true,
        withSentiment: true,
    );

    expect(sentBody($history[0]['request']))->toBe([
        'urls' => ['https://example.com/a.mp3'],
        'language' => 'de',
        'maxMinutesPerFile' => 15,
        'translateToEnglish' => true,
        'subtitleFormats' => ['srt', 'vtt'],
        'diarize' => true,
        'numSpeakers' => 3,
        'withSummary' => true,
        'withTags' => true,
        'with5w1h' => true,
        'withSentiment' => true,
    ]);
});

test('optional input keys are omitted when unset', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history);

    $client->transcribe(['https://example.com/a.mp3']);

    expect(sentBody($history[0]['request']))->not->toHaveKeys([
        'translateToEnglish', 'subtitleFormats', 'diarize', 'numSpeakers',
        'withSummary', 'withTags', 'with5w1h', 'withSentiment',
    ]);
});

test('a language code string is passed through trimmed', function (string $given, string $sent) {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history);

    $client->transcribe(['https://example.com/a.mp3'], language: $given);

    expect(sentBody($history[0]['request'])['language'])->toBe($sent);
})->with([
    'plain code pt' => ['pt', 'pt'],
    'plain code' => ['ja', 'ja'],
    'padded' => ['  de ', 'de'],
    'empty is auto' => ['', 'auto'],
    'blank is auto' => ['   ', 'auto'],
]);

test('the Language enum still works, also with start()', function () {
    $history = [];
    $client = makeClient([runResponse(), runResponse(), jsonResponse(200, [])], $history);

    $client->start(['https://example.com/a.mp3'], language: Language::Cantonese);
    $client->start(['https://example.com/a.mp3'], language: Language::Auto);

    expect(sentBody($history[0]['request'])['language'])->toBe('yue')
        ->and(sentBody($history[1]['request'])['language'])->toBe('auto');
});

test('includeSegments is omitted by default and sent only when false', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, []), runResponse(), runResponse()], $history);

    $client->transcribe(['https://example.com/a.mp3']);
    $client->start(['https://example.com/a.mp3'], includeSegments: false);
    $client->start(['https://example.com/a.mp3'], includeSegments: true);

    expect(sentBody($history[0]['request']))->not->toHaveKey('includeSegments')
        ->and(sentBody($history[2]['request']))->toHaveKey('includeSegments', false)
        ->and(sentBody($history[3]['request']))->not->toHaveKey('includeSegments');
});

test('includeSegments false works for feeds via transcribe()', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history);

    $client->transcribe(feedUrls: ['https://example.com/feed.xml'], includeSegments: false);

    expect(sentBody($history[0]['request']))->toHaveKey('includeSegments', false);
});

test('empty dataset gives an empty list', function () {
    $client = makeClient([runResponse(), jsonResponse(200, [])]);

    expect($client->transcribe(['https://example.com/a.mp3']))->toBe([]);
});

test('waits for a running run until it succeeds', function () {
    $history = [];
    $client = makeClient([
        runResponse('RUNNING', 'run42'),
        runResponse('RUNNING', 'run42'),
        runResponse('SUCCEEDED', 'run42'),
        jsonResponse(200, [loadFixture('transcript_full')]),
    ], $history);

    $result = $client->transcribe(['https://example.com/podcast.mp3']);

    expect($result)->toHaveCount(1)
        ->and($history)->toHaveCount(4)
        ->and($history[1]['request']->getUri()->getPath())->toBe('/v2/actor-runs/run42')
        ->and($history[1]['request']->getUri()->getQuery())->toStartWith('waitForFinish=');
});

test('throws when the run does not finish in time', function () {
    $client = makeClient([runResponse('RUNNING')], config: new Config(timeout: 0));

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))
        ->toThrow(ApiException::class, 'did not finish within 0 seconds');
});

test('throws on failed run status', function (string $status) {
    $client = makeClient([runResponse($status)]);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))
        ->toThrow(ApiException::class, "status {$status}");
})->with(['FAILED', 'ABORTED', 'TIMED-OUT']);

test('throws on unknown run status', function () {
    $client = makeClient([runResponse('WEIRD')]);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))
        ->toThrow(ApiException::class, 'unknown run status');
});

test('throws when a running run has no id', function () {
    $client = makeClient([jsonResponse(201, ['data' => ['status' => 'RUNNING']])]);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))
        ->toThrow(ApiException::class, 'missing run ID');
});

test('throws when the run data is missing', function () {
    $client = makeClient([jsonResponse(201, ['foo' => 'bar'])]);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))
        ->toThrow(ApiException::class, 'missing run data');
});

test('throws when the dataset id is missing', function () {
    $client = makeClient([runResponse(datasetId: null)]);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))
        ->toThrow(ApiException::class, 'missing dataset ID');
});

test('429 maps to RateLimitException with Retry-After', function () {
    $client = makeClient([jsonResponse(429, ['error' => 'slow down'], ['Retry-After' => '12'])]);

    try {
        $client->transcribe(['https://example.com/a.mp3']);
        $this->fail('Expected RateLimitException');
    } catch (RateLimitException $e) {
        expect($e->retryAfter)->toBe(12)
            ->and($e)->toBeInstanceOf(ApiException::class);
    }
});

test('429 without Retry-After reports the backoff, not 60 seconds', function () {
    $client = makeClient([jsonResponse(429, ['error' => 'slow down'])]);

    try {
        $client->transcribe(['https://example.com/a.mp3']);
        $this->fail('Expected RateLimitException');
    } catch (RateLimitException $e) {
        expect($e->retryAfter)->toBe(1);
    }
});

test('429 with an HTTP-date Retry-After is parsed', function () {
    $date = gmdate('D, d M Y H:i:s', time() + 20).' GMT';
    $client = makeClient([jsonResponse(429, [], ['Retry-After' => $date])]);

    try {
        $client->transcribe(['https://example.com/a.mp3']);
        $this->fail('Expected RateLimitException');
    } catch (RateLimitException $e) {
        expect($e->retryAfter)->toBeBetween(18, 20);
    }
});

test('429 with an HTTP-date in the past reports 0 seconds', function () {
    $date = gmdate('D, d M Y H:i:s', time() - 60).' GMT';
    $client = makeClient([jsonResponse(429, [], ['Retry-After' => $date])]);

    try {
        $client->transcribe(['https://example.com/a.mp3']);
        $this->fail('Expected RateLimitException');
    } catch (RateLimitException $e) {
        expect($e->retryAfter)->toBe(0);
    }
});

test('429 with an unparseable Retry-After reports the backoff', function () {
    $client = makeClient([jsonResponse(429, [], ['Retry-After' => 'soon-ish'])]);

    try {
        $client->transcribe(['https://example.com/a.mp3']);
        $this->fail('Expected RateLimitException');
    } catch (RateLimitException $e) {
        expect($e->retryAfter)->toBe(1);
    }
});

test('429 with a Retry-After above the maximum reports that value', function () {
    $client = makeClient([jsonResponse(429, [], ['Retry-After' => '120'])], config: new Config);

    try {
        $client->transcribe(['https://example.com/a.mp3']);
        $this->fail('Expected RateLimitException');
    } catch (RateLimitException $e) {
        expect($e->retryAfter)->toBe(120);
    }
});

test('500 maps to ApiException with the status code', function () {
    $client = makeClient([new Response(500, [], 'boom')]);

    try {
        $client->transcribe(['https://example.com/a.mp3']);
        $this->fail('Expected ApiException');
    } catch (ApiException $e) {
        expect($e)->not->toBeInstanceOf(RateLimitException::class)
            ->and($e->getCode())->toBe(500)
            ->and($e->getMessage())->toContain('status 500');
    }
});

test('connection errors map to ApiException', function () {
    $client = makeClient([new ConnectException('no route', new Request('POST', 'https://api.apify.com'))]);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))
        ->toThrow(ApiException::class, 'API request failed: no route');
});

test('malformed JSON maps to ApiException', function () {
    $client = makeClient([new Response(200, [], '{not json')]);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))
        ->toThrow(ApiException::class, 'malformed JSON');
});

test('non-object JSON maps to ApiException', function () {
    $client = makeClient([new Response(200, [], '"text"')]);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))
        ->toThrow(ApiException::class, 'unexpected JSON');
});

test('invalid dataset item names its index', function () {
    $broken = [...loadFixture('transcript_full'), 'status' => 'weird'];
    $client = makeClient([runResponse(), jsonResponse(200, [loadFixture('transcript_full'), $broken])]);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))
        ->toThrow(ApiException::class, 'Invalid dataset item at index 1');
});

test('non-object dataset item names its index', function () {
    $client = makeClient([runResponse(), jsonResponse(200, ['text'])]);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))
        ->toThrow(ApiException::class, 'Invalid dataset item at index 0');
});

test('custom config changes actor, base url and request timeout', function () {
    $history = [];
    $config = new Config('acme/custom', 'https://proxy.example.com/v2/', requestTimeout: 5);
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history, $config);

    $client->transcribe(['https://example.com/a.mp3']);

    $request = $history[0]['request'];
    expect($request->getUri()->getHost())->toBe('proxy.example.com')
        ->and($request->getUri()->getPath())->toBe('/v2/acts/acme~custom/runs')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer test-token');
});

test('client works with its default HTTP client', function () {
    expect(new Client)->toBeInstanceOf(Client::class);
});

test('setApifyKey is fluent and sets the bearer token', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history, apiKey: null);

    expect($client->setApifyKey('my-key'))->toBe($client);

    $client->transcribe(['https://example.com/a.mp3']);

    expect($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer my-key');
});

test('falls back to the APIFY_API_TOKEN and APIFY_TOKEN environment variables', function () {
    $previous = [getenv('APIFY_API_TOKEN'), getenv('APIFY_TOKEN')];

    try {
        putenv('APIFY_API_TOKEN');
        putenv('APIFY_TOKEN=env-token-2');
        $history = [];
        makeClient([runResponse(), jsonResponse(200, [])], $history, apiKey: null)->transcribe(['https://example.com/a.mp3']);
        expect($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer env-token-2');

        putenv('APIFY_API_TOKEN=env-token-1');
        $history = [];
        makeClient([runResponse(), jsonResponse(200, [])], $history, apiKey: null)->transcribe(['https://example.com/a.mp3']);
        expect($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer env-token-1');
    } finally {
        putenv($previous[0] === false ? 'APIFY_API_TOKEN' : 'APIFY_API_TOKEN='.$previous[0]);
        putenv($previous[1] === false ? 'APIFY_TOKEN' : 'APIFY_TOKEN='.$previous[1]);
    }
});

test('throws MissingApiKeyException when no key is set anywhere', function () {
    $previous = [getenv('APIFY_API_TOKEN'), getenv('APIFY_TOKEN')];

    try {
        putenv('APIFY_API_TOKEN');
        putenv('APIFY_TOKEN');
        $history = [];
        $client = makeClient([], $history, apiKey: null);

        expect(fn () => $client->transcribe(['https://example.com/a.mp3']))->toThrow(MissingApiKeyException::class)
            ->and($history)->toBeEmpty();
    } finally {
        putenv($previous[0] === false ? 'APIFY_API_TOKEN' : 'APIFY_API_TOKEN='.$previous[0]);
        putenv($previous[1] === false ? 'APIFY_TOKEN' : 'APIFY_TOKEN='.$previous[1]);
    }
});

test('429 is retried after the Retry-After wait and then succeeds', function () {
    $history = [];
    $sleeps = [];
    $client = makeClient([
        jsonResponse(429, ['error' => 'slow'], ['Retry-After' => '5']),
        runResponse(),
        jsonResponse(200, []),
    ], $history, new Config, sleeps: $sleeps);

    expect($client->transcribe(['https://example.com/a.mp3']))->toBe([])
        ->and($sleeps)->toHaveCount(1)
        ->and($sleeps[0])->toBeGreaterThanOrEqual(5.0)
        ->and($history)->toHaveCount(3);
});

test('429 without Retry-After is retried with the backoff delay', function () {
    $sleeps = [];
    $client = makeClient([
        jsonResponse(429, []),
        runResponse(),
        jsonResponse(200, []),
    ], config: new Config, sleeps: $sleeps);

    expect($client->transcribe(['https://example.com/a.mp3']))->toBe([])
        ->and($sleeps)->toHaveCount(1)
        ->and($sleeps[0])->toBeBetween(0.5, 1.0);
});

test('429 with an HTTP-date Retry-After is waited out', function () {
    $sleeps = [];
    $date = gmdate('D, d M Y H:i:s', time() + 10).' GMT';
    $client = makeClient([
        jsonResponse(429, [], ['Retry-After' => $date]),
        runResponse(),
        jsonResponse(200, []),
    ], config: new Config, sleeps: $sleeps);

    expect($client->transcribe(['https://example.com/a.mp3']))->toBe([])
        ->and($sleeps[0])->toBeBetween(8.0, 10.0);
});

test('429 with a past HTTP-date or garbage Retry-After is retried with the backoff delay', function (string $value) {
    $sleeps = [];
    $client = makeClient([
        jsonResponse(429, [], ['Retry-After' => $value]),
        runResponse(),
        jsonResponse(200, []),
    ], config: new Config, sleeps: $sleeps);

    expect($client->transcribe(['https://example.com/a.mp3']))->toBe([])
        ->and($sleeps[0])->toBeBetween(0.5, 1.0);
})->with([
    'past date' => ['Mon, 01 Jan 2001 00:00:00 GMT'],
    'garbage' => ['soon-ish'],
]);

test('429 with a Retry-After above the maximum delay is not waited out', function () {
    $sleeps = [];
    $client = makeClient([jsonResponse(429, [], ['Retry-After' => '120'])], config: new Config, sleeps: $sleeps);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))->toThrow(RateLimitException::class)
        ->and($sleeps)->toBe([]);
});

test('GET requests retry on 5xx with growing backoff, then give up', function () {
    $sleeps = [];
    $client = makeClient([
        runResponse('RUNNING'),
        new Response(503, [], 'a'),
        new Response(502, [], 'b'),
        new Response(500, [], 'c'),
        new Response(500, [], 'd'),
    ], config: new Config(maxRetries: 3), sleeps: $sleeps);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))
        ->toThrow(ApiException::class, 'status 500')
        ->and($sleeps)->toHaveCount(3)
        ->and($sleeps[0])->toBeBetween(0.5, 1.0)
        ->and($sleeps[1])->toBeBetween(1.0, 2.0)
        ->and($sleeps[2])->toBeBetween(2.0, 4.0);
});

test('starting a run is not repeated after a 5xx', function () {
    $history = [];
    $sleeps = [];
    $client = makeClient([new Response(500, [], 'boom'), runResponse()], $history, new Config, sleeps: $sleeps);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))->toThrow(ApiException::class, 'status 500')
        ->and($history)->toHaveCount(1)
        ->and($sleeps)->toBe([]);
});

test('a failed connection is retried, also when starting a run', function () {
    $sleeps = [];
    $client = makeClient([
        new ConnectException('no route', new Request('POST', 'https://api.apify.com')),
        runResponse(),
        jsonResponse(200, []),
    ], config: new Config, sleeps: $sleeps);

    expect($client->transcribe(['https://example.com/a.mp3']))->toBe([])
        ->and($sleeps)->toHaveCount(1);
});

test('maxRetries 0 turns retrying off', function () {
    $history = [];
    $client = makeClient([jsonResponse(429, [], ['Retry-After' => '1']), runResponse()], $history);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))->toThrow(RateLimitException::class)
        ->and($history)->toHaveCount(1);
});

test('4xx other than 429 is never retried', function () {
    $history = [];
    $client = makeClient([new Response(401, [], 'no'), runResponse()], $history, new Config);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))->toThrow(ApiException::class, 'status 401')
        ->and($history)->toHaveCount(1);
});

test('feed urls are sent with the episode count and urls may be omitted', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history);

    $client->transcribe(feedUrls: ['https://feeds.example.com/show.xml'], maxEpisodesPerFeed: 3);

    expect(sentBody($history[0]['request']))->toBe([
        'language' => 'auto',
        'maxMinutesPerFile' => 60,
        'feedUrls' => ['https://feeds.example.com/show.xml'],
        'maxEpisodesPerFeed' => 3,
    ]);
});

test('urls and feeds can be combined', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history);

    $client->transcribe(['https://example.com/a.mp3'], feedUrls: ['https://feeds.example.com/show.xml']);

    expect(sentBody($history[0]['request']))->toMatchArray([
        'urls' => ['https://example.com/a.mp3'],
        'feedUrls' => ['https://feeds.example.com/show.xml'],
        'maxEpisodesPerFeed' => 5,
    ]);
});

test('the episode count is not sent without feeds', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(200, [])], $history);

    $client->transcribe(['https://example.com/a.mp3'], maxEpisodesPerFeed: 9);

    expect(sentBody($history[0]['request']))->not->toHaveKeys(['feedUrls', 'maxEpisodesPerFeed']);
});

test('transcribe needs a url or a feed and a sane episode count', function () {
    $client = makeClient([]);

    expect(fn () => $client->transcribe())->toThrow(InvalidArgumentException::class, 'at least one URL')
        ->and(fn () => $client->transcribe(feedUrls: ['https://f.example/x.xml'], maxEpisodesPerFeed: 0))
        ->toThrow(InvalidArgumentException::class, 'between 1 and 50')
        ->and(fn () => $client->transcribe(feedUrls: ['https://f.example/x.xml'], maxEpisodesPerFeed: 51))
        ->toThrow(InvalidArgumentException::class, 'between 1 and 50');
});

test('the run timeout defaults to the client timeout and only the run start carries it', function () {
    $history = [];
    makeClient([runResponse(), jsonResponse(200, [])], $history, new Config(timeout: 120, maxRetries: 0))
        ->transcribe(['https://example.com/a.mp3']);

    expect($history[0]['request']->getUri()->getQuery())->toBe('timeout=120')
        ->and($history[1]['request']->getUri()->getQuery())->not->toContain('timeout');
});

test('the default run timeout is the default client timeout of 600', function () {
    $history = [];
    makeClient([runResponse(), jsonResponse(200, [])], $history)->transcribe(['https://example.com/a.mp3']);

    expect($history[0]['request']->getUri()->getQuery())->toBe('timeout=600');
});

test('an explicit Config run timeout wins over the client timeout', function () {
    $history = [];
    makeClient([runResponse(), jsonResponse(200, [])], $history, new Config(timeout: 120, runTimeout: 3600))
        ->transcribe(['https://example.com/a.mp3']);

    expect($history[0]['request']->getUri()->getQuery())->toBe('timeout=3600')
        ->and($history[1]['request']->getUri()->getQuery())->not->toContain('timeout');
});

test('the per-call run timeout wins over Config, also with start()', function () {
    $history = [];
    makeClient([runResponse(), jsonResponse(200, [])], $history, new Config(runTimeout: 900))
        ->transcribe(['https://example.com/a.mp3'], runTimeout: 30);
    $client = makeClient([runResponse()], $history, new Config(runTimeout: 900));
    $client->start(['https://example.com/a.mp3'], runTimeout: 45);

    expect($history[0]['request']->getUri()->getQuery())->toBe('timeout=30')
        ->and($history[2]['request']->getUri()->getQuery())->toBe('timeout=45');
});

test('a run timeout of 0 sends no timeout query', function () {
    $history = [];
    makeClient([runResponse(), jsonResponse(200, [])], $history, new Config(runTimeout: 0))
        ->transcribe(['https://example.com/a.mp3']);

    expect($history[0]['request']->getUri()->getQuery())->toBe('');

    $history = [];
    makeClient([runResponse(), jsonResponse(200, [])], $history, new Config(runTimeout: 900))
        ->transcribe(['https://example.com/a.mp3'], runTimeout: 0);

    expect($history[0]['request']->getUri()->getQuery())->toBe('');

    $history = [];
    makeClient([runResponse(), jsonResponse(200, [])], $history, new Config(timeout: 0))
        ->transcribe(['https://example.com/a.mp3']);

    expect($history[0]['request']->getUri()->getQuery())->toBe('');
});

test('a negative run timeout is rejected', function () {
    expect(fn () => new Config(runTimeout: -1))->toThrow(InvalidArgumentException::class, 'runTimeout')
        ->and(fn () => makeClient([])->transcribe(['https://example.com/a.mp3'], runTimeout: -5))
        ->toThrow(InvalidArgumentException::class, 'runTimeout')
        ->and(fn () => makeClient([])->start(['https://example.com/a.mp3'], runTimeout: -5))
        ->toThrow(InvalidArgumentException::class, 'runTimeout');
});

test('start returns the run at once without polling or reading the dataset', function () {
    $history = [];
    $client = makeClient([runResponse('RUNNING', 'run7', 'ds7')], $history);

    $run = $client->start(['https://example.com/a.mp3'], language: Language::German);

    expect($run)->toBeInstanceOf(Run::class)
        ->and($run->id)->toBe('run7')
        ->and($run->status)->toBe(RunStatus::Running)
        ->and($run->defaultDatasetId)->toBe('ds7')
        ->and($history)->toHaveCount(1)
        ->and($history[0]['request']->getMethod())->toBe('POST')
        ->and(sentBody($history[0]['request']))->toBe([
            'urls' => ['https://example.com/a.mp3'],
            'language' => 'de',
            'maxMinutesPerFile' => 60,
        ]);
});

test('start validates its input before any request', function () {
    $history = [];
    $client = makeClient([], $history);

    expect(fn () => $client->start())->toThrow(InvalidArgumentException::class, 'at least one URL')
        ->and(fn () => $client->start(feedUrls: ['https://f.example/x.xml'], maxEpisodesPerFeed: 51))
        ->toThrow(InvalidArgumentException::class, 'between 1 and 50')
        ->and($history)->toBe([]);
});

test('getRun reads the run once without waiting', function () {
    $history = [];
    $client = makeClient([jsonResponse(200, ['data' => [
        'id' => 'run9',
        'status' => 'SUCCEEDED',
        'defaultDatasetId' => 'ds9',
        'startedAt' => '2026-11-11T10:00:00.000Z',
        'finishedAt' => '2026-11-11T10:05:00.000Z',
    ]])], $history);

    $run = $client->getRun('run9');

    expect($run->isSuccessful())->toBeTrue()
        ->and($run->startedAt)->toBe('2026-11-11T10:00:00.000Z')
        ->and($run->finishedAt)->toBe('2026-11-11T10:05:00.000Z')
        ->and($history)->toHaveCount(1)
        ->and($history[0]['request']->getUri()->getPath())->toBe('/v2/actor-runs/run9')
        ->and($history[0]['request']->getUri()->getQuery())->toBe('');
});

test('getRun rejects a response without a known status', function () {
    expect(fn () => makeClient([jsonResponse(200, ['data' => ['id' => 'r', 'status' => 'WEIRD']])])->getRun('r'))
        ->toThrow(ApiException::class, 'unknown run status');
});

test('wait polls a started run until it succeeds', function () {
    $history = [];
    $client = makeClient([runResponse('RUNNING', 'run5'), runResponse('SUCCEEDED', 'run5')], $history);
    $started = new Run('run5', RunStatus::Ready);

    $run = $client->wait($started);

    expect($run->status)->toBe(RunStatus::Succeeded)
        ->and($run->defaultDatasetId)->toBe('ds1')
        ->and($history)->toHaveCount(2)
        ->and($history[0]['request']->getUri()->getPath())->toBe('/v2/actor-runs/run5')
        ->and($history[0]['request']->getUri()->getQuery())->toStartWith('waitForFinish=');
});

test('wait accepts a run id and returns a finished run without polling', function () {
    $history = [];
    $client = makeClient([runResponse('SUCCEEDED', 'run5')], $history);

    expect($client->wait('run5')->isSuccessful())->toBeTrue()
        ->and($history)->toHaveCount(1)
        ->and($history[0]['request']->getUri()->getQuery())->toBe('');

    $history = [];
    $done = makeClient([], $history)->wait(new Run('run5', RunStatus::Succeeded, 'ds1'));

    expect($done->id)->toBe('run5')
        ->and($history)->toBe([]);
});

test('wait keeps polling while a run is aborting or timing out', function () {
    $client = makeClient([runResponse('TIMING-OUT', 'r'), runResponse('ABORTING', 'r'), runResponse('ABORTED', 'r')]);

    expect(fn () => $client->wait(new Run('r', RunStatus::Running)))
        ->toThrow(ApiException::class, 'status ABORTED');
});

test('wait honours its own timeout and the exception carries the run id', function () {
    $client = makeClient([], config: new Config(timeout: 600));

    try {
        $client->wait(new Run('run6', RunStatus::Running), timeout: 0);
        $this->fail('Expected an ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toContain('did not finish within 0 seconds')
            ->and($e->runId)->toBe('run6');
    }
});

test('wait throws on a failed run and names the run id', function (string $status) {
    $client = makeClient([runResponse($status, 'run8')]);

    try {
        $client->wait('run8');
        $this->fail('Expected an ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toBe("Actor run ended with status {$status}")
            ->and($e->runId)->toBe('run8');
    }
})->with(['FAILED', 'ABORTED', 'TIMED-OUT']);

test('results reads the dataset of a successful run', function () {
    $history = [];
    $client = makeClient([jsonResponse(200, [loadFixture('transcript_full')])], $history);

    $transcripts = $client->results(new Run('run1', RunStatus::Succeeded, 'ds1'));

    expect($transcripts)->toHaveCount(1)
        ->and($transcripts[0]->isSuccessful())->toBeTrue()
        ->and($history)->toHaveCount(1)
        ->and($history[0]['request']->getUri()->getPath())->toBe('/v2/datasets/ds1/items');
});

test('results accepts a run id and looks the run up first', function () {
    $history = [];
    $client = makeClient([runResponse('SUCCEEDED', 'run1', 'dsX'), jsonResponse(200, [])], $history);

    expect($client->results('run1'))->toBe([])
        ->and($history[0]['request']->getUri()->getPath())->toBe('/v2/actor-runs/run1')
        ->and($history[1]['request']->getUri()->getPath())->toBe('/v2/datasets/dsX/items');
});

test('results refuses a run that has not succeeded', function (RunStatus $status) {
    $history = [];
    $client = makeClient([], $history);

    try {
        $client->results(new Run('run3', $status, 'ds1'));
        $this->fail('Expected an ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toContain("status {$status->value}")->toContain('wait()')
            ->and($e->runId)->toBe('run3')
            ->and($history)->toBe([]);
    }
})->with([RunStatus::Ready, RunStatus::Running, RunStatus::Failed, RunStatus::Aborted]);

test('results needs the dataset id and names the item index and run id of a bad item', function () {
    expect(fn () => makeClient([])->results(new Run('run3', RunStatus::Succeeded)))
        ->toThrow(ApiException::class, 'missing dataset ID');

    try {
        makeClient([jsonResponse(200, ['nope'])])->results(new Run('run3', RunStatus::Succeeded, 'ds1'));
        $this->fail('Expected an ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toContain('index 0')
            ->and($e->runId)->toBe('run3');
    }
});

test('abort posts to the run and returns its new state', function () {
    $history = [];
    $client = makeClient([runResponse('ABORTING', 'run4')], $history);

    $run = $client->abort(new Run('run4', RunStatus::Running));

    expect($run->status)->toBe(RunStatus::Aborting)
        ->and($history[0]['request']->getMethod())->toBe('POST')
        ->and($history[0]['request']->getUri()->getPath())->toBe('/v2/actor-runs/run4/abort');

    $history = [];
    makeClient([runResponse('ABORTED', 'run4')], $history)->abort('run4');

    expect($history[0]['request']->getUri()->getPath())->toBe('/v2/actor-runs/run4/abort');
});

test('start, wait and results work in separate steps like transcribe', function () {
    $history = [];
    $client = makeClient([
        runResponse('READY', 'run2'),
        runResponse('SUCCEEDED', 'run2'),
        jsonResponse(200, [loadFixture('transcript_full')]),
    ], $history);

    $run = $client->start(['https://example.com/a.mp3']);
    $transcripts = $client->results($client->wait($run));

    expect($transcripts)->toHaveCount(1)
        ->and(array_map(static fn (array $h): string => $h['request']->getMethod(), $history))
        ->toBe(['POST', 'GET', 'GET']);
});

test('a run start is still not repeated after a 5xx', function () {
    $history = [];
    $client = makeClient([jsonResponse(500, ['error' => 'x']), runResponse()], $history, new Config(maxRetries: 3));

    expect(fn () => $client->start(['https://example.com/a.mp3']))->toThrow(ApiException::class)
        ->and($history)->toHaveCount(1);
});

test('abort is not repeated after a 5xx either', function () {
    $history = [];
    $client = makeClient([jsonResponse(500, ['error' => 'x']), runResponse()], $history, new Config(maxRetries: 3));

    expect(fn () => $client->abort('run4'))->toThrow(ApiException::class)
        ->and($history)->toHaveCount(1);
});

test('transcribe aborts the run once when the wait expires and says so', function () {
    $history = [];
    $client = makeClient(
        [runResponse('RUNNING', 'run9'), runResponse('ABORTING', 'run9')],
        $history,
        new Config(timeout: 0, maxRetries: 0),
    );

    try {
        $client->transcribe(['https://example.com/a.mp3']);
        $this->fail('Expected an ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toBe('Actor run did not finish within 0 seconds and was aborted')
            ->and($e->runId)->toBe('run9');
    }

    expect($history)->toHaveCount(2)
        ->and($history[1]['request']->getMethod())->toBe('POST')
        ->and($history[1]['request']->getUri()->getPath())->toBe('/v2/actor-runs/run9/abort')
        ->and($history[1]['request']->getHeaderLine('Authorization'))->toBe('Bearer test-token');
});

test('a failing abort keeps the original timeout error without the aborted wording', function (Throwable|Response $f) {
    $history = [];
    $client = makeClient(
        [runResponse('RUNNING', 'run9'), $f],
        $history,
        new Config(timeout: 0, maxRetries: 0),
    );

    try {
        $client->transcribe(['https://example.com/a.mp3']);
        $this->fail('Expected an ApiException');
    } catch (ApiException $e) {
        expect($e->getMessage())->toBe('Actor run did not finish within 0 seconds')
            ->and($e->runId)->toBe('run9');
    }

    expect($history)->toHaveCount(2);
})->with([
    'http 500' => fn () => jsonResponse(500, ['error' => 'x']),
    'connection error' => fn () => new ConnectException('down', new Request('POST', 'x')),
]);

test('wait never aborts when it expires, the caller may wait again', function () {
    $history = [];
    $client = makeClient([], $history);

    expect(fn () => $client->wait(new Run('run6', RunStatus::Running), timeout: 0))->toThrow(ApiException::class)
        ->and($history)->toHaveCount(0);
});

test('transcribe does not abort on success or on a failed run', function () {
    $history = [];
    makeClient([runResponse(), jsonResponse(200, [])], $history)->transcribe(['https://example.com/a.mp3']);
    expect($history)->toHaveCount(2);

    $history = [];
    $client = makeClient([runResponse('FAILED')], $history);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))->toThrow(ApiException::class, 'FAILED')
        ->and($history)->toHaveCount(1);
});

function spendingBody(): array
{
    return ['error' => ['type' => 'platform-feature-disabled', 'message' => "Monthly usage limit\nreached"]];
}

test('402 on start throws SpendingLimitException with type and message, not retried', function () {
    $history = [];
    $client = makeClient(
        [jsonResponse(402, spendingBody()), runResponse()],
        $history,
        new Config(maxRetries: 3),
    );

    try {
        $client->start(['https://example.com/a.mp3']);
        $this->fail('Expected SpendingLimitException');
    } catch (SpendingLimitException $e) {
        expect($e)->toBeInstanceOf(ApiException::class)
            ->and($e->getCode())->toBe(402)
            ->and($e->errorType)->toBe('platform-feature-disabled')
            ->and($e->getMessage())->toContain('Monthly usage limit reached')
            ->and($e->getMessage())->not->toContain("\n")
            ->and($e->runId)->toBeNull()
            ->and($history)->toHaveCount(1);
    }
});

test('402 while polling carries the run ID', function () {
    $history = [];
    $client = makeClient(
        [runResponse('RUNNING'), jsonResponse(402, spendingBody())],
        $history,
        new Config(maxRetries: 3),
    );

    try {
        $client->wait($client->start(['https://example.com/a.mp3']));
        $this->fail('Expected SpendingLimitException');
    } catch (SpendingLimitException $e) {
        expect($e->getCode())->toBe(402)
            ->and($e->errorType)->toBe('platform-feature-disabled')
            ->and($e->runId)->toBe('run1')
            ->and($history)->toHaveCount(2);
    }
});

test('402 on getRun and abort carry the run ID', function () {
    foreach (['getRun', 'abort'] as $method) {
        $client = makeClient([jsonResponse(402, spendingBody())]);

        try {
            $client->$method('run9');
            $this->fail('Expected SpendingLimitException');
        } catch (SpendingLimitException $e) {
            expect($e->runId)->toBe('run9');
        }
    }
});

test('402 on the dataset throws SpendingLimitException with the run ID', function () {
    $history = [];
    $client = makeClient([runResponse(), jsonResponse(402, spendingBody())], $history, new Config(maxRetries: 3));

    try {
        $client->transcribe(['https://example.com/a.mp3']);
        $this->fail('Expected SpendingLimitException');
    } catch (SpendingLimitException $e) {
        expect($e->getCode())->toBe(402)
            ->and($e->errorType)->toBe('platform-feature-disabled')
            ->and($e->runId)->toBe('run1')
            ->and($history)->toHaveCount(2);
    }
});

test('402 with an unparseable body has no errorType and a generic message', function () {
    $client = makeClient([new Response(402, [], '<html>Payment required</html>')]);

    try {
        $client->start(['https://example.com/a.mp3']);
        $this->fail('Expected SpendingLimitException');
    } catch (SpendingLimitException $e) {
        expect($e->errorType)->toBeNull()
            ->and($e->getCode())->toBe(402)
            ->and($e->getMessage())->toBe('Apify usage or spending limit reached');
    }
});

test('402 message parts are capped at 500 characters and stripped of control characters', function () {
    $client = makeClient([jsonResponse(402, ['error' => [
        'type' => str_repeat('t', 600)."\x07",
        'message' => str_repeat('m', 600)."\x1B[0m",
    ]])]);

    try {
        $client->start(['https://example.com/a.mp3']);
        $this->fail('Expected SpendingLimitException');
    } catch (SpendingLimitException $e) {
        expect(strlen((string) $e->errorType))->toBe(500)
            ->and($e->getMessage())->not->toContain("\x1B")
            ->and(strlen($e->getMessage()))->toBeLessThan(600);
    }
});

test('other 4xx statuses stay a plain ApiException', function () {
    $client = makeClient([jsonResponse(403, spendingBody())]);

    try {
        $client->start(['https://example.com/a.mp3']);
        $this->fail('Expected ApiException');
    } catch (ApiException $e) {
        expect($e)->not->toBeInstanceOf(SpendingLimitException::class)
            ->and($e->getCode())->toBe(403);
    }
});

function failedRun(mixed $statusMessage, string $status = 'FAILED'): Response
{
    $data = ['id' => 'run7', 'status' => $status, 'defaultDatasetId' => 'ds1'];

    if ($statusMessage !== null) {
        $data['statusMessage'] = $statusMessage;
    }

    return jsonResponse(201, ['data' => $data]);
}

function transcribeFailure(Response $response, ?Config $config = null): ApiException
{
    try {
        makeClient([$response], config: $config)->transcribe(['https://example.com/a.mp3']);
    } catch (ApiException $e) {
        return $e;
    }

    throw new RuntimeException('Expected ApiException');
}

test('failed run exposes the status message in message and property', function () {
    $e = transcribeFailure(failedRun("Out of memory\n(exit 137)", 'ABORTED'));

    expect($e->getMessage())->toBe('Actor run ended with status ABORTED: Out of memory (exit 137)')
        ->and($e->statusMessage)->toBe('Out of memory (exit 137)')
        ->and($e->runId)->toBe('run7');
});

test('failed run without status message keeps the plain message', function () {
    $e = transcribeFailure(failedRun(null, 'TIMED-OUT'));

    expect($e->getMessage())->toBe('Actor run ended with status TIMED-OUT')
        ->and($e->statusMessage)->toBeNull();
});

test('empty and non-string status messages are ignored', function (mixed $value) {
    $e = transcribeFailure(failedRun($value));

    expect($e->getMessage())->toBe('Actor run ended with status FAILED')
        ->and($e->statusMessage)->toBeNull();
})->with([[''], ['  '], [42], [['x']], [true]]);

test('long status messages are capped at 500 in the message and 2000 in the property', function () {
    $e = transcribeFailure(failedRun(str_repeat('a', 3000)));

    expect(mb_strlen($e->getMessage()))->toBe(mb_strlen('Actor run ended with status FAILED: ') + 500)
        ->and($e->statusMessage)->toBe(str_repeat('a', 2000));
});

test('the timeout error carries the last status message of the run', function () {
    $e = transcribeFailure(failedRun('Downloading file 3', 'RUNNING'), new Config(timeout: 0, maxRetries: 0));

    expect($e->getMessage())->toContain('did not finish within 0 seconds')
        ->and($e->statusMessage)->toBe('Downloading file 3')
        ->and($e->runId)->toBe('run7');
});

test('wait on a failed run carries the status message too', function () {
    $e = null;

    try {
        makeClient([failedRun('Bad input')])->wait('run7');
    } catch (ApiException $e) {
    }

    expect($e?->getMessage())->toBe('Actor run ended with status FAILED: Bad input')
        ->and($e->statusMessage)->toBe('Bad input');
});

test('starting a run is not repeated when the request may have reached the server', function (string $message) {
    $history = [];
    $sleeps = [];
    $failure = new ConnectException($message, new Request('POST', 'https://api.apify.com'));
    $client = makeClient([$failure, runResponse()], $history, new Config, sleeps: $sleeps);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))->toThrow(ApiException::class)
        ->and($history)->toHaveCount(1)
        ->and($sleeps)->toBe([]);
})->with([
    'Guzzle 7 read timeout' => 'cURL error 28: Operation timed out after 90000 milliseconds with 0 bytes received',
    'empty reply' => 'cURL error 52: Empty reply from server',
    'timeout without a cURL code' => 'Connection timed out',
]);

test('starting a run is retried when the request was provably never sent', function (string $message) {
    $history = [];
    $sleeps = [];
    $failure = new ConnectException($message, new Request('POST', 'https://api.apify.com'));
    $client = makeClient([$failure, runResponse(), jsonResponse(200, [])], $history, new Config, sleeps: $sleeps);

    $client->transcribe(['https://example.com/a.mp3']);

    expect($history)->toHaveCount(3)->and($sleeps)->toHaveCount(1);
})->with([
    'DNS' => 'cURL error 6: Could not resolve host: api.apify.com',
    'connect' => 'cURL error 7: Failed to connect to api.apify.com port 443',
    'TLS' => 'cURL error 35: TLS connect error',
]);

test('a retry whose wait would pass the overall timeout is skipped', function () {
    $history = [];
    $sleeps = [];
    $client = makeClient(
        [jsonResponse(429, [], ['Retry-After' => '20']), runResponse()],
        $history,
        new Config(timeout: 10),
        sleeps: $sleeps,
    );

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))->toThrow(RateLimitException::class)
        ->and($history)->toHaveCount(1)
        ->and($sleeps)->toBe([]);
});

test('the overall timeout bounds all retries together, cuts request timeouts and aborts the run', function () {
    $history = [];
    $sleeps = [];
    $limited = static fn () => jsonResponse(429, [], ['Retry-After' => '1']);
    $stack = HandlerStack::create(new MockHandler([
        runResponse('RUNNING'), $limited(), $limited(), $limited(), runResponse('ABORTING'),
    ]));
    $stack->push(Middleware::history($history));
    $client = (new Client(
        new Config(timeout: 3, retryBaseDelay: 0.1),
        new HttpClient(['handler' => $stack]),
        static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
            usleep((int) ($seconds * 1_000_000));
        },
    ))->setApifyKey('test-token');

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))->toThrow(RateLimitException::class)
        ->and($sleeps)->toBe([1.0, 1.0])
        ->and($history)->toHaveCount(5)
        ->and($history[1]['options']['timeout'])->toBe(8)
        ->and($history[3]['options']['timeout'])->toBe(6)
        ->and($history[4]['request']->getUri()->getPath())->toEndWith('/actor-runs/run1/abort');
});

test('request timeouts are cut to the time left, and reading the results keeps a minimum window', function () {
    $history = [];
    $client = makeClient(
        [runResponse('RUNNING'), runResponse(), jsonResponse(200, [])],
        $history,
        new Config(timeout: 10),
    );

    $client->transcribe(['https://example.com/a.mp3']);

    expect(array_map(static fn (array $h): mixed => $h['options']['timeout'], $history))->toBe([15, 15, 35]);
});

test('a 503 Retry-After is waited out while polling', function () {
    $sleeps = [];
    $client = makeClient(
        [runResponse('RUNNING'), jsonResponse(503, [], ['Retry-After' => '5']), runResponse(), jsonResponse(200, [])],
        config: new Config,
        sleeps: $sleeps,
    );

    $client->transcribe(['https://example.com/a.mp3']);

    expect($sleeps)->toBe([5.0]);
});

test('a 408 is not retried, neither on the run start nor while polling', function (array $responses, int $requests) {
    $history = [];
    $sleeps = [];
    $client = makeClient($responses, $history, new Config, sleeps: $sleeps);

    expect(fn () => $client->transcribe(['https://example.com/a.mp3']))->toThrow(ApiException::class, 'status 408')
        ->and($history)->toHaveCount($requests)
        ->and($sleeps)->toBe([]);
})->with([
    'run start' => [fn () => [jsonResponse(408, []), runResponse()], 1],
    'poll' => [fn () => [runResponse('RUNNING'), jsonResponse(408, []), runResponse()], 2],
]);
