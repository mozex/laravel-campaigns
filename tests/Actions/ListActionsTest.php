<?php

declare(strict_types=1);

use Mozex\Campaigns\Actions\ArchiveListAction;
use Mozex\Campaigns\Actions\CreateListAction;
use Mozex\Campaigns\Actions\UpdateListAction;
use Mozex\Campaigns\Campaigns;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\ConsentBasis;
use Mozex\Campaigns\Enums\ListKind;
use Mozex\Campaigns\Enums\SubscriptionStatus;
use Mozex\Campaigns\Models\CampaignList;
use Mozex\Campaigns\Reports\ListSummary;
use Mozex\Campaigns\Tests\Fixtures\MemberList;

describe('creating a list', function (): void {
    it('makes a static list, its people waiting to confirm when it is double opt-in', function (): void {
        $list = app(CreateListAction::class)->execute('events', '  Event contacts ', 'People met at events', doubleOptIn: true, basis: ConsentBasis::SoftOptIn);

        expect($list->fresh())
            ->key->toBe('events')
            ->name->toBe('Event contacts')
            ->description->toBe('People met at events')
            ->kind->toBe(ListKind::Static)
            ->double_opt_in->toBeTrue()
            ->default_status->toBe(SubscriptionStatus::Pending)
            ->default_basis->toBe(ConsentBasis::SoftOptIn)
            ->and(app(CreateListAction::class)->execute('readers', 'Readers')->default_status)->toBe(SubscriptionStatus::Subscribed);
    });

    it('refuses a key that is invalid, taken, or a dynamic list\'s', function (): void {
        config(['campaigns.list_sources' => ['members' => MemberList::class]]);
        CampaignList::factory()->create(['key' => 'readers']);

        expect(fn () => app(CreateListAction::class)->execute('Bad Key', 'Bad'))->toThrow(CampaignsException::class, 'can\'t be a key')
            ->and(fn () => app(CreateListAction::class)->execute('readers', 'Again'))->toThrow(CampaignsException::class, 'A list with the key "readers" already exists.')
            ->and(fn () => app(CreateListAction::class)->execute('members', 'Members'))->toThrow(CampaignsException::class, 'dynamic list in campaigns.list_sources')
            ->and(CampaignList::query()->count())->toBe(1);
    });
});

describe('changing a list', function (): void {
    it('renames and describes a static list, its key kept', function (): void {
        $list = CampaignList::factory()->create(['key' => 'readers', 'name' => 'Readers', 'description' => 'Old']);

        app(UpdateListAction::class)->execute($list, ['name' => ' Weekly readers ']);
        app(UpdateListAction::class)->execute($list, ['description' => null]);

        expect($list->fresh())->key->toBe('readers')->name->toBe('Weekly readers')->description->toBeNull()
            ->and(fn () => app(UpdateListAction::class)->execute($list, ['key' => 'other']))->toThrow(CampaignsException::class, 'can only be to name, description, is_default, not key')
            ->and(fn () => app(UpdateListAction::class)->execute($list, []))->toThrow(CampaignsException::class, 'can only be to name, description, is_default.');
    });

    it('archives a static list and restores it, once each', function (): void {
        $this->freezeSecond();
        $list = CampaignList::factory()->create();

        expect(app(ArchiveListAction::class)->execute($list))->toBeTrue()
            ->and($list->archived_at?->equalTo(now()))->toBeTrue()
            ->and($list->fresh()->archived_at?->equalTo(now()))->toBeTrue()
            ->and(app(ArchiveListAction::class)->execute($list))->toBeFalse()
            ->and(app(ArchiveListAction::class)->execute($list, archived: false))->toBeTrue()
            ->and($list->fresh()->archived_at)->toBeNull()
            ->and(app(ArchiveListAction::class)->execute($list, archived: false))->toBeFalse();
    });

    it('leaves a dynamic list\'s name and archiving to the app, its description and mark to the people', function (): void {
        $list = CampaignList::factory()->dynamic()->create(['key' => 'members', 'name' => 'Members']);

        expect(fn () => app(UpdateListAction::class)->execute($list, ['name' => 'Accounts', 'description' => 'Everyone']))->toThrow(CampaignsException::class, 'can\'t be renamed or archived here, only described and marked default or not')
            ->and(fn () => app(ArchiveListAction::class)->execute($list))->toThrow(CampaignsException::class, 'can\'t be renamed or archived')
            ->and($list->fresh())->name->toBe('Members')->description->toBeNull()->is_default->toBeFalse()->archived_at->toBeNull()
            ->and(app(UpdateListAction::class)->execute($list, ['description' => 'Every account; mail it only through a campaign.', 'is_default' => true]))
            ->description->toBe('Every account; mail it only through a campaign.')->is_default->toBeTrue();

        // The app's sync writes its name, never the description.
        app(Campaigns::class)->list('members');

        expect($list->fresh())->name->toBe('Members')->description->toBe('Every account; mail it only through a campaign.')->is_default->toBeTrue();
    });

    it('takes a description no longer than an agent is shown, and says so of an older one cut', function (): void {
        $static = app(CreateListAction::class)->execute('news', 'News', str_repeat('d', ListSummary::DESCRIPTION_LENGTH));

        expect(fn () => app(CreateListAction::class)->execute('more', 'More', str_repeat('d', ListSummary::DESCRIPTION_LENGTH + 1)))->toThrow(CampaignsException::class, 'may be at most '.ListSummary::DESCRIPTION_LENGTH.' characters long')
            ->and(fn () => app(UpdateListAction::class)->execute($static, ['description' => str_repeat('d', ListSummary::DESCRIPTION_LENGTH + 1)]))->toThrow(CampaignsException::class, 'may be at most')
            ->and(ListSummary::description($static))->toBe(str_repeat('d', ListSummary::DESCRIPTION_LENGTH));

        // Saved before the limit: shown cut, saying so.
        $static->forceFill(['description' => str_repeat('d', 5000)])->save();

        expect(ListSummary::description($static))->toBe(str_repeat('d', ListSummary::DESCRIPTION_LENGTH).'...'.ListSummary::CUT);
    });
});

