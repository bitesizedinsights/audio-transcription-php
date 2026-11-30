<?php

declare(strict_types=1);

use AudioTranscription\Config;
use AudioTranscription\DTO\Run;
use AudioTranscription\Exception\ApiException;
use AudioTranscription\RunStatus;
use GuzzleHttp\Psr7\Response;

/**
 * A dataset page of `$count` rows whose URLs are numbered from `$first`.
 */
function datasetPage(int $first, int $count, ?int $total = null): Response
{
    $rows = [];

    for ($i = $first; $i < $first + $count; $i++) {
        $rows[] = ['url' => "https://example.com/{$i}.mp3"] + loadFixture('transcript_full');
    }

    return jsonResponse(200, $rows, $total === null ? [] : ['X-Apify-Pagination-Total' => (string) $total]);
}

function succeededRun(): Run
{
    return new Run('run1', RunStatus::Succeeded, 'ds1');
}

/**
 * @param  array<int, array<string, mixed>>  $history
 * @return list<string>
 */
function sentQueries(array $history): array
{
    return array_values(array_map(
        static fn (array $entry): string => $entry['request']->getUri()->getQuery(),
        $history,
    ));
}

/**
 * @return list<string>
 */
function pageQueries(int ...$offsets): array
{
    return array_values(array_map(
        static fn (int $offset): string => "format=json&offset={$offset}&limit=100",
        $offsets,
    ));
}

/**
 * @param  list<array{int, int}>  $ranges  First number and row count of each stretch.
 * @return list<string>
 */
function numberedUrls(array $ranges): array
{
    $urls = [];

    foreach ($ranges as [$first, $count]) {
        for ($i = $first; $i < $first + $count; $i++) {
            $urls[] = "https://example.com/{$i}.mp3";
        }
    }

    return $urls;
}

test('results reads every page in order, without duplicates', function (bool $withTotal) {
    $history = [];
    $total = $withTotal ? 250 : null;
    $client = makeClient([
        datasetPage(0, 100, $total),
        datasetPage(100, 100, $total),
        datasetPage(200, 50, $total),
    ], $history);

    $transcripts = $client->results(succeededRun());

    expect(array_column($transcripts, 'url'))->toBe(numberedUrls([[0, 250]]))
        ->and(sentQueries($history))->toBe(pageQueries(0, 100, 200));
})->with(['with the total header' => [true], 'without it' => [false]]);

test('a full last page is followed by an empty one', function (?int $total) {
    $history = [];
    $client = makeClient([datasetPage(0, 100, $total), datasetPage(100, 0, $total)], $history);

    expect($client->results(succeededRun()))->toHaveCount(100)
        ->and(sentQueries($history))->toBe(pageQueries(0, 100));
})->with(['with the total header' => [100], 'without it' => [null]]);

test('a total that lags behind does not cut off rows after a full page', function () {
    $client = makeClient([datasetPage(0, 100, 0), datasetPage(100, 5, 0)]);

    expect($client->results(succeededRun()))->toHaveCount(105);
});

test('short and empty pages before the total do not end the reading', function () {
    $history = [];
    $client = makeClient([
        datasetPage(0, 97, 301),
        datasetPage(100, 0, 301),
        datasetPage(200, 100, 301),
        datasetPage(300, 1, 301),
    ], $history);

    $transcripts = $client->results(succeededRun());

    expect(array_column($transcripts, 'url'))->toBe(numberedUrls([[0, 97], [200, 101]]))
        ->and(sentQueries($history))->toBe(pageQueries(0, 100, 200, 300));
});

test('a single short page needs one request', function (?int $total) {
    $history = [];
    $client = makeClient([datasetPage(0, 3, $total)], $history);

    expect($client->results(succeededRun()))->toHaveCount(3)
        ->and($history)->toHaveCount(1);
})->with(['with the total header' => [3], 'without it' => [null]]);

test('transcribe reads every page too', function () {
    $history = [];
    $client = makeClient([runResponse(), datasetPage(0, 100, 101), datasetPage(100, 1, 101)], $history);

    expect($client->transcribe(['https://example.com/a.mp3']))->toHaveCount(101)
        ->and($history)->toHaveCount(3);
});

test('a failed later page is retried at the same offset', function () {
    $history = [];
    $client = makeClient(
        [datasetPage(0, 100), jsonResponse(503, []), datasetPage(100, 2)],
        $history,
        new Config(maxRetries: 1),
    );

    expect($client->results(succeededRun()))->toHaveCount(102)
        ->and(sentQueries($history))->toBe(pageQueries(0, 100, 100));
});

test('a later page that keeps failing throws instead of returning a part', function () {
    $client = makeClient([datasetPage(0, 100), jsonResponse(500, [])]);

    expect(fn () => $client->results(succeededRun()))->toThrow(ApiException::class, 'status 500');
});

test('an invalid item on a later page is named by its dataset index', function () {
    $client = makeClient([datasetPage(0, 100), jsonResponse(200, [['url' => 'x']])]);

    expect(fn () => $client->results(succeededRun()))
        ->toThrow(ApiException::class, 'Invalid dataset item at index 100');
});

test('no further page is requested after the deadline, and no partial result is returned', function () {
    $history = [];
    $client = makeClient([datasetPage(0, 100), datasetPage(100, 1)], $history);
    $fetch = new ReflectionMethod($client, 'fetchTranscripts');

    expect(fn () => $fetch->invoke($client, succeededRun(), microtime(true) - 1))
        ->toThrow(ApiException::class, 'did not finish in time')
        ->and($history)->toHaveCount(1);
});
