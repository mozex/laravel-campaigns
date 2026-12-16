<?php

declare(strict_types=1);

namespace Mozex\Campaigns;

use Mozex\Campaigns\Addresses\Dns\Resolver;
use Mozex\Campaigns\Contracts\AddressCheck;
use Mozex\Campaigns\Contracts\AddressValidator;
use Mozex\Campaigns\Contracts\CampaignDriver;
use Mozex\Campaigns\Contracts\ListSource;
use Mozex\Campaigns\Enums\BlockReason;
use Mozex\Campaigns\Enums\UploadPurpose;
use Mozex\Campaigns\Imports\ImportedContact;
use Mozex\Campaigns\Templates\StarterTemplates;
use RuntimeException;
use Throwable;

class CampaignsException extends RuntimeException
{
    public static function invalidEmail(): self
    {
        return new self('That is not an email address that can be mailed. Addresses are trimmed, lower-cased and at most 254 characters long.');
    }

    public static function addressTaken(): self
    {
        return new self('That address already belongs to another record, so it can\'t be linked to this one.');
    }

    public static function subscriberGone(): self
    {
        return new self('The subscriber was deleted before its address could change.');
    }

    public static function subscriberDeleted(): self
    {
        return new self('The subscriber was deleted before the change could be made.');
    }

    public static function declinedSubscribe(): self
    {
        return new self('A context whose accepted is false records a refusal: call DeclineAction, not SubscribeAction.');
    }

    public static function refusedSourceFields(string $class, string $reason): self
    {
        return new self("The list source {$class} gave custom fields that were left out of its subscribers: {$reason}");
    }

    public static function invalidListSourceKey(string $key): self
    {
        return new self('The list source "'.mb_strimwidth($key, 0, 40, '...').'" in campaigns.list_sources needs a key of lower-case letters, digits, dots, dashes and underscores, starting with a letter or digit, at most 125 characters: campaigns name their lists by it.');
    }

    public static function unknownList(string $key): self
    {
        return new self("No list source is configured for the list \"{$key}\". Add it to campaigns.list_sources.");
    }

    public static function invalidListSource(string $key, string $class): self
    {
        return new self("The list source for \"{$key}\" ({$class}) must implement ".ListSource::class.'.');
    }

    public static function accountsUnknown(string $guard): self
    {
        return new self("The accounts list reads the user model of the guard \"{$guard}\" (campaigns.accounts.guard, else the app's default guard), whose provider must be Eloquent with a model: set campaigns.accounts.guard (CAMPAIGNS_ACCOUNTS_GUARD) to a guard whose provider is, or write a list source of your own.");
    }

    public static function dynamicList(string $key): self
    {
        return new self("The list \"{$key}\" follows the app's records, so nobody is added to it or taken off it by hand. Opt the person out, or change the record.");
    }

    public static function notDynamic(string $key): self
    {
        return new self("A static list already uses the key \"{$key}\". Give the list source in campaigns.list_sources another key.");
    }

    public static function unknownField(string $class, string $field): self
    {
        return new self("{$class}::fields() returned \"{$field}\", which a subscriber doesn't have. Use email, name, first_name, locale, timezone, country or custom_fields.");
    }

    public static function valueTooLong(string $name, int $max): self
    {
        return new self("The consent {$name} may be at most {$max} characters long.");
    }

    public static function unknownImportField(string $field): self
    {
        return new self("A contact has no field \"{$field}\". Use ".implode(', ', ImportedContact::FIELDS).'.');
    }

    public static function invalidImportValue(string $field, string $reason): self
    {
        return new self("The contact's {$field} can't be imported: {$reason}.");
    }

    /**
     * @param  'audiences'|'resources'  $kind
     */
    public static function notConfigured(string $kind, string $key): self
    {
        return new self("Nothing is configured as \"{$key}\" in campaigns.{$kind}.");
    }

    /**
     * @param  'audiences'|'resources'  $kind
     * @param  class-string  $contract
     */
    public static function invalidExtension(string $kind, string $key, string $class, string $contract): self
    {
        return new self("campaigns.{$kind}.{$key} ({$class}) must implement {$contract}.");
    }

