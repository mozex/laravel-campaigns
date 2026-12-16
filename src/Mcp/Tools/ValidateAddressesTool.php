<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Mozex\Campaigns\Actions\ValidateAddressesAction;
use Mozex\Campaigns\Addresses\ValidationAnswer;
use Mozex\Campaigns\CampaignsException;
use Mozex\Campaigns\Enums\AddressValidation;
use Mozex\Campaigns\Enums\ValidationRunStatus;
use Mozex\Campaigns\Mcp\Principal;
use Mozex\Campaigns\Mcp\Schemas;
use Mozex\Campaigns\Mcp\Tools\Concerns\NamesPeople;
use Mozex\Campaigns\Models\ValidationRun;
use Mozex\Campaigns\Reports\ValidationRunSummary;
use Mozex\Campaigns\Support\Stubs;

#[Name('validate_addresses')]
#[Title('Validate addresses with a paid service')]
#[Description('Asks a paid validation service about the unknown and risky addresses on lists, in an audience or of a campaign, or among everyone, which costs money and sends it those addresses. A dry run (the default) answers how many it would ask about, only those an answer could change the verdict on and never one asked about before, with the estimated cost: tell the person both, then run it with dry_run false and people set to that number once they approve; it is refused when the number has changed. The app\'s scheduler asks, one address at a time, and last_run in a dry run shows how far it got. A good answer makes an address likely, a bad one risky: it never leaves anyone out of campaigns. Read get_list_health first, and have check_addresses, which is free, run before it.')]
#[IsOpenWorld]
#[IsDestructive(false)]
class ValidateAddressesTool extends CampaignsTool
{
    use NamesPeople;

    /**
     * Minutes after which a run nobody works on means the scheduler isn't.
     */
    protected const STUCK_MINUTES = 15;

    protected bool $requiresApproval = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            ...static::peopleInput($schema),
            'dry_run' => $schema->boolean()->default(true)->description('True (the default) only counts; false asks, and spends the money.'),
            'people' => $schema->integer()->description('With dry_run false: the number the dry run gave, as the person approved it.'),
            'cancel' => $schema->integer()->description('The id of a run to stop, given alone: it asks about nobody further, and keeps the answers it has.'),
        ];
    }

    protected function output(JsonSchema $schema): array
    {
        $answers = [];

        foreach ([...array_column(AddressValidation::cases(), 'value'), ValidationAnswer::NO_ANSWER] as $answer) {
            $answers[$answer] = $schema->integer()->required();
        }

        return [
            'dry_run' => $schema->boolean(),
            'people' => $schema->integer()->description('People it asks about.'),
            'by_verdict' => $schema->object([
                'unknown' => $schema->integer()->required(),
                'risky' => $schema->integer()->required(),
            ])->description('Those people by the verdict on their address. Someone risky for their domain, or for a bounce, isn\'t asked about: no answer would change it.'),
            'cost' => $schema->number()->nullable()->description('What asking about them costs, estimated from campaigns.addresses.validation.price_per_100 (US dollars as the package sets it). Null when the app set no price: say that it isn\'t known.'),
            'unchecked' => $schema->integer()->description('People whose address no check has read, who aren\'t asked about yet: check_addresses comes first.'),
            'answers' => $schema->object($answers)->description('The answers kept for the addresses of everyone named, whenever they came. catch_all: the server takes mail for any name, so nobody can tell; unknown: the service couldn\'t; no_answer: it was asked and never answered.'),
            'last_run' => Schemas::validationRun($schema)->nullable()->description('The latest run, whomever it was about; null when there was none.'),
            'run' => Schemas::validationRun($schema)->description('The run made, or cancelled.'),
            'notes' => $schema->array()->items($schema->string()),
        ];
    }

    public function perform(Request $request, ValidateAddressesAction $validate): ResponseFactory
    {
        $input = $request->validate([
            'dry_run' => ['nullable', 'boolean'],
            'people' => ['nullable', 'integer', 'min:1', 'required_if_declined:dry_run'],
            'cancel' => ['nullable', 'integer', 'min:1', 'prohibits:campaign,lists,audience,people'],
        ]);

        if (isset($input['cancel'])) {
            return $this->cancel($validate, (int) $input['cancel']);
        }

        $scope = static::people($request);

        if ($input['dry_run'] ?? true) {
            $preview = $validate->preview($scope);
            $last = ValidationRun::query()->orderByDesc('id')->first();

            return Response::structured([
                'dry_run' => true,
                ...$preview,
                'last_run' => $last === null ? null : ValidationRunSummary::of($last),
                'notes' => static::notes($last),
            ]);
        }

        $run = $validate->execute($scope, (int) $input['people'], Principal::current()?->name());

        return Response::structured([
            'dry_run' => false,
            'people' => $run->people,
            'cost' => $run->cost === null ? null : (float) $run->cost,
            'run' => ValidationRunSummary::of($run),
            'notes' => ['The app\'s scheduler starts asking within a minute. last_run in a dry run shows how far it got, and cancel with its id stops it.'],
        ]);
    }

    /**
     * @throws CampaignsException for an id no run has
     */
    protected function cancel(ValidateAddressesAction $validate, int $id): ResponseFactory
    {
        $run = Stubs::ran('1.2') ? ValidationRun::query()->find($id) : null;
        $cancelled = $validate->cancel($run ?? throw CampaignsException::unknownValidationRun());

        return Response::structured([
            'run' => ValidationRunSummary::of($run),
            'notes' => [$cancelled ? 'Cancelled. What it asked is paid for, and its answers are kept.' : 'It had ended already.'],
        ]);
    }

    /**
     * @return list<string>
     */
    protected static function notes(?ValidationRun $last): array
    {
        if ($last?->status() !== ValidationRunStatus::Asking) {
            return [];
        }

        return $last->updated_at->lt(now()->subMinutes(static::STUCK_MINUTES))
            ? ["Run {$last->id} has asked nothing for ".static::STUCK_MINUTES.' minutes: either a campaign is starting, or the app\'s scheduler isn\'t running, which the person must fix on the server.']
            : ["Run {$last->id} is still asking: another can start once it ends or is cancelled. people here includes whoever it hasn't reached yet."];
    }
}
