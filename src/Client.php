<?php

declare(strict_types=1);

namespace AudioTranscription;

use AudioTranscription\DTO\Run;
use AudioTranscription\DTO\Transcript;
use AudioTranscription\Exception\ApiException;
use AudioTranscription\Exception\MissingApiKeyException;
use AudioTranscription\Exception\RateLimitException;
use AudioTranscription\Exception\SpendingLimitException;
use Closure;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use JsonException;
use Throwable;

final class Client
{
    /** Longest wait Apify allows per request. */
    private const MAX_WAIT_SECONDS = 60;

    private readonly Config $config;

    private readonly ClientInterface $http;

    private ?string $apiKey = null;

    /** @var Closure(float): void */
    private readonly Closure $sleeper;

    /**
     * @param  (Closure(float): void)|null  $sleeper  Waits the given seconds between retries; replaced in tests.
     */
    public function __construct(?Config $config = null, ?ClientInterface $http = null, ?Closure $sleeper = null)
    {
        $this->config = $config ?? new Config;
        $this->http = $http ?? new HttpClient;
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    /**
     * Set the Apify API key. Without it, `APIFY_API_TOKEN` or `APIFY_TOKEN` from the environment is used.
     */
    public function setApifyKey(string $apiKey): static
    {
        $this->apiKey = $apiKey;

        return $this;
    }

    /**
     * Transcribe audio or video files and return one result per URL.
     *
     * @param  list<string>  $urls  Public http(s) links, up to 100, up to 300 MB each. Needed unless `$feedUrls` is given.
     * @param  Language|string  $language  One of the Actor's supported codes such as `en`, `de`, `ja`, `pt` (not
     *                                     validated here), or a `Language` case; `auto` (or an empty string) detects it.
     * @param  bool  $translateToEnglish  Return the transcript translated into English.
     * @param  list<SubtitleFormat>  $subtitleFormats  Also return subtitles in these formats.
     * @param  bool  $diarize  Label segments and subtitle cues with their speaker.
     * @param  int|null  $numSpeakers  Known number of speakers, 1 to 20; needs `$diarize`.
     * @param  int  $maxMinutesPerFile  Cut longer recordings after this many minutes, 1 to 120.
     * @param  bool  $withSummary  Add a summary of each transcript.
     * @param  bool  $withTags  Add topic tags for each transcript.
     * @param  bool  $with5w1h  Add who, what, when, where, why and how of each transcript.
     * @param  bool  $withSentiment  Add the overall sentiment of each transcript.
     * @param  list<string>  $feedUrls  RSS or Atom feeds of podcasts, up to 20: their newest episodes are transcribed too.
     * @param  int  $maxEpisodesPerFeed  Newest episodes per feed, 1 to 50. Links and episodes make at most 100 files.
     * @param  bool  $includeSegments  Return the timestamped segment list; off gives smaller rows with text and
     *                                 subtitles only.
     * @param  int|null  $runTimeout  Apify run time limit in seconds for this call, 0 = the Actor's own limit; null =
     *                                `Config::$runTimeout`, which itself defaults to `Config::$timeout`.
     * @return list<Transcript> One per file (and one failed row per feed that could not be read), links first.
     *
     * @throws InvalidArgumentException when neither `$urls` nor `$feedUrls` is given, or `$maxEpisodesPerFeed` is
     *                                  out of range
     * @throws ApiException
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    public function transcribe(
        array $urls = [],
        Language|string $language = Language::Auto,
        bool $translateToEnglish = false,
        array $subtitleFormats = [],
        bool $diarize = false,
        ?int $numSpeakers = null,
        int $maxMinutesPerFile = 60,
        bool $withSummary = false,
        bool $withTags = false,
        bool $with5w1h = false,
        bool $withSentiment = false,
        array $feedUrls = [],
        int $maxEpisodesPerFeed = 5,
        bool $includeSegments = true,
        ?int $runTimeout = null,
    ): array {
        $run = $this->start(
            $urls,
            $language,
            $translateToEnglish,
            $subtitleFormats,
            $diarize,
            $numSpeakers,
            $maxMinutesPerFile,
            $withSummary,
            $withTags,
            $with5w1h,
            $withSentiment,
            $feedUrls,
            $maxEpisodesPerFeed,
            $includeSegments,
            $runTimeout,
        );

        return $this->results($this->pollRun($run, null, true));
    }

    /**
     * Start a transcription run and return at once; the run keeps going on Apify. Take the arguments of
     * `transcribe()`. Keep `$run->id`, then collect the transcripts with `wait()` and `results()`, in this or a
     * later process.
     *
     * @param  list<string>  $urls
     * @param  list<SubtitleFormat>  $subtitleFormats
     * @param  list<string>  $feedUrls
     * @param  int|null  $runTimeout  Apify run time limit in seconds for this call, 0 = the Actor's own limit; null =
     *                                `Config::$runTimeout`, which itself defaults to `Config::$timeout`.
     *
     * @throws InvalidArgumentException when neither `$urls` nor `$feedUrls` is given, or `$maxEpisodesPerFeed` is
     *                                  out of range
     * @throws ApiException
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    public function start(
        array $urls = [],
        Language|string $language = Language::Auto,
        bool $translateToEnglish = false,
        array $subtitleFormats = [],
        bool $diarize = false,
        ?int $numSpeakers = null,
        int $maxMinutesPerFile = 60,
        bool $withSummary = false,
        bool $withTags = false,
        bool $with5w1h = false,
        bool $withSentiment = false,
        array $feedUrls = [],
        int $maxEpisodesPerFeed = 5,
        bool $includeSegments = true,
        ?int $runTimeout = null,
    ): Run {
        if ($runTimeout !== null && $runTimeout < 0) {
            throw new InvalidArgumentException(
                'runTimeout must be a positive number of seconds, or 0 for the Actor default'
            );
        }

        $input = $this->buildInput(
            $urls,
            $language,
            $translateToEnglish,
            $subtitleFormats,
            $diarize,
            $numSpeakers,
            $maxMinutesPerFile,
            $withSummary,
            $withTags,
            $with5w1h,
            $withSentiment,
            $feedUrls,
            $maxEpisodesPerFeed,
            $includeSegments,
        );

        $actor = str_replace('/', '~', $this->config->actorId);
        $options = ['json' => $input];

        $limit = $runTimeout ?? $this->config->runTimeout ?? $this->config->timeout;

        if ($limit > 0) {
            $options['query'] = ['timeout' => $limit];
        }

        return $this->parseRun($this->request('POST', "/acts/{$actor}/runs", $options));
    }

    /**
     * Look a run up once, without waiting for it.
     *
     * @throws ApiException
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    public function getRun(string $runId): Run
    {
        return $this->fetchRun($runId);
    }

    /**
     * Wait until the run has finished successfully. Accepts the run from `start()` or just its ID.
     *
     * @param  int|null  $timeout  Seconds to wait at most; defaults to `Config::$timeout`.
     *
     * @throws ApiException when the run ends as FAILED, ABORTED or TIMED-OUT, or does not finish in time
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    public function wait(Run|string $run, ?int $timeout = null): Run
    {
        return $this->pollRun($run, $timeout, false);
    }

    /**
     * @param  bool  $abortOnExpiry  Abort the run (best effort) when the wait runs out; only `transcribe()` does
     *                               this, a caller of `wait()` may wait again later.
     *
     * @throws ApiException
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    private function pollRun(Run|string $run, ?int $timeout, bool $abortOnExpiry): Run
    {
        $run = is_string($run) ? $this->fetchRun($run) : $run;
        $limit = $timeout ?? $this->config->timeout;
        $deadline = time() + $limit;

        while (true) {
            if ($run->isSuccessful()) {
                return $run;
            }

            if ($run->status->isFailure()) {
                $statusMessage = $this->statusMessage($run);
                $message = "Actor run ended with status {$run->status->value}";

                if ($statusMessage !== null) {
                    $message .= ': '.$this->shorten($statusMessage);
                }

                throw new ApiException($message, 0, null, $run->id, $statusMessage);
            }

            $remaining = $deadline - time();

            if ($remaining <= 0) {
                $message = "Actor run did not finish within {$limit} seconds";

                if ($abortOnExpiry && $this->tryAbort($run->id)) {
                    $message .= ' and was aborted';
                }

                throw new ApiException($message, 0, null, $run->id, $this->statusMessage($run));
            }

            $run = $this->fetchRun($run->id, min(self::MAX_WAIT_SECONDS, $remaining));
        }
    }

    /** The run's statusMessage when non-empty, control characters removed, capped at 2000 characters. */
    private function statusMessage(Run $run): ?string
    {
        if ($run->statusMessage === null) {
            return null;
        }

        $message = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $run->statusMessage));