    /**
     * @param  list<string>  $known
     */
    public static function unknownDriver(string $name, array $known): self
    {
        return new self('No campaigns driver is called "'.mb_strimwidth($name, 0, 60, '...').'" (campaigns.driver, CAMPAIGNS_DRIVER): use one of '.implode(', ', $known).', or register one with Campaigns::extend().');
    }

    public static function invalidDriver(string $name, string $type): self
    {
        return new self("The campaigns driver \"{$name}\" was built as {$type}, which doesn't implement ".CampaignDriver::class.'.');
    }

    public static function reservedDriverName(string $name): self
    {
        return new self("\"{$name}\" is the name the package records its own opens and clicks under, so no driver may take it.");
    }

    public static function invalidDriverName(string $name, string $pattern): self
    {
        return new self('"'.mb_strimwidth($name, 0, 60, '...')."\" can't name a campaigns driver: a name is lower-case letters, digits, - and _, starting with a letter, at most 50 characters ({$pattern}), since it is a path segment of the driver's webhook address.");
    }

    /**
     * The active driver can't do what was asked, and why.
     */
    public static function driverLacks(string $name, string $what): self
    {
        return new self("The campaigns driver \"{$name}\" {$what}.");
    }

    /**
     * The service behind a driver couldn't be read. The message never holds
     * the request's address or the service's answer, which can name a
     * recipient.
     */
    public static function providerUnreadable(string $what): self
    {
        return new self($what);
    }

    public static function recipientForgotten(): self
    {
        return new self('The person this email is for was forgotten, so it can no longer be sent or shown.');
    }

    public static function testSendingDisabled(): self
    {
        return new self('Sending is switched off in this app (campaigns.enabled, CAMPAIGNS_ENABLED), so no test email can go out.');
    }

    /**
     * @param  list<string>  $held
     */
    public static function localeNotHeld(string $locale, array $held): self
    {
        return new self('The email has no "'.mb_strimwidth($locale, 0, 40, '...').'" version; it holds '.implode(', ', $held).'.');
    }

    public static function testAddressesNotConfigured(): self
    {
        return new self('No test addresses are configured (campaigns.test_addresses, CAMPAIGNS_TEST_ADDRESSES) or added, so no test email can go out.');
    }

    public static function blockedTestAddress(BlockReason $reason): self
    {
        return new self("That address is blocked ({$reason->value}), so it can't be a test address: mail to it would bounce or reach someone who reported it as spam. Unblock it first if the block was a mistake.");
    }

    public static function testAddressNotPlain(): self
    {
        return new self('A test address can\'t hold a quote, a backslash or a control character.');
    }

    public static function tooManyTestAddresses(int $max): self
    {
        return new self("{$max} test addresses are already added, the most there may be: remove one before adding another.");
    }

    /**
     * Counts the refused addresses rather than naming them: one may be a
     * subscriber's, and the message may reach an error report.
     */
    public static function notTestAddresses(int $refused): self
    {
        return new self("Test emails go only to the app's test addresses (campaigns.test_addresses and those added), and {$refused} of the addresses given ".($refused === 1 ? 'is' : 'are').' not among them.');
    }

    public static function tooManyTestSends(int $max): self
    {
        return new self("At most {$max} test emails go out at once: pick fewer addresses or languages.");
    }

    /**
     * @param  list<string>  $keys
     */
    public static function unknownLists(array $keys): self
    {
        return new self('No list has the key '.implode(', ', array_map(fn (string $key): string => '"'.mb_strimwidth($key, 0, 130, '...').'"', $keys)).'.');
    }

    /**
     * @param  list<string>  $keys
     */
    public static function unknownCampaigns(array $keys): self
    {
        return new self('No campaign has the key '.implode(', ', array_map(fn (string $key): string => '"'.mb_strimwidth($key, 0, 130, '...').'"', $keys)).'.');
    }

    public static function tooManyFieldValues(string $field, int $limit): self
    {
        return new self("The custom field \"{$field}\" holds more than {$limit} different values among the campaign's people, so it names people rather than groups: break the campaign down by another.");
    }

