<?php

declare(strict_types=1);

namespace App\Domain\Animations;

use App\Models\Animation;
use RuntimeException;

/**
 * The animation cannot be deleted, have its file replaced or have its key or channel changed: a video that is not
 * published yet uses it ({@see AnimationReferences}).
 */
final class AnimationInUseException extends RuntimeException
{
    public const string DELETE = 'delete';

    public const string REPLACE = 'replace';

    public const string CHANGE = 'change';

    /**
     * @param  'delete'|'replace'|'change'  $action  what was refused
     */
    private function __construct(string $message, public readonly string $action)
    {
        parent::__construct($message);
    }

    /**
     * @param  list<string>  $titles  titles of the scripts of the videos that use it (the first ones)
     * @param  int  $more  how many more videos' scripts use it
     */
    public static function forDelete(Animation $animation, array $titles, int $more = 0): self
    {
        return self::build($animation, $titles, $more, self::DELETE, 'excluí-la');
    }

    /**
     * @param  list<string>  $titles
     */
    public static function forReplace(Animation $animation, array $titles, int $more = 0): self
    {
        return self::build($animation, $titles, $more, self::REPLACE, 'trocar o arquivo');
    }

    /**
     * @param  list<string>  $titles
     */
    public static function forChange(Animation $animation, array $titles, int $more = 0): self
    {
        return self::build($animation, $titles, $more, self::CHANGE, 'mudar a chave ou o canal');
    }

    /**
     * @param  list<string>  $titles
     * @param  'delete'|'replace'|'change'  $action
     */
    private static function build(Animation $animation, array $titles, int $more, string $action, string $what): self
    {
        $names = implode(', ', array_map(static fn (string $title): string => "«{$title}»", $titles));

        if ($more > 0) {
            $names .= " e mais {$more}";
        }

        return new self(sprintf(
            'A animação «%s» é usada por vídeos que ainda não foram publicados (%s): espere esses vídeos serem publicados antes de %s.',
            $animation->getOriginal('key'),
            $names,
            $what,
        ), $action);
    }
}