        return $message === '' ? null : mb_substr($message, 0, 2000);
    }

    private function shorten(string $text): string
    {
        return mb_strlen($text) > 500 ? mb_substr($text, 0, 497).'...' : $text;
    }

    /**
     * Read the transcripts of a successful run: one per file in dataset order, like `transcribe()`. Accepts the
     * run or just its ID.
     *
     * @return list<Transcript>
     *
     * @throws ApiException when the run has not succeeded (call `wait()` first) or the dataset cannot be mapped
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    public function results(Run|string $run): array
    {
        $run = is_string($run) ? $this->fetchRun($run) : $run;

        if (! $run->isSuccessful()) {
            throw new ApiException(
                "Run {$run->id} has status {$run->status->value}; results exist only after SUCCEEDED, call wait()",
                0,
                null,
                $run->id,
            );
        }

        if ($run->defaultDatasetId === null || $run->defaultDatasetId === '') {
            throw new ApiException('Invalid API response: missing dataset ID', 0, null, $run->id);
        }

        return $this->fetchTranscripts($run);
    }

    /**
     * Ask Apify to stop a run. Returns the run in its new state, usually ABORTING or ABORTED.
     *
     * @throws ApiException
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    public function abort(Run|string $run): Run
    {
        $runId = is_string($run) ? $run : $run->id;

        return $this->parseRun($this->request('POST', '/actor-runs/'.rawurlencode($runId).'/abort', [], null, $runId));
    }

    /** Best-effort abort with a short request timeout; true when Apify accepted it, never throws. */
    private function tryAbort(string $runId): bool
    {
        try {
            $this->request(
                'POST',
                '/actor-runs/'.rawurlencode($runId).'/abort',
                [],
                min(10, $this->config->requestTimeout),
                $runId,
            );

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  list<string>  $urls
     * @param  list<SubtitleFormat>  $subtitleFormats
     * @param  list<string>  $feedUrls
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private function buildInput(
        array $urls,
        Language|string $language,
        bool $translateToEnglish,
        array $subtitleFormats,
        bool $diarize,
        ?int $numSpeakers,
        int $maxMinutesPerFile,
        bool $withSummary,
        bool $withTags,
        bool $with5w1h,
        bool $withSentiment,
        array $feedUrls,
        int $maxEpisodesPerFeed,
        bool $includeSegments,
    ): array {
        if ($urls === [] && $feedUrls === []) {
            throw new InvalidArgumentException('Pass at least one URL in $urls or one podcast feed in $feedUrls');
        }

        if ($maxEpisodesPerFeed < 1 || $maxEpisodesPerFeed > 50) {
            throw new InvalidArgumentException('$maxEpisodesPerFeed must be between 1 and 50');
        }

        $input = $urls === [] ? [] : ['urls' => $urls];
        $input += [
            'language' => $this->languageCode($language),
            'maxMinutesPerFile' => $maxMinutesPerFile,
        ];

        $optional = [
            'translateToEnglish' => $translateToEnglish ?: null,
            'subtitleFormats' => $subtitleFormats === []
                ? null
                : array_map(static fn (SubtitleFormat $f): string => $f->value, $subtitleFormats),
            'diarize' => $diarize ?: null,
            'numSpeakers' => $numSpeakers,
            'withSummary' => $withSummary ?: null,
            'withTags' => $withTags ?: null,
            'with5w1h' => $with5w1h ?: null,
            'withSentiment' => $withSentiment ?: null,
            'feedUrls' => $feedUrls === [] ? null : $feedUrls,
            'maxEpisodesPerFeed' => $feedUrls === [] ? null : $maxEpisodesPerFeed,
            'includeSegments' => $includeSegments ? null : false,
        ];

        foreach ($optional as $key => $value) {
            if ($value !== null) {
                $input[$key] = $value;
            }
        }

        return $input;
    }

    private function languageCode(Language|string $language): string
    {
        if ($language instanceof Language) {
            return $language->value;
        }

        $code = trim($language);

        return $code === '' ? Language::Auto->value : $code;
    }

    /**
     * @param  int|null  $waitForFinish  Let Apify hold the request open for up to this many seconds.
     */
    private function fetchRun(string $runId, ?int $waitForFinish = null): Run
    {
        $options = $waitForFinish === null ? [] : ['query' => ['waitForFinish' => $waitForFinish]];

        return $this->parseRun($this->request('GET', '/actor-runs/'.rawurlencode($runId), $options, null, $runId));
    }

    /**
     * @param  array<mixed>  $result
     */
    private function parseRun(array $result): Run
    {
        $data = $this->runData($result);

        if (! is_string($data['id'] ?? null) || $data['id'] === '') {
            throw new ApiException('Invalid API response: missing run ID');
        }

        $status = $data['status'] ?? null;

        if (! is_string($status) || RunStatus::tryFrom($status) === null) {
            throw new ApiException('Invalid API response: missing or unknown run status', 0, null, $data['id']);
        }

        try {
            return Run::fromArray($data);
        } catch (InvalidArgumentException $e) {
            throw new ApiException('Invalid API response: '.$e->getMessage(), 0, $e, $data['id']);
        }
    }

    /**
     * @return list<Transcript>
     */
    private function fetchTranscripts(Run $run): array
    {
        $items = $this->request(
            'GET',
            "/datasets/{$run->defaultDatasetId}/items",
            ['query' => ['format' => 'json']],
            null,
            $run->id,
        );

        $transcripts = [];

        foreach (array_values($items) as $index => $item) {
            try {
                if (! is_array($item)) {
                    throw new InvalidArgumentException('Item must be an object');
                }

                $transcripts[] = Transcript::fromArray($item);
            } catch (InvalidArgumentException $e) {
                throw new ApiException(
                    "Invalid dataset item at index {$index}: ".$e->getMessage(),
                    0,
                    $e,
                    $run->id,
                );
            }
        }

        return $transcripts;
    }

    /**
     * @param  array<mixed>  $result
     * @return array<mixed>
     */
    private function runData(array $result): array
    {
        $data = $result['data'] ?? null;

        if (! is_array($data)) {
            throw new ApiException('Invalid API response: missing run data');
        }

        return $data;
    }

    /**
     * @throws MissingApiKeyException
     */
    private function resolveApiKey(): string
    {
        $key = $this->apiKey ?: (getenv('APIFY_API_TOKEN') ?: getenv('APIFY_TOKEN'));

        if (! is_string($key) || $key === '') {
            throw new MissingApiKeyException;
        }

        return $key;
    }

    /**
     * Sends a request and retries what is safe to repeat: rate limits (429, the request was not processed), server
     * errors (5xx) and connection failures. Starting a run (POST) is only repeated after a 429 or a failed
     * connection, because after a 5xx or a timeout the run may already exist and a repeat would bill it twice.
     * A 402 (usage or spending limit reached) is never retried.
     *
     * @param  array<string, mixed>  $options
     * @return array<mixed>
     *
     * @throws ApiException
     * @throws RateLimitException
     * @throws SpendingLimitException
     */
    private function request(
        string $method,
        string $path,
        array $options = [],
        ?int $timeout = null,
        ?string $runId = null,
    ): array {
        $options['headers'] = [
            'Authorization' => 'Bearer '.$this->resolveApiKey(),
            'Accept' => 'application/json',
        ];
        $options['timeout'] = $timeout ?? $this->config->requestTimeout;

        for ($attempt = 0; ; $attempt++) {
            try {
                $response = $this->http->request($method, rtrim($this->config->baseUrl, '/').$path, $options);
                $decoded = json_decode($response->getBody()->getContents(), true, 512, JSON_THROW_ON_ERROR);
            } catch (BadResponseException $e) {
                $status = $e->getResponse()->getStatusCode();
                $retryable = $status === 429 || ($status >= 500 && $method !== 'POST');
                $delay = $retryable && $attempt < $this->config->maxRetries
                    ? $this->retryDelay($attempt, $status === 429 ? $this->retryAfter($e) : null)
                    : null;

                if ($delay === null) {
                    $this->handleBadResponse($e, $attempt, $runId);
                }

                ($this->sleeper)($delay);

                continue;
            } catch (JsonException $e) {
                throw new ApiException('Invalid API response: malformed JSON', 0, $e);
            } catch (GuzzleException $e) {
                // A failed connection never reached the server, so it is safe to repeat even for POST.
                $retryable = $e instanceof ConnectException || $method !== 'POST';

                if ($retryable && $attempt < $this->config->maxRetries) {
                    ($this->sleeper)($this->retryDelay($attempt, null) ?? 0.0);

                    continue;
                }

                throw new ApiException('API request failed: '.$e->getMessage(), 0, $e);
            }

            if (! is_array($decoded)) {
                throw new ApiException('Invalid API response: unexpected JSON');
            }

            return $decoded;
        }
    }

    /**
     * Seconds to wait before the next retry: exponential from the base delay with 50 to 100 percent jitter, at least
     * the server's `Retry-After`. Null when the server asks for a longer wait than the configured maximum.
     */
    private function retryDelay(int $attempt, ?int $retryAfter): ?float
    {
        if ($retryAfter !== null && $retryAfter > $this->config->retryMaxDelay) {
            return null;
        }

        $jittered = $this->backoff($attempt) * (random_int(500, 1000) / 1000);

        return max($jittered, (float) ($retryAfter ?? 0));
    }

    private function backoff(int $attempt): float
    {
        return min($this->config->retryMaxDelay, $this->config->retryBaseDelay * (2 ** $attempt));
    }

    /**
     * The `Retry-After` header in whole seconds, from its delay-seconds or HTTP-date form. Null when missing or invalid.
     */
    private function retryAfter(BadResponseException $e): ?int
    {
        $value = trim($e->getResponse()->getHeaderLine('Retry-After'));

        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : max(0, $timestamp - time());
    }

    private function handleBadResponse(BadResponseException $e, int $attempt, ?string $runId = null): never
    {
        $response = $e->getResponse();

        if ($response->getStatusCode() === 402) {
            [$type, $message] = $this->apifyError($e);

            throw new SpendingLimitException(
                $message !== null
                    ? "Apify usage or spending limit reached: {$message}"
                    : 'Apify usage or spending limit reached',
                $type,
                $e,
                $runId,
            );
        }

        if ($response->getStatusCode() === 429) {
            $retryAfter = $this->retryAfter($e) ?? (int) ceil($this->backoff($attempt));

            throw new RateLimitException('Rate limit exceeded', $retryAfter);
        }

        throw new ApiException(
            "API request failed with status {$response->getStatusCode()}: ".$e->getMessage(),
            $response->getStatusCode(),
            $e,
        );
    }

    /**
     * The Apify error `type` and `message` of an error response, each stripped of control characters and capped at 500
     * characters; null for a part that is missing or when the body is not the expected JSON.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function apifyError(BadResponseException $e): array
    {
        try {
            $body = $e->getResponse()->getBody();
            $body->rewind();
            $decoded = json_decode($body->getContents(), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return [null, null];
        }

        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;

        if (! is_array($error)) {
            return [null, null];
        }

        return [$this->cleanText($error['type'] ?? null), $this->cleanText($error['message'] ?? null)];
    }

    private function cleanText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));

        if ($clean === '') {
            return null;
        }

        return mb_substr($clean, 0, 500);
    }
}