    public static function invalidSetting(string $setting, string $reason): self
    {
        return new self("The campaign's {$setting} can't be used: {$reason}.");
    }

    public static function invalidPace(string $setting, string $reason): self
    {
        return new self("The pace's {$setting} can't be used: {$reason}.");
    }

    /**
     * @param  list<string>  $keys
     */
    public static function unknownSetting(string $key, array $keys): self
    {
        return new self('There is no setting "'.mb_strimwidth($key, 0, 64, '...').'" that can be changed here; the settings are '.implode(', ', $keys).'. Everything else stays in the app\'s config.');
    }

    public static function invalidStoredSetting(string $key, string $reason): self
    {
        return new self("The setting {$key} can't be used: {$reason}.");
    }

    public static function settingsChangedMeanwhile(): self
    {
        return new self('A setting changed while this change was being made, so nothing was changed. Read them again with get_settings and ask the person again.');
    }

    /**
     * @param  list<string>  $wrong
     */
    public static function settingsNotAsRead(array $wrong): self
    {
        return new self('Nothing was changed: the settings don\'t hold what the change was written against. Now '.implode('; ', $wrong).'. Show the person these values and ask again.');
    }

    public static function houseRulesChangedMeanwhile(int $version): self
    {
        return new self("The house rules are at version {$version}, not the one this text was written from, so nothing was changed. Read them again (get_overview's house_rules), write from them and ask the person again.");
    }

    public static function houseRulesTooLong(int $length, int $room, int $limit): self
    {
        return new self("The house rules are {$length} characters long, and the server's instructions, the package's, the app's own (campaigns.mcp.instructions) and the house rules together, must stay within the {$limit} a client keeps: they can be at most {$room} characters now. Shorten them, and move what is long into a list's description or a resource.");
    }

    public static function invalidHouseRules(string $reason): self
    {
        return new self("The house rules can't be used: {$reason}.");
    }

    public static function audienceOutOfReach(string $key): self
    {
        return new self("The named audience \"{$key}\" reads a model the package's own database can't (on another server, or in another database or schema), and a campaign's audience is one query there: keep what it picks people by in custom fields, which the filters read.");
    }

    public static function invalidAudience(string $part, string $reason): self
    {
        return new self("The audience's {$part} can't be used: {$reason}.");
    }

    public static function notOnSendingDomain(string $domain): self
    {
        return new self("A campaign's From address must be on the sending domain, {$domain}.");
    }

    public static function sendingDisabled(): self
    {
        return new self('Sending is switched off in this app (campaigns.enabled, CAMPAIGNS_ENABLED), so no campaign can start, resume or speed up.');
    }

    public static function campaignCannot(string $action, string $status): self
    {
        return new self("A {$status} campaign can't be {$action}.");
    }

    public static function forecastStarted(): self
    {
        return new self('The campaign has started, so what is known of its recipients holds its own results already. get_campaign_report shows the hard bounces expected beside those that came.');
    }

    public static function reportStillMoving(string $status): self
    {
        return new self("A {$status} campaign's report can't be frozen: only a completed or cancelled campaign's numbers settle.");
    }

    public static function noTargetLists(): self
    {
        return new self('The campaign has no target lists: set the lists it goes to first.');
    }

    public static function invalidRecipientCount(): self
    {
        return new self('Give the number of recipients the audience preview showed (at least 1), so a start never reaches people nobody counted.');
    }

    public static function recipientCountChanged(int $expected, int $actual): self
    {
        return new self("The audience now holds {$actual} recipients, not the {$expected} confirmed for the start. Preview it again, and start with the new number if it is still right.");
    }

    /**
     * A database error met while freezing, without the original, whose
     * message lists the SQL with its values: recipients' addresses.
     */
    public static function freezeFailed(string|int $sqlState): self
    {
        return new self("The database refused part of the campaign's freeze (SQLSTATE {$sqlState}). Start it again.");
    }

    /**
     * A database error without the original, whose message holds the SQL
     * with its values (Support\DatabaseErrors).
     */
    public static function databaseFailed(string $doing, string $sqlState): DatabaseFailedException
    {
        return new DatabaseFailedException("The database refused {$doing} (SQLSTATE {$sqlState}).");
    }

