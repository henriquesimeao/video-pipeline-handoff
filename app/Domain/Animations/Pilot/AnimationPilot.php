<?php

declare(strict_types=1);

namespace App\Domain\Animations\Pilot;

use App\Domain\Animations\Claude\AnimationCost;
use App\Domain\Animations\Claude\AnimationSettings;
use App\Domain\Animations\Claude\AnthropicClient;
use App\Domain\Animations\Claude\AnthropicFailure;
use App\Domain\Animations\Claude\AnthropicRequest;
use App\Domain\Animations\Claude\AnthropicUsage;
use App\Domain\Render\HyperFramesRenderer;
use App\Domain\Render\RendererClient;
use App\Domain\Render\RendererException;
use App\Domain\Render\RenderRequest;
use App\Domain\Render\RenderStatus;
use Closure;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * The validation loop of the animation pilot (decision 110), for one scene:
 *
 * 1. a Claude call (the first with the scene; the next ones a single-turn correction with the previous page and its
 *    errors), its real usage recorded at once in `cost_ledger` (provider `anthropic`, the video, no step) — also for
 *    a refusal, a cut answer or a broken stream, which are billed;
 * 2. the single ```html block of the answer and the cheap PHP checks ({@see GeneratedPage}: size, exact prefix,
 *    clocks in scripts);
 * 3. the composition folder ({@see AnimationPilotFolder}), `POST /lint` (every page rule of the renderer), three
 *    stills (`/snapshots` at `pipeline.animation.snapshot_fractions` of the scene) and the MP4 (`/renders`, polled).
 *
 * Only failures of the page go back to Claude in the next call (at most `pipeline.animation.max_attempts` calls per
 * run): the PHP checks, a `/lint` result with errors, a 422 `invalid_composition`, a 500 `snapshot_failed`, and a
 * render job that failed with the page's message (`generated_animation page failed|refused: …`). An answer cut at
 * `max_tokens` (or at the context window) gets a different correction: the same scene, no previous page, and the
 * instruction to think briefly and write a smaller page ({@see AnimationPromptBuilder::correction()}). The
 * renderer's page
 * messages go back in full (up to 2 000 characters). Every other failure ends the run without another paid call
 * ({@see PilotStopped}, pt_BR): missing key, HTTP or connection error of the API, refusal, any other renderer answer
 * (503 `engine_unavailable` or still `busy`, 507, other 422s, 404, 5xx, unreachable, the token refused), a render job
 * that failed for another reason, the render not finishing in `render_wait_seconds` once running (or staying queued
 * past `queue_wait_seconds`), a cost that cannot be recorded. Any other exception ends the run as
 * {@see PilotInterrupted}, carrying the attempts so far.
 *
 * `$say` receives progress lines (pt_BR) for the command. Never prints or stores the key.
 */
final readonly class AnimationPilot
{
    private const int BUSY_RETRIES = 5;

    /** Start of the job error of a render that failed because of the page (T24b/T24c README). */
    private const string PAGE_FAILURE_PREFIX = GeneratedPage::TEMPLATE_KEY.' page ';

    public function __construct(
        private AnthropicClient $client,
        private AnimationPromptBuilder $prompts,
        private AnimationCost $cost,
        private AnimationPilotFolder $folder,
        private RendererClient $renderer,
    ) {}

    public static function model(): string
    {
        $model = config('pipeline.animation.model');

        return is_string($model) && $model !== '' ? $model : 'claude-opus-5-5';
    }

    public static function effort(): string
    {
        return AnimationSettings::effort();
    }

    public static function maxTokens(): int
    {
        return AnimationSettings::maxTokens();
    }

    /**
     * Fails before any paid call when `ANIMATION_EFFORT`, `ANIMATION_MAX_TOKENS` or
     * `ANIMATION_ESTIMATED_OUTPUT_TOKENS` is invalid.
     *
     * @throws AnimationPilotException
     */
    public static function assertConfigured(): void
    {
        $problems = AnimationSettings::problems();

        if ($problems !== []) {
            throw new AnimationPilotException(implode(' ', $problems).' Corrija o .env; nada foi enviado ao Claude.');
        }
    }

    public static function maxAttempts(): int
    {
        $attempts = config('pipeline.animation.max_attempts');

        return is_int($attempts) && $attempts >= 1 ? min($attempts, 10) : 3;
    }

    /**
     * Estimate of the first call, of a run that uses every attempt (each correction also sends back a page of about
     * the estimated output), and the ceiling of one call: its input plus `max_tokens` of output at the output price
     * (what a call that thinks until the cap would cost).
     *
     * @return array{first: AnthropicUsage, first_usd: string, worst_usd: string, ceiling_usd: string}
     */
    public function estimate(AnimationScene $scene): array
    {
        $first = AnimationCost::estimatedUsage($this->prompts->system(), $this->prompts->user($scene));
        $correction = new AnthropicUsage($first->inputTokens + AnimationCost::estimatedOutputTokens(), $first->outputTokens);
        $worst = $first;

        for ($attempt = 2; $attempt <= self::maxAttempts(); $attempt++) {
            $worst = $worst->plus($correction);
        }

        return [
            'first' => $first,
            'first_usd' => $this->cost->costOf(self::model(), $first),
            'worst_usd' => $this->cost->costOf(self::model(), $worst),
            'ceiling_usd' => $this->cost->costOf(self::model(), new AnthropicUsage($first->inputTokens, self::maxTokens())),
        ];
    }

    /**
     * @param  (Closure(string): void)|null  $say
     *
     * @throws AnimationPilotException when the output budget settings are invalid (before any call)
     * @throws PilotInterrupted on an unexpected error, with the attempts made so far
     */
    public function run(AnimationScene $scene, ?Closure $say = null): PilotRun
    {
        self::assertConfigured();

        $say ??= static function (string $line): void {};
        $runId = now(self::timezone())->format('Ymd-His').'-'.Str::lower(substr((string) Str::ulid(), -6));
        $runDir = AnimationPilotFolder::runDir($scene, $runId);
        $system = $this->prompts->system();
        $attempts = [];
        $stopped = null;
        $unexpected = null;
        $previousHtml = null;
        $errors = [];
        $cut = false;

        for ($number = 1; $number <= self::maxAttempts(); $number++) {
            $user = $number === 1 ? $this->prompts->user($scene) : $this->prompts->correction($scene, $previousHtml, $errors, $cut);
            $estimated = AnimationCost::estimatedUsage($system, $user);
            $attempt = new PilotAttempt($number, $number === 1 ? 'initial' : 'correction', $this->cost->costOf(self::model(), $estimated), $estimated);
            $attempts[] = $attempt;
            $started = hrtime(true);

            $say(sprintf(
                'Chamada %d/%d (%s): estimativa ~%d tokens de entrada + ~%d de saída = US$ %s.',
                $number, self::maxAttempts(), $number === 1 ? 'inicial' : 'correção', $estimated->inputTokens, $estimated->outputTokens, $attempt->estimateUsd,
            ));

            try {
                $this->attempt($scene, $attempt, $system, $user, $runDir, $runId, $say);
            } catch (PilotStopped $exception) {
                $stopped = $exception->getMessage();
            } catch (Throwable $exception) {
                $unexpected = $exception;
                $stopped = sprintf('Erro inesperado (%s): %s', class_basename($exception), self::redact($exception->getMessage()));
            } finally {
                $attempt->seconds = (hrtime(true) - $started) / 1e9;
            }

            if ($stopped !== null || $attempt->succeeded()) {
                break;
            }

            $previousHtml = $attempt->html ?? $previousHtml;
            $errors = $attempt->html === null && $previousHtml !== null ? [...$errors, ...$attempt->errors] : $attempt->errors;
            $cut = in_array($attempt->stopReason, [AnthropicFailure::MAX_TOKENS, AnthropicFailure::CONTEXT_WINDOW], true);
        }

        $run = new PilotRun($runId, $runDir, self::model(), self::effort(), $attempts, $stopped);

        if ($unexpected !== null) {
            throw new PilotInterrupted($run, $unexpected);
        }

        return $run;
    }

    /**
     * One attempt: errors of the page land in `$attempt->errors`; a stop throws {@see PilotStopped}.
     *
     * @param  Closure(string): void  $say
     *
     * @throws PilotStopped
     */
    private function attempt(AnimationScene $scene, PilotAttempt $attempt, string $system, string $user, string $runDir, string $runId, Closure $say): void
    {
        try {
            $response = $this->client->send(new AnthropicRequest(self::model(), self::effort(), self::maxTokens(), $system, $user));
        } catch (AnthropicFailure $failure) {
            $attempt->stopReason = $failure->errorCode;
            $this->record($scene, $attempt, $failure->usage, $say);
            $attempt->errors[] = $failure->getMessage();
            $say('  '.$failure->getMessage());

            if ($failure->endsRun()) {
                throw new PilotStopped($failure->getMessage());
            }

            return;
        }

        $attempt->stopReason = $response->stopReason;
        $this->record($scene, $attempt, $response->usage, $say);

        try {
            $attempt->html = GeneratedPage::extract($response->text);
        } catch (PageRejected $rejected) {
            $this->rejected($attempt, $rejected->issues);
            $say('  Resposta sem um bloco ```html único.');

            return;
        }

        $issues = GeneratedPage::check($attempt->html);

        if ($issues !== []) {
            $this->rejected($attempt, $issues);
            $say(sprintf('  Checagem estática: %d problema(s): %s', count($issues), implode('; ', array_map(static fn (PageIssue $issue): string => $issue->rule, $issues))));

            return;
        }

        try {
            $attempt->compositionDir = $this->folder->write($scene, $runDir, $attempt->number, $attempt->html);
        } catch (PageRejected $rejected) {
            $this->rejected($attempt, $rejected->issues);
            $say(sprintf('  Checagem estática: %s', implode('; ', array_map(static fn (PageIssue $issue): string => $issue->rule, $rejected->issues))));

            return;
        } catch (AnimationPilotException $exception) {
            throw new PilotStopped($exception->getMessage());
        }

        $attempt->staticErrors = [];
        $say('  Checagem estática: ok.');

        if (! $this->lint($attempt, $say) || ! $this->snapshots($scene, $attempt, $runDir, $say)) {
            return;
        }

        $this->render($scene, $attempt, $runId, $runDir, $say);
    }

    /**
     * @param  list<PageIssue>  $issues
     */
    private function rejected(PilotAttempt $attempt, array $issues): void
    {
        $attempt->staticErrors = array_map(static fn (PageIssue $issue): array => $issue->toArray(), $issues);
        $attempt->errors = array_map(static fn (PageIssue $issue): string => (string) $issue, $issues);
    }

    /**
     * Records the billed usage of a call (none for a call that got no answer).
     *
     * @param  Closure(string): void  $say
     *
     * @throws PilotStopped when the cost cannot be recorded (no further call is made)
     */
    private function record(AnimationScene $scene, PilotAttempt $attempt, ?AnthropicUsage $usage, Closure $say): void
    {
        if ($usage === null) {
            return;
        }

        $attempt->usage = $usage;

        try {
            $attempt->costUsd = $this->cost->costOf(self::model(), $usage);
            $rows = $this->cost->record(self::model(), $usage, $scene->channel, $scene->video);
        } catch (Throwable $exception) {
            throw new PilotStopped('O custo da chamada não pôde ser registrado no cost_ledger: '.self::redact($exception->getMessage()));
        }

        $attempt->ledgerIds = array_map(static fn ($row): string => (string) $row->getKey(), $rows);
        $say(sprintf(
            '  Tokens: entrada %d, saída %d%s; custo US$ %s.',
            $usage->inputTokens,
            $usage->outputTokens,
            $usage->cacheCreationInputTokens + $usage->cacheReadInputTokens > 0
                ? sprintf(' (cache: escrita %d, leitura %d)', $usage->cacheCreationInputTokens, $usage->cacheReadInputTokens)
                : '',
            $attempt->costUsd,
        ));
    }

    /**
     * @param  Closure(string): void  $say
     *
     * @throws PilotStopped
     */
    private function lint(PilotAttempt $attempt, Closure $say): bool
    {
        $directory = (string) $attempt->compositionDir;

        try {
            $result = $this->withBusyRetry(fn () => $this->renderer->lint($directory));
        } catch (RendererException $exception) {
            $this->pageErrorOrStop($attempt, $exception, 'lint');
            $say('  Lint: '.$exception->getMessage());

            return false;
        }

        $attempt->lint = ['ok' => $result->ok, 'errors' => $result->errors, 'warnings' => $result->warnings];

        if (! $result->ok) {
            $attempt->errors = array_map(
                static fn (array $issue): string => (string) new PageIssue($issue['rule'], $issue['message'], $issue['line'] ?? null),
                $result->errors === [] ? [['rule' => 'lint', 'message' => 'hyperframes lint failed without details.']] : $result->errors,
            );
            $say(sprintf('  Lint: %d erro(s): %s', max(1, count($result->errors)), implode('; ', array_unique(array_map(static fn (array $issue): string => $issue['rule'], $result->errors)))));

            return false;
        }

        $say(sprintf('  Lint: ok%s.', $result->warnings === [] ? '' : sprintf(' (%d aviso(s))', count($result->warnings))));

        return true;
    }

    /**
     * @param  Closure(string): void  $say
     *
     * @throws PilotStopped
     */
    private function snapshots(AnimationScene $scene, PilotAttempt $attempt, string $runDir, Closure $say): bool
    {
        $duration = (float) $scene->durationSeconds;
        $at = array_map(static fn (float $fraction): float => round($duration * $fraction, 3), self::fractions());

        try {
            $attempt->snapshots = $this->withBusyRetry(fn () => $this->renderer->snapshot(
                (string) $attempt->compositionDir,
                $at,
                AnimationPilotFolder::snapshotsDir($runDir, $attempt->number),
                $scene->variables,
            ));
        } catch (RendererException $exception) {
            $this->pageErrorOrStop($attempt, $exception, 'snapshots');
            $say('  Capturas: '.$exception->getMessage());

            return false;
        }

        $say(sprintf('  Capturas: %d (em %s s).', count($attempt->snapshots), implode(', ', array_map(static fn (float $second): string => (string) $second, $at))));

        return true;
    }

    /**
     * Submits the render and polls it. Time spent `queued` in the service counts against `queue_wait_seconds`, the
     * time once it runs against `render_wait_seconds`.
     *
     * @param  Closure(string): void  $say
     *
     * @throws PilotStopped
     */
    private function render(AnimationScene $scene, PilotAttempt $attempt, string $runId, string $runDir, Closure $say): void
    {
        $id = sprintf('pilot-%s-%s-a%d', $scene->sceneId, str_replace('-', '', substr($runId, -6)), $attempt->number);
        $output = AnimationPilotFolder::outputPath($runDir, $attempt->number);
        $started = hrtime(true);

        try {
            $status = $this->withBusyRetry(fn () => $this->renderer->submit(new RenderRequest(
                id: $id,
                compositionDir: (string) $attempt->compositionDir,
                output: $output,
                fps: $scene->fps,
                quality: HyperFramesRenderer::sceneQuality(),
                videoBitrate: HyperFramesRenderer::sceneVideoBitrate(),
                variables: $scene->variables,
            )));
        } catch (RendererException $exception) {
            $attempt->render = ['id' => $id, 'ok' => false, 'error' => $exception->detail ?? $exception->getMessage()];
            $this->pageErrorOrStop($attempt, $exception, 'render');
            $say('  Render: '.$exception->getMessage());

            return;
        }

        $status = $this->poll($id, $status, $attempt);
        $seconds = round((hrtime(true) - $started) / 1e9, 1);

        if ($status->isFailed()) {
            $message = self::renderError($status);
            $attempt->render = ['id' => $id, 'ok' => false, 'seconds' => $seconds, 'error' => $message];

            if (! self::isPageFailure($status)) {
                throw new PilotStopped(sprintf(
                    'O render %s falhou por um motivo que não é da página (%s); o piloto parou sem outra chamada ao Claude.',
                    $id,
                    mb_strimwidth(($status->errorCode !== null ? "{$status->errorCode}: " : '').($status->error ?? 'sem mensagem'), 0, 300, '…'),
                ));
            }

            $attempt->errors[] = '[render] '.$message;
            $say('  Render falhou: '.mb_strimwidth($message, 0, 300, '…'));

            return;
        }

        $attempt->render = [
            'id' => $id,
            'ok' => true,
            'output' => $status->output ?? $output,
            'seconds' => $seconds,
            'duration_ms' => $status->durationMs,
            'size_bytes' => $status->sizeBytes,
        ];
        $say(sprintf('  Render: ok em %s s (%s).', $seconds, $status->output ?? $output));
    }

    /**
     * Polls the render until it is done or failed.
     *
     * @throws PilotStopped when it waits too long, or the status cannot be read
     */
    private function poll(string $id, RenderStatus $status, PilotAttempt $attempt): RenderStatus
    {
        $queued = $status->isQueued();
        $since = hrtime(true);
        $slept = 0;

        while (! $status->isFinished()) {
            if ($status->isQueued() !== $queued) {
                $queued = $status->isQueued();
                $since = hrtime(true);
                $slept = 0;
            }

            // Sleeps are counted too, so the limits hold whatever the clock (tests fake the sleeps).
            $waited = max($slept, (int) floor((hrtime(true) - $since) / 1e9));
            $limit = $queued ? self::queueWaitSeconds() : self::renderWaitSeconds();

            if ($waited >= $limit) {
                $attempt->render = ['id' => $id, 'ok' => false, 'error' => $queued ? 'queue_timeout' : 'timeout'];

                throw new PilotStopped($queued
                    ? sprintf('O render %s ficou na fila do renderer por mais de %d s (outro render ocupando o serviço?); o piloto parou sem outra chamada ao Claude.', $id, $limit)
                    : sprintf('O render %s não terminou em %d s depois de começar; confira o serviço (docker compose logs renderer). O piloto parou sem outra chamada ao Claude.', $id, $limit));
            }

            Sleep::for(self::pollSeconds())->seconds();
            $slept += self::pollSeconds();

            try {
                $status = $this->withBusyRetry(fn () => $this->renderer->status($id));
            } catch (RendererException $exception) {
                $attempt->render = ['id' => $id, 'ok' => false, 'error' => $exception->getMessage()];

                throw self::stop('render', $exception);
            }
        }

        return $status;
    }

    /**
     * A renderer refusal of the page (422 `invalid_composition`, or 500 `snapshot_failed` for the stills) goes back
     * to Claude with the service's full message; any other renderer error ends the run.
     *
     * @throws PilotStopped
     */
    private function pageErrorOrStop(PilotAttempt $attempt, RendererException $exception, string $stage): void
    {
        $page = ($exception->status === 422 && $exception->errorCode === 'invalid_composition')
            || ($stage === 'snapshots' && $exception->status === 500 && $exception->errorCode === 'snapshot_failed');

        if (! $page) {
            throw self::stop($stage, $exception);
        }

        $tail = array_slice($exception->logTail, -15);
        $attempt->errors[] = mb_strimwidth(
            "[{$stage}] {$exception->errorCode}: ".($exception->detail ?? $exception->getMessage()).($tail === [] ? '' : "\n".implode("\n", $tail)),
            0,
            AnimationPromptBuilder::MAX_ERROR_CHARS,
            '…',
        );
    }

    private static function stop(string $stage, RendererException $exception): PilotStopped
    {
        return new PilotStopped(sprintf(
            'O renderer falhou em /%s por um motivo que não é da página (%s); o piloto parou sem outra chamada ao Claude.',
            $stage === 'render' ? 'renders' : $stage,
            $exception->getMessage(),
        ));
    }

    /**
     * Whether a failed render job failed because of the page: refused at job start (`invalid_composition`) or with
     * the page's own errors (`generated_animation page failed: …`, no code), the deadline of a generated page
     * included.
     */
    private static function isPageFailure(RenderStatus $status): bool
    {
        if ($status->errorCode === 'invalid_composition') {
            return true;
        }

        return $status->errorCode === null && str_starts_with(trim($status->error ?? ''), self::PAGE_FAILURE_PREFIX);
    }

    /**
     * The page's message of a failed render (the service keeps the first 2 000 characters), with the end of the log.
     */
    private static function renderError(RenderStatus $status): string
    {
        $tail = array_slice($status->logTail, -15);
        $message = trim(($status->error ?? 'render failed').($tail === [] ? '' : "\n".implode("\n", $tail)));

        return mb_strimwidth($message, 0, AnimationPromptBuilder::MAX_ERROR_CHARS, '…');
    }

    /**
     * Calls the renderer again while it answers 503 `busy` (every slot taken), honouring `Retry-After`.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     *
     * @throws RendererException
     */
    private function withBusyRetry(Closure $call): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return $call();
            } catch (RendererException $exception) {
                if (! $exception->isBusy() || $try >= self::BUSY_RETRIES) {
                    throw $exception;
                }

                Sleep::for(max(1, min(60, $exception->retryAfterSeconds ?? 5)))->seconds();
            }
        }
    }

    /**
     * The text without the Anthropic key or the renderer token (for messages of unexpected errors).
     */
    private static function redact(string $text): string
    {
        foreach ([config('services.anthropic.key'), config('services.renderer.token')] as $secret) {
            if (is_string($secret) && trim($secret) !== '') {
                $text = str_replace(trim($secret), '[redacted]', $text);
            }
        }

        return $text;
    }

    /**
     * @return list<float>
     */
    private static function fractions(): array
    {
        $fractions = config('pipeline.animation.snapshot_fractions');
        $valid = is_array($fractions)
            ? array_values(array_filter($fractions, static fn (mixed $value): bool => (is_float($value) || is_int($value)) && $value >= 0 && $value < 1))
            : [];

        return $valid === [] ? [0.1, 0.5, 0.9] : array_map(floatval(...), $valid);
    }

    private static function renderWaitSeconds(): int
    {
        $seconds = config('pipeline.animation.render_wait_seconds');

        return is_int($seconds) && $seconds > 0 ? $seconds : 900;
    }

    private static function queueWaitSeconds(): int
    {
        $seconds = config('pipeline.animation.queue_wait_seconds');

        return is_int($seconds) && $seconds > 0 ? $seconds : 3600;
    }

    private static function pollSeconds(): int
    {
        $seconds = config('pipeline.animation.render_poll_seconds');

        return is_int($seconds) && $seconds > 0 ? $seconds : 3;
    }

    private static function timezone(): string
    {
        $timezone = config('app.display_timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'America/Sao_Paulo';
    }
}
