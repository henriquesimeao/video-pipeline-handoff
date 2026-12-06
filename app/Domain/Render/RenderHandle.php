<?php

declare(strict_types=1);

namespace App\Domain\Render;

/**
 * A submitted render job: its id (scene render or assembly) and the status the submit answered with.
 */
final readonly class RenderHandle
{
    public const string SCENE = 'scene';

    public const string ASSEMBLY = 'assembly';

    public function __construct(
        public string $id,
        public string $kind,
        public RenderStatus|AssemblyStatus|null $status = null,
    ) {}

    public static function scene(string $id, ?RenderStatus $status = null): self
    {
        return new self($id, self::SCENE, $status);
    }

    public static function assembly(string $id, ?AssemblyStatus $status = null): self
    {
        return new self($id, self::ASSEMBLY, $status);
    }
}