describe('default lists', function (): void {
    it('makes a list default when it is created, or later, and takes the mark away', function (): void {
        $made = app(CreateListAction::class)->execute('news', 'News', isDefault: true);
        $list = CampaignList::factory()->create(['key' => 'readers', 'name' => 'Readers']);

        expect($made->is_default)->toBeTrue()
            ->and($made->fresh()->is_default)->toBeTrue()
            ->and(app(CreateListAction::class)->execute('events', 'Events')->is_default)->toBeFalse()
            ->and(app(UpdateListAction::class)->execute($list, ['name' => 'Weekly readers', 'is_default' => true]))->name->toBe('Weekly readers')->is_default->toBeTrue()
            ->and($list->fresh())->name->toBe('Weekly readers')->is_default->toBeTrue()
            ->and(app(UpdateListAction::class)->execute($list, ['is_default' => false])->is_default)->toBeFalse()
            ->and($list->fresh()->is_default)->toBeFalse()
            ->and(fn () => app(UpdateListAction::class)->execute($list, ['is_default' => 'yes']))->toThrow(CampaignsException::class, 'The is_default must be true or false.')
            ->and(CampaignList::defaultKeys())->toBe(['news']);
    });

    it('takes the mark away when a list is archived, never puts it back, and gives it to no archived list', function (): void {
        $list = CampaignList::factory()->asDefault()->create(['key' => 'readers', 'name' => 'Readers']);

        app(ArchiveListAction::class)->execute($list);
        $whileArchived = [$list->is_default, $list->fresh()->is_default];
        app(ArchiveListAction::class)->execute($list, archived: false);

        expect($whileArchived)->toBe([false, false])
            ->and($list->fresh()->is_default)->toBeFalse();

        app(ArchiveListAction::class)->execute($list);

        expect(fn () => app(UpdateListAction::class)->execute($list, ['name' => 'Old readers', 'is_default' => true]))->toThrow(CampaignsException::class, 'The list "readers" is archived, so it can\'t be a default list: restore it first.')
            ->and($list->fresh())->name->toBe('Readers')->is_default->toBeFalse()
            ->and(app(UpdateListAction::class)->execute($list, ['is_default' => false])->is_default)->toBeFalse();

        // A mark an archive raced past still reaches no campaign.
        CampaignList::query()->whereKey($list->id)->update(['is_default' => true]);

        expect(CampaignList::defaultKeys())->toBe([]);
    });
});
