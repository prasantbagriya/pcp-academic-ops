<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\TaskType;
use PHPUnit\Framework\TestCase;

final class DutyAndTaskNormalizationTest extends TestCase
{
    public function test_studio_recording_mislabeled_as_offline_normalizes_to_video_recording(): void
    {
        $type = TaskType::fromLegacy('Offline', 'RECORDING', 'STUDIO-4');

        $this->assertSame(TaskType::VIDEO_RECORDING, $type);
    }

    public function test_auxiliary_class_normalizes_to_offline_class(): void
    {
        $type = TaskType::fromLegacy('AUX', 'AUXILIARY CLASS', 'WT PiRC');

        $this->assertSame(TaskType::OFFLINE_CLASS, $type);
    }

    public function test_typo_variants_normalize_consistently(): void
    {
        $this->assertSame(TaskType::OFFLINE_CLASS, TaskType::fromLegacy('Ofline', 'N-Igniters', '101'));
        $this->assertSame(TaskType::TRANSIT, TaskType::fromLegacy('Transist to Prime', null, null));
        $this->assertSame(TaskType::LUNCH_BREAK, TaskType::fromLegacy('Lunch/Break', null, null));
        $this->assertSame(TaskType::DOUBT_CLEARING, TaskType::fromLegacy('DC', 'Offline Doubt Clearing', 'PB-5F'));
        $this->assertSame(TaskType::SELF_REPORTING, TaskType::fromLegacy('SR', 'Biometric Reporting', 'PaRC'));
    }

    public function test_overlap_priority_order_matches_policy(): void
    {
        $this->assertLessThan(TaskType::VIDEO_RECORDING->priorityRank(), TaskType::OFFLINE_CLASS->priorityRank());
        $this->assertLessThan(TaskType::DOUBT_CLEARING->priorityRank(), TaskType::VIDEO_RECORDING->priorityRank());
        $this->assertLessThan(TaskType::SMDP->priorityRank(), TaskType::DOUBT_CLEARING->priorityRank());
        $this->assertLessThan(TaskType::OTHER_DUTY->priorityRank(), TaskType::SMDP->priorityRank());
    }
}
