<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Mozex\Campaigns\Support\RecordTimestamps;
use Mozex\Campaigns\Tests\Fixtures\Member;

it('gives a record whose timestamps are on back as it is', function (): void {
    $member = Member::query()->create(['email' => 'jane@example.com']);

    expect(RecordTimestamps::cast($member))->toBe($member)
        ->and(RecordTimestamps::declared($member))->toBeTrue();
});

it('casts the timestamps on a copy while the record\'s own switch is off, leaving the app\'s instance alone', function (): void {
    $member = Member::query()->create(['email' => 'jane@example.com']);
    $member->timestamps = false;

    $cast = RecordTimestamps::cast($member);

    expect($cast)->not->toBe($member)
        ->and($cast->getAttribute('created_at'))->toBeInstanceOf(CarbonInterface::class)
        ->and($cast->getAttribute('updated_at'))->toBeInstanceOf(CarbonInterface::class)
        ->and($cast->getAttribute('banned_at'))->toBeNull()
        ->and(RecordTimestamps::cast($cast))->toBe($cast)
        ->and(RecordTimestamps::declared($member))->toBeTrue()
        ->and($member->getAttribute('created_at'))->toBeString()
        ->and($member->timestamps)->toBeFalse();
});

it('casts the timestamps while the class has them off for a callback', function (): void {
    Member::query()->create(['email' => 'jane@example.com']);

    $createdAt = Member::withoutTimestamps(fn (): mixed => RecordTimestamps::cast(Member::query()->sole())->getAttribute('created_at'));

    expect($createdAt)->toBeInstanceOf(CarbonInterface::class);
});

it('keeps a class without timestamps, and a cast a class gives its column, as the class declares them', function (): void {
    $untimed = new class extends Model
    {
        public $timestamps = false;
    };
    $untimed->setRawAttributes(['created_at' => '2026-06-01 12:00:00']);

    $ownCast = new class extends Model
    {
        public const UPDATED_AT = null;

        protected $casts = ['created_at' => 'immutable_datetime'];
    };
    $ownCast->setRawAttributes(['created_at' => '2026-06-01 12:00:00']);
    $ownCast->timestamps = false;

    expect(RecordTimestamps::cast($untimed))->toBe($untimed)
        ->and(RecordTimestamps::declared($untimed))->toBeFalse()
        ->and($untimed->getAttribute('created_at'))->toBe('2026-06-01 12:00:00')
        ->and(RecordTimestamps::cast($ownCast))->toBe($ownCast)
        ->and(RecordTimestamps::declared($ownCast))->toBeTrue()
        ->and($ownCast->getAttribute('created_at'))->toBeInstanceOf(CarbonImmutable::class);
});
