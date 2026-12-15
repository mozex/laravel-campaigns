<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Mcp\Tools\PreviewContactsImportTool;
use Mozex\Campaigns\Mcp\Tools\RunContactsImportTool;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Models\ConsentRecord;
use Mozex\Campaigns\Models\Subscriber;

beforeEach(function (): void {
    Storage::fake('local');
});

it('previews an uploaded CSV, then imports it with the same numbers', function (string $driver): void {
    useDatabase($driver);
    CampaignList::factory()->create(['key' => 'events']);
    $rows = implode("\n", array_map(fn (int $number): string => "nobody-{$number}", range(1, 60)));
    // A row's meta.by never replaces who ran the import.
    // An address in angle brackets reads; an opt-out on an address that
    // can't is counted as lost.
    $upload = contactsUpload("email,name,opted_out,meta.by,first_mailed_at\nann@example.com,Ann,,someone else,2024-01-02\nbob@example.com,Bob,yes,someone else,\n<carl@example.com>,Carl,,,\nnot-an-address,,yes,,\n{$rows}\n");
    $arguments = ['upload_id' => $upload->uuid, 'source' => 'expo-2026', 'list' => 'events', 'basis' => 'soft_opt_in'];

    $preview = structuredContent(agent()->tool(PreviewContactsImportTool::class, $arguments)->assertOk());
    $saved = Subscriber::query()->count();
    $run = structuredContent(agent()->tool(RunContactsImportTool::class, $arguments)->assertOk());

    expect($saved)->toBe(0)
        ->and($preview)->toBe([...$run, 'dry_run' => true])
        ->and($run)
        ->rows->toBe(64)
        ->never_mailed->toBe(1)
        ->suppressions_lost->toBe(1)
        ->problems_total->toBe(61)
        ->and($run['problems'])->toHaveCount(50)
        ->and($run['problems'][0])->toBe('Row 4: it has no email address that can be mailed, so its opt-out or block was not recorded.')
        ->and(array_filter($run['counts']))->toBe(['created' => 3, 'joined' => 3, 'opted_out' => 1])
        ->and(Subscriber::findByEmail('carl@example.com'))->not->toBeNull()
        ->and(Subscriber::findByEmail('ann@example.com')->first_mailed_at?->toDateString())->toBe('2024-01-02')
        ->and(Subscriber::findByEmail('bob@example.com')->opted_out_at)->not->toBeNull()
        ->and(ConsentRecord::query()->first())
        ->source->toBe('expo-2026')
        ->basis->toBe(ConsentBasis::SoftOptIn)
        ->meta->toBe(['by' => 'laptop'])
        ->ip_address->toBeNull()
        ->user_agent->toBeNull();

    agent()->tool(RunContactsImportTool::class, $arguments)->assertHasErrors(['it was already used']);
})->with('databases');

it('previews and runs a CSV of opens and clicks with no list, proving the addresses that exist', function (): void {
    $this->freezeSecond();
    Subscriber::factory()->create(['email' => 'ann@example.com', 'last_opened_at' => now()->subMonth()]);
    $opened = now()->subMonth()->toIso8601String();
    $upload = contactsUpload("email,last_opened_at,last_clicked_at\nann@example.com,{$opened},\ncarol@example.com,,{$opened}\n");
    $arguments = ['upload_id' => $upload->uuid, 'source' => 'old-service'];

    $preview = structuredContent(agent()->tool(PreviewContactsImportTool::class, $arguments)->assertOk());
    $proofAfterPreview = Subscriber::findByEmail('ann@example.com')?->proven_by;
    $run = structuredContent(agent()->tool(RunContactsImportTool::class, $arguments)->assertOk());

    expect($preview)->toBe([...$run, 'dry_run' => true])
        ->and(array_filter($run['counts']))->toBe(['updated' => 1, 'not_found' => 1])
        ->and($proofAfterPreview)->toBeNull()
        ->and(Subscriber::findByEmail('ann@example.com'))
        ->proven_at->toIso8601String()->toBe($opened)
        ->proven_by->toBe('import_engaged')
        ->and(Subscriber::findByEmail('carol@example.com'))->toBeNull();
});

it('refuses a file it can\'t read, leaving the upload for a fixed one', function (): void {
    $upload = contactsUpload("email,segment\nann@example.com,vip\n");

    agent()->tool(RunContactsImportTool::class, ['upload_id' => $upload->uuid, 'source' => 'expo'])
        ->assertHasErrors(['Column 2 ("segment") isn\'t a contact field.']);
    agent()->tool(PreviewContactsImportTool::class, ['upload_id' => $upload->uuid, 'source' => str_repeat('s', 126)])
        ->assertHasErrors(['The consent source may be at most 125 characters long.']);

    expect($upload->fresh()->claimed_at)->toBeNull();
});