    /**
     * A database error met while syncing a record onto its list, without
     * the original, whose message holds the SQL with the person's address.
     */
    public static function syncFailed(string|int $sqlState): self
    {
        return new self("A record couldn't be synced onto its campaign list (SQLSTATE {$sqlState}); campaigns:sync-list repairs it.");
    }

    public static function scheduleTooFar(): self
    {
        return new self('A campaign can be scheduled at most a year ahead.');
    }

    public static function paceFaster(): self
    {
        return new self('That pace sends faster than the current one (a higher number, a lifted cap, or wider or moved sending hours), so it is a speed-up, not a slow-down.');
    }

    public static function invalidFilter(string $filter, string $reason): self
    {
        return new self('The filter "'.mb_strimwidth($filter, 0, 40, '...')."\" can't be used: {$reason}.");
    }

    /**
     * @param  list<string>  $problems
     */
    public static function invalidContent(array $problems): self
    {
        return new self("The email can't be saved:\n- ".implode("\n- ", $problems));
    }

    public static function invalidKey(string $key): self
    {
        return new self('"'.mb_strimwidth($key, 0, 40, '...').'" can\'t be a key: use lower-case letters, digits, dots, dashes and underscores, starting with a letter or digit, at most 125 characters.');
    }

    public static function keyTaken(string $kind, string $key): self
    {
        return new self("A {$kind} with the key \"{$key}\" already exists.");
    }

    public static function instructionsTooLong(int $length, int $limit): self
    {
        return new self("The MCP server's instructions, the package's and campaigns.mcp.instructions together, are {$length} characters long, over the {$limit} a client keeps. Shorten campaigns.mcp.instructions, and move the rest into a resource in campaigns.resources.");
    }

    public static function tokenNameTaken(string $name): self
    {
        return new self("A token named \"{$name}\" already exists. Revoke it first, or choose another name.");
    }

    public static function reservedKey(string $key): self
    {
        return new self("\"{$key}\" is the key of one of the package's starter templates. Choose another.");
    }

    public static function reservedCampaignKey(string $key): self
    {
        return new self("\"{$key}\" is the tag every test email carries, so no campaign can use it as its key. Choose another.");
    }

    public static function unknownTemplate(string $key): self
    {
        // Starters' keys are reserved, so no template can hold one.
        if (StarterTemplates::has($key)) {
            return new self("\"{$key}\" is a starter template, which is read-only: copy it with create_template's from (create_campaign's template takes it too), then use the copy's key.");
        }

        return new self('There is no template with the key "'.mb_strimwidth($key, 0, 130, '...').'".');
    }

    public static function scheduleInPast(int $minutes): self
    {
        return new self("That start time is more than {$minutes} minutes in the past. Leave the time out to start now, or give the time it should start.");
    }

    public static function resourcePageTooLong(string $key): self
    {
        return new self("A page of the {$key} resource is too long to return; the app's resource should give fewer items a page.");
    }

    public static function invalidValue(string $field, string $reason): self
    {
        return new self("The {$field} {$reason}.");
    }

    public static function campaignNotDraft(string $status): self
    {
        return new self("The campaign is {$status}, and only a draft's email can change. Duplicate it to make a new draft.");
    }

    public static function noRevision(): self
    {
        return new self('It has no email yet.');
    }

    public static function missingAppKey(): self
    {
        return new self('The app has no key (app.key, APP_KEY), which previews make their links\' tokens with.');
    }

    public static function noSendingDomain(): self
    {
        return new self('No sending domain is configured: set campaigns.mail.domain (CAMPAIGNS_DOMAIN), or a sender address in campaigns.mail.from.address or the campaigns mailer.');
    }

    /**
     * An address the server won't fetch from (not on the web, or leading
     * into a private network) or couldn't.
     */
    public static function cannotFetch(string $url, string $reason): self
    {
        return new self('"'.mb_strimwidth($url, 0, 200, '...')."\" {$reason}.");
    }

    public static function invalidImage(string $name, string $reason): self
    {
        return new self('The image "'.mb_strimwidth($name, 0, 120, '...')."\" {$reason}.");
    }

