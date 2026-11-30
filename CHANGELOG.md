# Changelog

All notable changes to this project are documented in this file. The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- `results()` and `transcribe()` read the dataset in pages of 100 rows (`limit`/`offset`) until `X-Apify-Pagination-Total` is reached (without the header: until a page has fewer than 100 rows), instead of in a single unpaged request. A short or empty page below the total does not end the reading. All pages share the existing time limit; when it is used up before the next page, an `ApiException` is thrown and no partial result is returned. The public API is unchanged.
- Retry hook: an optional fourth `Client` constructor argument `$onRetry` receives a `DTO\RetryEvent` (method, path with masked IDs, retry number, delay, HTTP status or cURL error, `message()`; no token or query) before the wait of each retry, for logging. What it throws is ignored. The retry rules now live in one internal class, `Support\Retrier`.
- `ApiException::$statusMessage` (?string, last constructor parameter, default null): the run's raw `statusMessage` (control characters stripped, capped at 2000 characters), set for failed, aborted and timed-out runs and for the run-not-finished error, together with `$runId`. `Run` gains a nullable `statusMessage`.
- A per-call `runTimeout` argument (`?int`, last, optional) on `Client::transcribe()` and `Client::start()`. Precedence: per call, then `Config::$runTimeout`, then `Config::$timeout`; 0 sends no `timeout` query. Negative values throw `InvalidArgumentException`, also in `Config`.
- `SpendingLimitException` (extends `ApiException`) for HTTP 402, when the Apify monthly usage or spending limit is reached. Code 402, `errorType` is the Apify error `type`, the message carries the API's message (control characters stripped, capped at 500 characters), `runId` is set where the run is known. 402 is never retried. Other statuses behave as before.

### Fixed

- The public `abort()` is now bounded by `Config::$timeout` like the other calls: a retry whose wait would pass it is skipped and the request timeout is cut to the time left plus 5 seconds.
- Retry safety: starting a run is no longer repeated after a `ConnectException` that can mean the request was already sent. Guzzle 7 reports a read timeout (cURL error 28) and an empty reply (52) that way, so a run could be started and billed twice. It is now repeated only after a 429 or when the request provably never left (cURL errors 5, 6, 7 and 35, a Guzzle 8 `ConnectTimeoutException`, or a connection failure without a cURL code that is not a timeout). On Guzzle 7 a connect timeout is therefore no longer retried on the run start.
- Retries now respect `Config::$timeout`, which covers the run start, the wait and all retries (see the README for the single-step methods; only `transcribe()` aborts): a retry whose wait would pass it is skipped, each request's timeout is cut to the time left plus 5 seconds (reading the results of a successful run keeps at least 30 seconds), and when polling fails because the time is used up the run is aborted (best effort).
- `Retry-After` is now honoured on 503 responses too, not only on 429. One longer than `retryMaxDelay` is not waited out and the error is thrown.
- The best-effort abort after an expired `timeout` is no longer retried.
- A 429 without `Retry-After` is now retried with the normal backoff instead of being treated as a 60 second wait that exceeded `retryMaxDelay`, and an HTTP-date `Retry-After` is parsed instead of read as 0 (past dates count as 0). `RateLimitException::$retryAfter` is the current backoff delay when the header is missing or invalid, instead of 60.

### Changed

- `llm.txt` has a fixed outline; its API, DTO, enum, `Config` and exception reference is generated from the code (`composer llm`) and `composer check` fails when it is out of date.
- A failed, aborted or timed-out run now reports the Actor's own reason: the message is `Actor run ended with status X: <statusMessage>` when the run has a non-empty string `statusMessage` (control characters stripped, capped at 500 characters), unchanged otherwise.
- Behavior change: the run start now sends Apify's run time limit (`timeout` query, seconds) and defaults it to `Config::$timeout` (600 s), so a run can no longer outlive the client's wait; before, the Actor's own 300 s limit applied unless `Config::$runTimeout` was set. Long recordings and feeds may need a higher `timeout`/`runTimeout`; opt out with `runTimeout: 0` to keep the Actor's own limit.
- `transcribe()` now aborts the run (best effort, short request timeout, errors ignored) when `Config::$timeout` expires, so an orphaned run no longer keeps running and billing. The `ApiException` says "... and was aborted" only if the abort was accepted and carries `$runId`. `wait()` does not abort; call `abort()` yourself.

