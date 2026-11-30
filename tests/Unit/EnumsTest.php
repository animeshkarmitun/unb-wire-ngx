<?php

namespace Tests\Unit;

use App\Enums\DeliveryStatus;
use App\Enums\MediaKind;
use App\Enums\StoryStatus;
use PHPUnit\Framework\TestCase;

class EnumsTest extends TestCase
{
    public function test_backed_enums_match_database_check_constraints(): void
    {
        $this->assertSame(
            ['draft', 'in_review', 'changes_requested', 'approved', 'published', 'archived', 'killed'],
            StoryStatus::values()
        );
        $this->assertSame(['published', 'killed'], StoryStatus::clientVisible());
        $this->assertSame(['photo', 'video'], MediaKind::values());
        $this->assertSame(['queued', 'sent', 'delivered', 'failed', 'skipped_entitlement'], DeliveryStatus::values());
    }
}