    public static function assetDiskNotHttps(string $disk): self
    {
        return new self("The asset disk \"{$disk}\" doesn't give https addresses, which emails need: set its url to an https address (campaigns.assets.disk names it).");
    }

    public static function assetNotStored(string $name): self
    {
        return new self('The image "'.mb_strimwidth($name, 0, 120, '...').'" could not be stored on the asset disk.');
    }

    // An upload refusal's code is the HTTP status the upload endpoint
    // answers with.

    public static function uploadNotFound(): self
    {
        return new self('There is no upload with that id.', 404);
    }

    public static function uploadExpired(): self
    {
        return new self('The upload link has expired. Ask for a new one.', 410);
    }

    public static function uploadUnavailable(string $reason): self
    {
        return new self("The upload can't be used: {$reason}. Ask for a new link.", 409);
    }

    public static function uploadTooLarge(int $max): self
    {
        return new self('The file is over the upload limit of '.round($max / 1024 / 1024, 1).' MB.', 413);
    }

    public static function uploadEmpty(): self
    {
        return new self('The file is empty.', 400);
    }

    public static function uploadNotStored(): self
    {
        return new self('The file could not be stored. Try again.', 500);
    }

    public static function uploadWrongPurpose(UploadPurpose $expected, UploadPurpose $actual): self
    {
        return new self("That upload is for {$actual->label()}, not {$expected->label()}.", 422);
    }

    /**
     * @param  list<string>  $problems
     */
    public static function invalidUpload(array $problems): self
    {
        return new self("The upload can't be used:\n- ".implode("\n- ", $problems), 422);
    }

    // A signed link's refusal, likewise answered with its code.

    public static function linkInvalid(): self
    {
        return new self('This link isn\'t valid. Ask for a new one.', 403);
    }

    public static function linkExpired(): self
    {
        return new self('This link has expired. Ask for a new one.', 410);
    }

    public static function linkThrottled(int $seconds): self
    {
        return new self("Too many requests to this link. Try again in {$seconds} seconds.", 429);
    }

    public static function downloadNotFound(): self
    {
        return new self('There is no such email to download.', 404);
    }

    public static function downloadNotBuilt(): self
    {
        return new self('The download could not be built. Try again.', 500);
    }

    public static function invalidLocale(string $locale): self
    {
        return new self('"'.mb_strimwidth($locale, 0, 40, '...').'" is not a locale (en, pt_BR, zh-Hant).');
    }

    public static function unknownSubscriber(): self
    {
        return new self('No subscriber has that address.');
    }

    public static function listArchived(string $key): self
    {
        return new self("The list \"{$key}\" is archived. Restore it first.");
    }

    public static function dynamicListFixed(string $key): self
    {
        return new self("The list \"{$key}\" follows the app's records and config (campaigns.list_sources), so it can't be renamed or archived here, only described and marked default or not.");
    }

    public static function archivedListDefault(string $key): self
    {
        return new self("The list \"{$key}\" is archived, so it can't be a default list: restore it first.");
    }

    public static function listSourceKey(string $key): self
    {
        return new self("\"{$key}\" is the key of a dynamic list in campaigns.list_sources. Choose another.");
    }

    public static function tooManyContacts(int $max): self
    {
        return new self("At most {$max} contacts at a time. Send the rest in another call, or as a CSV through an import.");
    }

    public static function tooManyAddresses(int $max): self
    {
        return new self("At most {$max} addresses at a time. Send the rest in another call.");
    }

    /**
     * @param  list<string>  $problems
     */
    public static function invalidCsv(array $problems): self
    {
        return new self("The CSV can't be imported:\n- ".implode("\n- ", $problems));
    }

    public static function invalidAddressCheck(string $name): self
    {
        return new self('The address check "'.mb_strimwidth($name, 0, 40, '...').'" in campaigns.addresses.checks must be a class implementing '.AddressCheck::class.', or null to drop it.');
    }

    /**
     * Names the two classes only: the check's own message may quote the
     * address it was reading.
     */
    public static function addressCheckFailed(string $check, Throwable $exception): self
    {
        return new self("The address check {$check} threw ".$exception::class.', so it counted against nobody: each address it failed on was read by the other checks alone.');
    }

