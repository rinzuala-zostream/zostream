<?php

namespace Tests\Unit;

use App\Models\New\Subscription;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SubscriptionDurationTest extends TestCase
{
    public static function dates(): array
    {
        return [
            ['2026-01-31 15:12:34',30,'2026-03-02 15:12:34'],
            ['2028-02-01 12:00:00',30,'2028-03-02 12:00:00'],
            ['2027-03-01 12:00:00',365,'2028-02-29 12:00:00'],
            ['2028-02-29 12:00:00',365,'2029-02-28 12:00:00'],
            ['2026-12-31 23:30:00',7,'2027-01-07 23:30:00'],
        ];
    }

    #[DataProvider('dates')]
    public function test_days_and_original_timestamp_are_preserved(string $at,int $days,string $end): void
    {
        $start=Carbon::parse($at,'Asia/Kolkata');
        $this->assertSame($end,Subscription::endAtForDuration($start,$days)->toDateTimeString());
        $this->assertSame($at,$start->toDateTimeString());
        $this->assertSame($end,Subscription::renewEndAt($start->copy()->subSecond(),$start,$days)->toDateTimeString());
    }

    public function test_invalid_duration_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Subscription::endAtForDuration(Carbon::now(),0);
    }
}
