<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * Status of an assembly (`GET /assemblies/{id}`, T14a/T14e). Once `done`: `output` (relative to the `local` disk),
 * `durationMs`, `sizeBytes`, the loudness measured on the delivered file (`integrated` LUFS, `true_peak` dBTP, `lra`
 * LU), the loudnorm normalisation type (`linear`/`dynamic`, when the service reports it), `warnings` (e.g. loudness
 * off target; the job is still done) and the video stream (`codec`, `profile`, `width`, `height`, `fps`, `gop`).
 */
final readonly class AssemblyStatus
{
    /**
     * @param  array{integrated: float|null, true_peak: float|null, lra: float|null}|null  $loudness
     * @param  list<string>  $warnings
     * @param  array<string, scalar|null>|null  $video
     * @param  list<string>  $logTail
     */
    public function __construct(
        public string $id,
        public string $status,
        public ?float $progress,
        public ?string $output,
        public ?int $durationMs,
        public ?int $sizeBytes,
        public ?array $loudness,
        public ?string $normalizationType,
        public array $warnings,
        public ?array $video,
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

        if (! is_array($data) || ! is_string($id)
            || ! in_array($status, [RenderStatus::QUEUED, RenderStatus::RUNNING, RenderStatus::DONE, RenderStatus::FAILED], true)) {
            throw RendererServerError::withoutStatus('invalid_response', 'assembly status without id or with an unknown status.');
        }

        $progress = $data['progress'] ?? null;
        $loudness = is_array($data['loudness'] ?? null) ? $data['loudness'] : null;
        $tail = $data['log_tail'] ?? [];
        $normalization = $data['normalization_type'] ?? ($loudness['normalization_type'] ?? null);

        return new self(
            id: $id,
            status: $status,
            progress: is_int($progress) || is_float($progress) ? (float) $progress : null,
            output: is_string($data['output'] ?? null) ? $data['output'] : null,
            durationMs: is_int($data['duration_ms'] ?? null) ? $data['duration_ms'] : null,
            sizeBytes: is_int($data['size_bytes'] ?? null) ? $data['size_bytes'] : null,
            loudness: $loudness === null ? null : [
                'integrated' => self::number($loudness['integrated'] ?? null),
                'true_peak' => self::number($loudness['true_peak'] ?? null),
                'lra' => self::number($loudness['lra'] ?? null),
            ],
            normalizationType: is_string($normalization) && $normalization !== '' ? $normalization : null,
            warnings: self::warnings($data['warnings'] ?? []),
            video: is_array($data['video'] ?? null) ? self::scalars($data['video']) : null,
            error: is_string($data['error'] ?? null) ? $data['error'] : null,
            logTail: is_array($tail) ? array_values(array_filter($tail, is_string(...))) : [],
            created: $created,
        );
    }

    public function isDone(): bool
    {
        return $this->status === RenderStatus::DONE;
    }

    public function isFailed(): bool
    {
        return $this->status === RenderStatus::FAILED;
    }

    public function isFinished(): bool
    {
        return $this->isDone() || $this->isFailed();
    }

    private static function number(mixed $value): ?float
    {
        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    /**
     * Warnings as text: strings as they are, objects as their `message` (or `code`).
     *
     * @return list<string>
     */
    private static function warnings(mixed $warnings): array
    {
        if (! is_array($warnings)) {
            return [];
        }

        $texts = [];
        foreach ($warnings as $warning) {
            $text = match (true) {
                is_string($warning) => $warning,
                is_array($warning) && is_string($warning['message'] ?? null) => $warning['message'],
                is_array($warning) && is_string($warning['code'] ?? null) => $warning['code'],
                default => null,
            };

            if ($text !== null && trim($text) !== '') {
                $texts[] = mb_strimwidth(trim($text), 0, 300, '…');
            }
        }

        return $texts;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, scalar|null>
     */
    private static function scalars(array $values): array
    {
        $kept = [];
        foreach ($values as $key => $value) {
            if (is_string($key) && (is_scalar($value) || $value === null)) {
                $kept[$key] = $value;
            }
        }

        return $kept;
    }
}