    public static function domainListUnreadable(string $list): self
    {
        return new self("The package's list of domains \"{$list}\" can't be read from its resources folder: install the package again.");
    }

    public static function throwawayListRefused(string $reason): self
    {
        return new self("The fetched list of throwaway domains was not used: {$reason}. The copy in use stays.");
    }

    public static function addressChecksNotMigrated(): self
    {
        return new self('The address checks need the 1.1 migration. Run php artisan campaigns:install, then php artisan migrate.');
    }

    public static function addressCheckWaiting(string $status, string $since): self
    {
        return new self("An address check is already {$status} (since {$since}). get_list_health's last_request shows when it ends.");
    }

    public static function blockNeedsMigration(): self
    {
        return new self('Blocking by filter needs the 1.1 migration. Run php artisan campaigns:install, then php artisan migrate.');
    }

    public static function blockNarrowsNothing(): self
    {
        return new self('Blocking by filter takes lists, a saved audience or filters that narrow who is blocked; it never blocks everyone.');
    }

    public static function nothingHeld(string $group): self
    {
        return new self('The campaign holds nothing of the group "'.mb_strimwidth($group, 0, 80, '...').'"; get_campaign_status lists the groups it holds (held_groups).');
    }

    public static function nobodyToBlock(): self
    {
        return new self('Nobody it names is left to block: everyone there is blocked already.');
    }

    public static function blockCountChanged(int $expected, int $actual): self
    {
        return new self("It now names {$actual} people not blocked yet, not the {$expected} approved. Run it again as a dry run, and block with the new number if it is still right.");
    }

    public static function blockStarting(): self
    {
        return new self('Another block by filter is starting. Ask again in a minute.');
    }

    public static function unknownBlockBatch(): self
    {
        return new self('No block by filter has that batch id.');
    }

    /**
     * @param  list<string>  $known
     */
    public static function unknownValidator(string $name, array $known): self
    {
        return new self('campaigns.addresses.validation.driver (CAMPAIGNS_VALIDATION_DRIVER) names "'.mb_strimwidth($name, 0, 80, '...').'": it is "'.implode('", "', $known).'", or a class implementing '.AddressValidator::class.'.');
    }

    public static function validatorFailed(Throwable $exception): self
    {
        return new self('The validation service campaigns.addresses.validation.driver names failed before it could be asked ('.class_basename($exception).').');
    }

    public static function validationOff(): self
    {
        return new self('No validation service is set (campaigns.addresses.validation.driver, CAMPAIGNS_VALIDATION_DRIVER), so nobody can be asked about an address.');
    }

    public static function validationNotSetUp(string $missing): self
    {
        return new self("The validation service can't be asked until {$missing}.");
    }

    public static function validationNeedsMigration(): self
    {
        return new self('Asking a validation service needs the 1.2 migration. Run php artisan campaigns:install, then php artisan migrate.');
    }

    public static function validationRunning(int $run, int $asked, int $people): self
    {
        return new self("Run {$run} is still asking: {$asked} of its {$people} people so far. Wait for it to end, or cancel it, then run a dry run again.");
    }

    public static function nobodyToValidate(): self
    {
        return new self('There is nobody to ask about: no unknown or risky address here that was never asked about and that an answer could change the verdict on. People no check has read come after it.');
    }

    public static function validationCountChanged(int $expected, int $actual): self
    {
        return new self("It is now about {$actual} people, not the {$expected} approved. Run it again as a dry run, and ask with the new number if its cost is still right.");
    }

    public static function unknownValidationRun(): self
    {
        return new self('No validation run has that id.');
    }

    public static function validationStopped(string $error): self
    {
        return new self("A paid validation of addresses stopped before it had asked about everyone approved. {$error}");
    }

    public static function unknownResolver(string $name): self
    {
        return new self('campaigns.addresses.resolver (CAMPAIGNS_ADDRESSES_RESOLVER) names "'.mb_strimwidth($name, 0, 40, '...').'": it is "system" or "https". To look domains up another way, bind '.Resolver::class.' in a service provider.');
    }
}
