<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * Status of a render job (`GET /renders/{id}`). `status` is one of the constants below. `output` is relative to
 * the `local` disk; `durationMs` is the MP4's duration (ffprobe) once done. `created` is true only for the answer
 * to a submit that queued a new job (HTTP 202); a submit of a known id (HTTP 200) and every status read give false.
 */
final readonly class RenderStatus
{
    public const string QUEUED = 'queued';

    public const string RUNNING = 'running';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    private const array STATUSES = [self::QUEUED, self::RUNNING, self::DONE, self::FAILED];

    /**
     * @param  list<string>  $logTail  last lines of the HyperFrames output (at most 50)
     */
    public function __construct(
        public string $id,
        public string $status,
        public ?float $progress,
        public ?string $output,
        public ?int $durationMs,
        public ?int $sizeBytes,
        public ?string $error,
        public array $logTail,
        public bool $created = false,
    ) {}

    /**
     * @throws RendererServerError when the answer has no id or an unknown status
     */
    public static function fromApi(mixed $data, bool $created = false): self
    {
        $id = is_array($data) ? ($data['id'] ?? null) : null;
        $status = is_array($data) ? ($data['status'] ?? null) : null;

        if (! is_array($data) || ! is_string($id) || ! in_array($status, self::STATUSES, true)) {
            throw RendererServerError::withoutStatus('invalid_response', 'render status without id or with an unknown status.');
        }

        $progress = $data['progress'] ?? null;
        $tail = $data['log_tail'] ?? [];

        return new self(
            id: $id,
            status: $status,
            progress: is_int($progress) || is_float($progress) ? (float) $progress : null,
            output: is_string($data['output'] ?? null) ? $data['output'] : null,
            durationMs: is_int($data['duration_ms'] ?? null) ? $data['duration_ms'] : null,
            sizeBytes: is_int($data['size_bytes'] ?? null) ? $data['size_bytes'] : null,
            error: is_string($data['error'] ?? null) ? $data['error'] : null,
            logTail: is_array($tail) ? array_values(array_filter($tail, is_string(...))) : [],
            created: $created,
        );
    }

    public function isDone(): bool
    {
        return $this->status === self::DONE;
    }

    public function isFailed(): bool
    {
        return $this->status === self::FAILED;
    }

    /**
     * Done or failed: polling can stop.
     */
    public function isFinished(): bool
    {
        return $this->isDone() || $this->isFailed();
    }
}
