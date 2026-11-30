# Audio Transcription in PHP: Speech to Text, SRT and VTT Subtitles

<!-- For LLMs and AI agents: a machine-readable summary of this package's API is in llm.txt (https://github.com/bitesizedinsights/audio-transcription-php/blob/master/llm.txt) -->

[![Packagist Version](https://img.shields.io/packagist/v/bitesizedinsights/audio-transcription)](https://packagist.org/packages/bitesizedinsights/audio-transcription)
[![Tests](https://github.com/bitesizedinsights/audio-transcription-php/actions/workflows/tests.yml/badge.svg)](https://github.com/bitesizedinsights/audio-transcription-php/actions/workflows/tests.yml)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%5E8.3-777bb4.svg)](composer.json)

Audio transcription for PHP: turn audio and video links, or the newest episodes of podcast feeds, into text with timestamps, SRT and VTT subtitles, speaker labels, translation to English and optional summaries, tags and sentiment. The library calls the [Audio & Video Transcription Actor](https://apify.com/bite-sized-insights/transcription) on [Apify](https://apify.com) and returns typed, immutable DTOs.

## Install the PHP Audio Transcription Package

```bash
composer require bitesizedinsights/audio-transcription
```

## Quick Start: Transcribe an Audio File in PHP

```php
require __DIR__.'/vendor/autoload.php';

use AudioTranscription\Client;

$apiToken = getenv('APIFY_API_TOKEN') ?: getenv('APIFY_TOKEN') ?: 'your_apify_api_token';

$client = (new Client())->setApifyKey($apiToken);

$transcripts = $client->transcribe(['https://example.com/podcast.mp3']);

foreach ($transcripts as $transcript) {
    if ($transcript->isFailed()) {
        echo "{$transcript->url}: {$transcript->error}\n";

        continue;
    }

    echo "{$transcript->language}: {$transcript->text}\n";

    foreach ($transcript->segments as $segment) {
        printf("[%.1fs - %.1fs] %s\n", $segment->start, $segment->end, $segment->text);
    }
}
```

The API key is set with `setApifyKey()`. If you skip it, the client reads `APIFY_API_TOKEN` or `APIFY_TOKEN` from the environment and throws `MissingApiKeyException` on the first API call when neither is set.

You need an Apify account ([sign up](https://console.apify.com/sign-up), new accounts include free monthly credit of $5) and an [API token](https://console.apify.com/account/integrations). Transcription costs from $0.01 per audio minute, see [Pricing](#pricing-cost-per-minute-of-audio).

## Sample Transcript Output

The loop above prints one block per file, for example:

```
en: Welcome to the show. Today we talk about timestamps.
[0.0s - 2.4s] Welcome to the show.
[2.9s - 6.1s] Today we talk about timestamps.
```

With `subtitleFormats: [SubtitleFormat::Srt]`, `$transcript->srt` holds ready-to-save subtitle text:

```
1
00:00:00,000 --> 00:00:02,400
Welcome to the show.

2
00:00:02,900 --> 00:00:06,100
Today we talk about timestamps.
```

With `withSummary`, `withTags` and `withSentiment`, the same `Transcript` also carries `getSummaryText()` ("A short welcome and an introduction to timestamps."), `getTags()` (`['podcast', 'timestamps']`) and `getSentiment()` (`Sentiment::Positive`).

## Pricing: Cost per Minute of Audio

Apify bills per started audio minute that was transcribed:

- Transcription: $0.01 per minute on the free plan, down to $0.007 on higher plans.
- Add-ons (summary, tags, 5W1H, sentiment): from $0.0005 to $0.002 per minute each, only when enabled.
- Speaker labels and translation to English: no extra charge.
- Free plan: 6 runs in total, each transcribing 1 file of up to 10 minutes (60 minutes altogether). Console test runs have the same cap.

A 30-minute podcast costs about $0.30, or about $0.39 with summary and tags. Files that fail and add-ons that fail are not billed. Current prices are on the [Actor page](https://apify.com/bite-sized-insights/transcription).

## Use Cases

- **Podcasts and interviews:** searchable transcripts and show notes with timestamps; pass a podcast feed and the newest episodes are transcribed.
- **Video subtitles:** SRT and WebVTT files for YouTube, HTML5 players and video editors.
- **Meetings and calls:** speaker-labelled transcripts with summary and sentiment.
- **LLM and RAG pipelines:** clean text and tags from audio sources, ready to chunk and embed.

## How to Transcribe Audio and Video in PHP

`Client::transcribe()` starts one run for all URLs and feeds, waits for it to finish and returns one `Transcript` per file in dataset order: the links first, then the episodes of each feed, newest first. A feed that cannot be read gives one failed `Transcript` under the feed's URL.

```php
use AudioTranscription\Language;
use AudioTranscription\SubtitleFormat;

$transcripts = $client->transcribe(
    urls: ['https://example.com/interview.mp4'],
    language: Language::German,
    translateToEnglish: true,
    subtitleFormats: [SubtitleFormat::Srt, SubtitleFormat::Vtt],
    diarize: true,
    numSpeakers: 2,
    maxMinutesPerFile: 30,
    withSummary: true,
    withTags: true,
    with5w1h: true,
    withSentiment: true,
);

// The language can also be a code string; it must be one of the Actor's supported codes (pt-BR is not)
$client->transcribe(['https://example.com/fado.mp3'], language: 'pt');

// Smaller rows: text and subtitles only, no segment list
$client->transcribe(
    ['https://example.com/talk.mp3'],
    subtitleFormats: [SubtitleFormat::Srt],
    includeSegments: false,
);
```

| Parameter | Type | Default | Description |
|---|---|---|---|
| `urls` | `list<string>` | `[]` | Public http(s) links to audio or video files, up to 100, up to 300 MB each. Needed unless `feedUrls` is given |
| `language` | `Language\|string` | `Language::Auto` | One of the Actor's supported language codes such as `en`, `de`, `ja` or `pt` (see its [input schema](https://apify.com/bite-sized-insights/transcription/input-schema); regional codes like `pt-BR` are rejected), a `Language` case, or `auto` to detect it. A string is sent as given, only trimmed (the Actor ignores case); an empty string means `auto`, any other value fails the run with "Unsupported language" |
| `translateToEnglish` | `bool` | `false` | Return the transcript translated into English |
| `subtitleFormats` | `list<SubtitleFormat>` | `[]` | Also return subtitles as `srt` and/or `vtt` text |
| `diarize` | `bool` | `false` | Label segments and subtitle cues with their speaker |
| `numSpeakers` | `?int` | `null` | Known number of speakers, 1 to 20; needs `diarize` |
| `maxMinutesPerFile` | `int` | `60` | Cut longer recordings after this many minutes, 1 to 120 |
| `withSummary` | `bool` | `false` | Add a summary of each transcript |
| `withTags` | `bool` | `false` | Add topic tags for each transcript |
| `with5w1h` | `bool` | `false` | Add who, what, when, where, why and how |
| `withSentiment` | `bool` | `false` | Add the overall sentiment |
| `feedUrls` | `list<string>` | `[]` | RSS or Atom feeds of podcasts, up to 20. Their newest episodes are transcribed, see [Podcast Feeds](#podcast-feeds-time-limits-and-running-again) |
| `maxEpisodesPerFeed` | `int` | `5` | Newest episodes per feed, 1 to 50. Links and episodes make at most 100 files per run |
| `includeSegments` | `bool` | `true` | Return the timestamped segment list. `false` gives a smaller row with `text` and subtitles only and an empty `segments` list |

### Transcript Result: Text, Segments and Subtitles

Every URL produces a `Transcript`, including failed ones (check `status`).

| Property | Type | Description |
|---|---|---|
| `url` | `string` | The processed media URL |
| `status` | `TranscriptStatus` | `Success`, `Partial` or `Failed` |
| `language` | `?string` | Detected or given language code, such as `en` |
| `languageProbability` | `?float` | Confidence of the language detection, 0 to 1 |
| `translated` | `bool` | True when the text is an English translation |
| `durationSeconds` | `?float` | Length of the whole recording, when known |
| `transcribedSeconds` | `float` | Seconds of audio covered by this result |
| `minutesTranscribed` | `int` | Started audio minutes in this result |
| `truncated` | `bool` | True when the minute limit cut the recording short |
| `text` | `?string` | Full transcript, null on failure |
| `segments` | `list<Segment>` | Timestamped segments |
| `speakers` | `?int` | Number of distinct speakers, when requested |
| `diarization` | `?DiarizationStatus` | Outcome of speaker labelling, when requested |
| `srt`, `vtt` | `?string` | Subtitle text, when requested |
| `errorCode`, `error` | `?string` | Reason when the file failed |
| `summary` | `?Summary` | Summary with length statistics, when requested |
| `tags` | `?Tags` | Topic tags, when requested |
| `fiveW1h` | `?array` | Who, what, when, where, why and how, when requested |
| `sentiment` | `?SentimentResult` | Overall sentiment with confidence, when requested |
| `analysisTruncated` | `bool` | True when only the beginning of a very long transcript was analysed |
| `minutesCached` | `int` | Started audio minutes served from the result cache: billed by an earlier run, not billed again |
| `message` | `?string` | What to do next for `Partial` and `Skipped` rows (run the same input again), otherwise null |
| `sourceFeed` | `?string` | The podcast feed URL of an episode (also set on the row of a feed that could not be read), null for plain links |
| `episodeTitle`, `episodePublished`, `episodeGuid` | `?string` | Episode details from the feed, null for plain links. `episodePublished` is ISO 8601 UTC |

Helper methods: `isSuccessful()`, `isPartial()`, `isSkipped()`, `isFailed()`, `needsRerun()` (partial or skipped), `getEpisodePublishedAt()`, `getErrorCode()`, `getSummaryText()`, `getTags()`, `getSentiment()`, `getSegmentCount()`. `Segment` has `id`, `start`, `end`, `text`, `speaker` (`SPEAKER_00`, ...; `null` unless `diarize` is on) and `getDuration()`.

### Chunks for RAG and Semantic Search

`$transcript->chunks()` groups the segments into chunks you can embed. Every chunk keeps its time range, the IDs of its segments and its speakers, so an answer can cite the exact second. A segment is never split, so chunk boundaries are always real segment boundaries.

```php
foreach ($transcript->chunks(maxSeconds: 60, maxCharacters: 1000, overlapSegments: 1, pauseSeconds: 2.0) as $chunk) {
    // $chunk->text is what you embed; store the rest as metadata
    save($chunk->text, [
        'start' => $chunk->start,                        // seconds
        'end' => $chunk->end,
        'speakers' => $chunk->speakers,                  // [] without diarize
        'segment_ids' => $chunk->segmentIds,             // map back to $transcript->segments for playback
        'url' => $transcript->getChunkUrl($chunk),       // https://example.com/ep.mp3#t=125
    ]);
}
```

| Parameter | Default | Closes a chunk when |
|---|---|---|
| `maxSeconds` | `60.0` | the next segment would make the chunk longer than this (first segment start to last segment end) |
| `maxCharacters` | `1000` | the next segment would make the text longer than this |
| `splitOnSpeaker` | `true` | the speaker changes (needs `diarize: true`, otherwise no effect) |
| `pauseSeconds` | `null` | the silence before the next segment is at least this long |
| `overlapSegments` | `0` | not a closing rule: repeats this many segments at the start of the next chunk after a size break. Never carried over a speaker change or a pause |

Typical setups:

- **Fixed time window:** `chunks(maxSeconds: 60, maxCharacters: 100000, splitOnSpeaker: false)`. Predictable, but can cut a thought in two.
- **Size capped:** `chunks(maxSeconds: 600, maxCharacters: 800, overlapSegments: 1)`. Even text size for the embedding model.
- **Speaker and pause aware:** `chunks(splitOnSpeaker: true, pauseSeconds: 2.0)`. Best for interviews and meetings.

A segment longer than the limits becomes a chunk of its own. Smaller windows (30 to 60 seconds) retrieve more precisely, larger ones (120 to 300 seconds) carry more context. `Chunk::getSpeaker()` returns the label when the whole chunk has one speaker, `getDuration()` its length. Chunks serialize with `json_encode()` and `toArray()`. See `examples/07-rag-chunks.php`.

### Helpers: Timestamps, Links and Subtitle Files

```php
echo $transcript->getTimestampedText();             // "[0:00] SPEAKER_00: Welcome to the show." per segment
echo $transcript->segments[1]->getTimestamp();      // "0:02", or "1:02:03" past an hour
echo $transcript->getSegmentUrl($segment);          // "https://example.com/podcast.mp3#t=2" (HTML5 media fragment)
$transcript->saveSrt('episode.srt');                // needs SubtitleFormat::Srt; saveVtt() for WebVTT
```

`saveSrt()` and `saveVtt()` throw a `RuntimeException` when the format was not requested or the file cannot be written.

### Store and Restore Transcripts

`Transcript`, `Segment`, `Summary`, `Tags` and `SentimentResult` implement `JsonSerializable` and have `toArray()`. The array uses the Actor's field names (`transcribed_seconds`, `minutes_transcribed`, ...), so `fromArray()` restores an equal object:

```php
$json = json_encode($transcript);                            // database column, cache, queue payload
$restored = Transcript::fromArray(json_decode($json, true)); // same data again
```

An unknown sentiment label from the service is read as `null` and stored as an empty string.

## Start Now, Collect Later: Run Handles

`transcribe()` blocks until the transcripts are ready. For long recordings, queue jobs or web requests, split it into steps: `start()` returns as soon as the run is created and the work continues on Apify, so you can store the run ID and collect the transcripts later, even from another process.

```php
$run = $client->start(['https://example.com/podcast.mp3'], diarize: true);   // returns at once
$runId = $run->id;                                                          // store it

// later, in the same or another process
$run = $client->wait($runId);            // polls until the run succeeded (or throws)
$transcripts = $client->results($run);   // the same list<Transcript> as transcribe()
```

| Method | Purpose |
| --- | --- |
| `start(...)` | Same arguments as `transcribe()`. Starts the run and returns a `Run`. |
| `getRun(string $runId)` | Looks the run up once, without waiting. Check `$run->status` (`RunStatus`) and `$run->isFinished()`. |
| `wait(Run\|string $run, ?int $timeout = null)` | Polls until the run succeeded. Throws `ApiException` when it ends as `FAILED`, `ABORTED` or `TIMED-OUT` or does not finish within `$timeout` seconds (default `Config::$timeout`). |
| `results(Run\|string $run)` | Reads the transcripts of a succeeded run. Throws `ApiException` for any other status, so call `wait()` first. |
| `abort(Run\|string $run)` | Asks Apify to stop the run and returns it in its new state. |

`results()` and `transcribe()` read the dataset in pages of 100 rows (`limit` and `offset`) until it is complete, following Apify's `X-Apify-Pagination-Total` header, and return all rows as one list. Each page is retried on its own. If a page fails, or the time limit is used up before the last page (see [Retries and Backoff](#retries-and-backoff)), an `ApiException` is thrown and no partial list is returned.

`transcribe()` is `results(wait(start(...)))`. `Run` has `id`, `status`, `defaultDatasetId`, `startedAt`, `finishedAt` and `statusMessage`, implements `JsonSerializable` and has `toArray()`/`fromArray()`. `ApiException::$runId` holds the run the error belongs to, when known.

## Language, Subtitle and Status Enums

| Enum | Values |
|---|---|
| `Language` | Convenience for common codes: `Auto` plus named languages, for example `English` (`en`), `German` (`de`), `Cantonese` (`yue`). Optional, because `language` also accepts any code string such as `'ja'` |
| `SubtitleFormat` | `Srt`, `Vtt` |
| `TranscriptStatus` | `Success`, `Partial`, `Skipped`, `Failed` |
| `DiarizationStatus` | `Ok`, `SkippedTime`, `Failed` |
| `ErrorCode` | `BlockedUrl`, `DownloadFailed`, `TooLarge`, `UnsupportedFormat`, `InvalidMedia`, `NoAudio`, `TooLong`, `NoSpeech`, `TranscriptionFailed`, `ServiceUnavailable`, `RunTimeLimit`, `InvalidFeed`, `NoEpisodes` |
| `Sentiment` | `Positive`, `Neutral`, `Negative` |
| `RunStatus` | `Ready`, `Running`, `Succeeded`, `Failed`, `Aborting`, `Aborted`, `TimingOut`, `TimedOut` |

## Configure Timeouts and the Apify Actor

```php
use AudioTranscription\Client;
use AudioTranscription\Config;

$client = (new Client(new Config(
    timeout: 1800,       // maximum seconds to wait for a run
    requestTimeout: 90,  // timeout of a single HTTP request
)))->setApifyKey($apiToken);
```

`timeout` is how long the client waits (default 600 s) and `runTimeout` is Apify's own time limit of the run, see [Run timeout](#run-timeout). `Config` also accepts `actorId` (default `bite-sized-insights/transcription`) and `baseUrl` (default `https://api.apify.com/v2`). A custom Guzzle client can be passed as second constructor argument, which is handy for tests and proxies.

### Run timeout

Besides the client's own wait (`timeout`, default 600 s), the run start sends Apify's run time limit as the `timeout` query parameter (seconds) of `POST /acts/{id}/runs`, so the platform stops a run when the client has given up. Resolution order: the `runTimeout` argument of `transcribe()` or `start()`, then `Config::$runTimeout`, then `Config::$timeout`. `0` sends nothing and keeps the Actor's own limit (300 s); a `timeout` of 0 or less sends nothing either. Negative values throw an `InvalidArgumentException`. The value is only sent when the run is started, never on polling, abort or dataset requests, and is separate from `requestTimeout`.

**Behavior change:** without `runTimeout` the run limit used to be the Actor's own (300 s) and is now `Config::$timeout` (600 s by default). Long recordings and feeds can need more than that: raise `timeout` (the run limit follows it), set `runTimeout` explicitly, or pass `runTimeout: 0` to keep the Actor's own limit.

```php
$client = (new Client(new Config(timeout: 300, runTimeout: 900)))->setApifyKey($apiToken);
$client->transcribe($urls, runTimeout: 120); // this call only
```

## Podcast Feeds, Time Limits and Running Again

Pass the RSS or Atom address of a podcast (not a web page link) and the newest episodes are transcribed, each as its own `Transcript` with the episode title, publication time and guid:

```php
use AudioTranscription\Config;

$client = (new Client(new Config(timeout: 3700, runTimeout: 3600)))->setApifyKey($apiToken);

$transcripts = $client->transcribe(feedUrls: ['https://feeds.example.com/my-podcast.xml'], maxEpisodesPerFeed: 3);

foreach ($transcripts as $transcript) {
    echo $transcript->episodeTitle, ': ', $transcript->needsRerun() ? $transcript->message : 'done', "\n";
}
```

An hour of audio takes about 8 to 20 minutes of run time, so a feed run needs a longer Apify time limit than the Actor's 300 s default: set `Config::$runTimeout` (or a high `Config::$timeout`, which the run limit follows). The Actor never starts an episode it expects not to finish in time. Such episodes come back as `TranscriptStatus::Skipped` (`ErrorCode::RunTimeLimit`) with a `message`, and a recording that ran out of its own time budget as `Partial`.

**Run the same call again to continue.** Finished work is cached for 90 days: files that were transcribed completely come back instantly, a `Partial` recording continues after the part that was finished, and `Skipped` files are transcribed now. Only newly computed minutes are billed (`minutesTranscribed`), audio served from the cache is reported in `minutesCached`. `needsRerun()` tells you whether another call is needed. The cache is shared across users and keyed by the file's content, language and translation settings; see the Actor's page for the retention details.

Scheduled calls with the same feed only pay for new episodes.

## Retries and Backoff

Failed requests are retried automatically, by default up to 3 times with exponential backoff (1 s, 2 s, 4 s, each with 50 to 100 percent jitter, at most 30 s):

- **Rate limits (429):** retried after at least the `Retry-After` time (seconds or HTTP-date; the backoff delay when the header is missing or invalid). If the server asks for more than `retryMaxDelay`, a `RateLimitException` is thrown right away.
- **Server errors (5xx) and connection failures:** retried for reading results and polling. A `Retry-After` on a 503 is honoured the same way (a longer one than `retryMaxDelay` throws an `ApiException` right away).
- **Starting a run (`start()`, also `abort()`):** only retried after a 429, or after a connection failure that shows the request was never sent (DNS, connect or TLS error, and on Guzzle 8 a connect timeout). After a 5xx or any other timeout the run may already exist, and a repeat would be billed twice, so the error is thrown instead. Guzzle 7 reports a connect timeout like a read timeout (cURL error 28), so there neither is repeated.
- **Usage or spending limit (402):** never retried, a `SpendingLimitException` is thrown right away.
- **Other errors (4xx, including 408):** never retried.

**Overall time limit:** `Config::$timeout` also bounds the retries. For `transcribe()` it covers the run start, the wait for the run and all retries together. `start()`, `getRun()`, `wait()` and `results()` called on their own each get this limit (`wait()` uses its `$timeout` argument if given, `results()` allows at least 30 seconds), and so does `abort()`. No retry is started whose wait would pass the limit, and the timeout of each request is cut to the time left plus 5 seconds. Within `transcribe()`, reading the results of a successful run always gets at least 30 seconds, so a call can take somewhat longer than `timeout`. If polling in `transcribe()` fails because this time is used up (a skipped retry, or a request that outlived it), the client aborts the run (best effort; `wait()` never does) and the error of that last request is thrown.

```php
$client = (new Client(new Config(maxRetries: 5, retryBaseDelay: 2.0, retryMaxDelay: 60.0)))->setApifyKey($apiToken);
// new Config(maxRetries: 0) turns retrying off
```

**Long `Retry-After`:** a wait above `retryMaxDelay` is neither waited out nor shortened to it. Retrying earlier than the server asks would most likely be rejected again and use up the retries, so the error is thrown at once: wait as long as you need before calling again, or raise `retryMaxDelay`.

**Logging retries:** pass a callback as the fourth `Client` argument. It gets a `RetryEvent` (`AudioTranscription\DTO\RetryEvent`) before the wait of each retry, with `method`, `path`, `retry` (from 1), `maxRetries`, `delay` (seconds), `status` (HTTP status or null), `curlError` (cURL error number or null) and `message()`. It is safe to log: it holds no token, query or body, and IDs in the path are masked. Anything the callback throws is ignored.

```php
$client = new Client(onRetry: static fn (\AudioTranscription\DTO\RetryEvent $event) => error_log($event->message()));
```

## Error Handling for Failed Transcriptions

```php
use AudioTranscription\Exception\ApiException;
use AudioTranscription\Exception\RateLimitException;
use AudioTranscription\Exception\SpendingLimitException;

try {
    $transcripts = $client->transcribe(['https://example.com/podcast.mp3']);
} catch (RateLimitException $e) {
    sleep($e->retryAfter);
} catch (SpendingLimitException $e) {
    error_log("Apify limit reached ({$e->errorType}): {$e->getMessage()}");
} catch (ApiException $e) {
    error_log($e->getMessage());
}
```

- `MissingApiKeyException` (extends `ApiException`): no key via `setApifyKey()` and neither `APIFY_API_TOKEN` nor `APIFY_TOKEN` is set.
- `RateLimitException` (extends `ApiException`) is thrown on HTTP 429 and carries `retryAfter` in seconds (the backoff delay when the header is missing or invalid).
- `SpendingLimitException` (extends `ApiException`, so catch it before `ApiException`) is thrown on HTTP 402, when the Apify monthly usage or spending limit is reached. The exception code is 402, `errorType` is the Apify error `type` (null if the body is not parseable), the message carries the API's message, and `runId` is set when a run is known. It is never retried: raise the limit in the Apify Console or wait for the next billing cycle.
- `ApiException` is thrown for other HTTP errors, connection failures, malformed responses, runs that end as `FAILED`, `ABORTED` or `TIMED-OUT`, runs that do not finish within `Config::$timeout` (`transcribe()` then aborts the run on a best-effort basis so it does not keep billing, and the message ends with "and was aborted" if Apify accepted that; `wait()` leaves the run running, call `abort()` yourself), and dataset items that cannot be mapped (the message names the item index). For a failed, aborted or timed-out run the message is `Actor run ended with status X: <reason>` when the run reports a status message (single line, at most 500 characters); `$e->statusMessage` holds the raw reason (at most 2000 characters, null when absent) and `$e->runId` the run ID, so you can look the run up or log it: `catch (ApiException $e) { error_log("{$e->runId}: {$e->statusMessage}"); }`. The error for a run that does not finish in time carries the last known `statusMessage` as well.
- A single file that cannot be transcribed does not throw: its `Transcript` has status `Failed` with `errorCode` and `error`.

## PHP Audio Transcription Examples

Runnable scripts in [`examples/`](examples/); each starts with `$apiToken` (read from `APIFY_API_TOKEN` or `APIFY_TOKEN`):

- `01-basic.php`: transcribe a public domain recording
- `02-subtitles.php`: save SRT and WebVTT files
- `03-public-domain-file.php`: fetch a public domain file (Apollo 11, NASA) to the temp directory, then print timestamped segments
- `04-speakers-and-translation.php`: speaker labels and English translation
- `05-analysis-addons.php`: summary, tags and sentiment
- `06-error-handling.php`: exceptions and failed files
- `07-rag-chunks.php`: speaker and pause aware chunks with time ranges and links, ready to embed
- `08-podcast-feed.php`: transcribe the newest episodes of a podcast feed and detect when to run again

```bash
APIFY_API_TOKEN=your_token php examples/01-basic.php
```

## Run the Tests

```bash
composer install
composer check   # Pint, PHPStan level 8, Pest
```

The tests use mocked HTTP and need no network or token. The opt-in live test and the CI setup are described in [CONTRIBUTING.md](CONTRIBUTING.md).

## FAQ

### How do I transcribe an audio file with PHP?

Install the package, create a `Client` with your Apify token and call `transcribe()` with a public URL of the file. Each result has the full `text` and timestamped `segments`.

### How do I get SRT or VTT subtitles from a video in PHP?

Pass `subtitleFormats: [SubtitleFormat::Srt, SubtitleFormat::Vtt]`. The subtitle text is returned in `$transcript->srt` and `$transcript->vtt`; write it to a `.srt` or `.vtt` file.

### Can I translate speech to English?

Yes. Set `translateToEnglish: true` and the `text`, segments and subtitles are returned in English. `$transcript->translated` tells you whether a translation was applied.

### How do I tell speakers apart?

Set `diarize: true`, optionally with `numSpeakers` when you know it. `$transcript->speakers` holds the number of detected speakers and `$transcript->diarization` the outcome.

### How much does it cost to transcribe audio with PHP?

From $0.01 per started audio minute, with optional add-ons billed per minute on top. See [Pricing](#pricing-cost-per-minute-of-audio) for tiers and examples.

### Can I transcribe a podcast?

Yes: pass its RSS or Atom address as `feedUrls` and set `Config::$runTimeout` high enough for the episodes, see [Podcast Feeds](#podcast-feeds-time-limits-and-running-again). Links to Apple Podcasts, Spotify or YouTube pages are not feeds.

### A call returned `Partial` or `Skipped` rows, what now?

Call `transcribe()` again with the same arguments. Finished work is cached for 90 days and is not billed twice.

### Can I transcribe a local file?

Not directly. The Actor reads public http(s) links, so upload the file somewhere reachable (object storage, a CDN or your own server) and pass that URL to `transcribe()`.

### Which languages are supported?

`language` is a code string such as `en`, `de` or `ja`, and `auto` (the default) detects it. The `Language` enum is a convenience for common codes: `language: Language::German` and `language: 'de'` are the same. Set a fixed language for short or noisy clips.

### How long can a recording be?

Files up to 300 MB. `maxMinutesPerFile` (1 to 120, default 60) cuts longer recordings; only transcribed minutes are billed and `$transcript->truncated` tells you when a file was cut.

### Which audio and video formats are supported?

MP3, M4A/MP4, WAV, OGG/Opus, FLAC, AAC, WebM/MKV and more, as public http(s) links up to 300 MB each.

## Requirements

- PHP 8.3 or newer
- Guzzle 7 or 8
- An Apify account and API token

## Powered by

This package is a thin client for the [Audio & Video Transcription Actor](https://apify.com/bite-sized-insights/transcription) on Apify. It supports language detection or a language code, files up to 300 MB, scheduled runs and API access from any language. New accounts include free monthly credit, [sign up](https://console.apify.com/sign-up) to get started.

## License

MIT, see [LICENSE](LICENSE).
