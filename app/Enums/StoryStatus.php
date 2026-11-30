<?php

namespace App\Enums;

enum StoryStatus: string
{
    case Draft = 'draft';
    case InReview = 'in_review';
    case ChangesRequested = 'changes_requested';
    case Approved = 'approved';
    case Published = 'published';
    case Archived = 'archived';
    case Killed = 'killed';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c) => $c->value, self::cases());
    }

    /**
     * @return list<string>
     */
    public static function clientVisible(): array
    {
        return [self::Published->value, self::Killed->value];
    }
}