## [0.2.0] - 2026-11-15

### Changed

- Guzzle 8 supported, Guzzle 7 still allowed (`guzzlehttp/guzzle: ^7.0 || ^8.0`).
- Breaking: the Apify API key is no longer a `Client` constructor argument or a `Config` property. Use `(new Client())->setApifyKey($apiToken)`. Without it the client reads `APIFY_API_TOKEN` or `APIFY_TOKEN` from the environment.

### Added

- `language` accepts `Language|string` in `transcribe()` and `start()`: a language code string such as `en`, `de`, `ja` or `pt` is passed on (trimmed, an empty string means `auto`), the `Language` enum keeps working. The code must be one of the Actor's supported codes (see its [input schema](https://apify.com/bite-sized-insights/transcription/input-schema)), otherwise the Actor rejects the input with "Unsupported language"; there is no client-side validation, so the list can grow without a library update.
- `includeSegments` argument (default `true`) for `transcribe()` and `start()`: `false` returns smaller rows with `text` and subtitles but an empty `segments` list. It is only sent when `false`.
- Docs: free-plan limits (6 runs in total, 1 file of up to 10 minutes each, Console test runs included).
- Run handles for starting now and collecting later: `Client::start()` (arguments of `transcribe()`, returns a `Run` at once), `getRun()`, `wait()`, `results()` and `abort()`. `transcribe()` behaves as before and is `results(wait(start(...)))`. New `Run` DTO and `RunStatus` enum; `wait()` keeps polling while a run is `ABORTING` or `TIMING-OUT`. `ApiException::$runId` carries the run the error belongs to.
- Podcast feeds: `Client::transcribe()` accepts `feedUrls` and `maxEpisodesPerFeed` (and `urls` may be omitted). `Transcript` gets `minutesCached`, `message`, `sourceFeed`, `episodeTitle`, `episodePublished`, `episodeGuid`, `isSkipped()`, `needsRerun()` and `getEpisodePublishedAt()`; `TranscriptStatus::Skipped` and `ErrorCode::RunTimeLimit`, `InvalidFeed`, `NoEpisodes`.
- `Config::$runTimeout` sets Apify's time limit of the run (the Actor's default of 300 s is too short for feeds).
- `Transcript::chunks()` and the `Chunk` DTO: time-aware chunks for RAG with start, end, segment IDs and speakers, limits by seconds and characters, optional split on speaker change and pause, optional overlap. `Transcript::getChunkUrl()` links to the chunk start.
- Automatic retrying with exponential backoff and jitter (`Config::$maxRetries`, `$retryBaseDelay`, `$retryMaxDelay`): rate limits honour `Retry-After`, 5xx and connection failures are retried, and starting a run is not repeated after a 5xx or timeout.
- Convenience helpers: `Segment::getTimestamp()`, `Transcript::getSegmentUrl()`, `Transcript::getTimestampedText()`, `Transcript::saveSrt()` and `Transcript::saveVtt()`.
- `toArray()` and `JsonSerializable` on `Transcript`, `Segment`, `Summary`, `Tags` and `SentimentResult`, in the Actor's field names, so transcripts can be stored and restored with `fromArray()`.
- `Segment::$speaker`: the speaker label of a segment when `diarize` is on, otherwise `null`.
- `Client::setApifyKey()` and `MissingApiKeyException`, thrown on the first API call when no key is available.

## [0.1.0] - 2026-11-08

### Added

- `Client::transcribe()` for audio and video transcription with language, translation, subtitle, speaker label and analysis options.
- Typed DTOs `Transcript`, `Segment`, `Summary`, `Tags` and `SentimentResult`.
- Enums `Language`, `SubtitleFormat`, `TranscriptStatus`, `DiarizationStatus`, `ErrorCode` and `Sentiment`.
- `ApiException` and `RateLimitException`.
- Injectable Guzzle client for testing.
