<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsBinary;
use Illuminate\Database\Eloquent\Casts\AsStringable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mozex\Campaigns\Support\MissingRecords;
use Mozex\Campaigns\Tests\Fixtures\Member;
use Ramsey\Uuid\Uuid;

it('names the keys no record has, reading past global scopes, a soft-deleted record gone only when asked', function (string $driver): void {
    useDatabase($driver);
    [$kept, $trashed, $gone] = collect(['kept', 'trashed', 'gone'])->map(fn (string $name): Member => Member::query()->create(['email' => "{$name}@example.com"]))->all();
    Member::withoutEvents(fn () => $trashed->delete());
    Member::query()->whereKey($gone->id)->toBase()->delete();
    Member::addGlobalScope('tenant', fn (Builder $query): Builder => $query->whereRaw('1 = 0'));

    try {
        $keys = [$kept->id, (string) $kept->id, $trashed->id, $gone->id, null];

        expect(MissingRecords::unreadable(new Member))->toBeNull()
            ->and(MissingRecords::unsettledSince(new Member))->toBeNull()
            ->and(MissingRecords::among(new Member, $keys))->toBe([$trashed->id, $gone->id])
            ->and(MissingRecords::among(new Member, $keys, trashedAreGone: false))->toBe([$gone->id])
            ->and(MissingRecords::among(new Member, []))->toBe([]);

        DB::table('members')->delete();

        expect(MissingRecords::unreadable(new Member))->toBe('The members table holds no records');
    } finally {
        Member::clearBootedModels();
    }
})->with('databases');

it('finds a UUID another database writes in capitals', function (): void {
    Schema::create('people', fn (Blueprint $table) => $table->string('id', 36)->collation('nocase')->primary());
    $person = new class extends Model
    {
        use HasUuids;

        protected $table = 'people';

        public $timestamps = false;
    };
    $uuid = (string) Str::uuid();
    $person->newQuery()->insert(['id' => strtoupper($uuid)]);
    $gone = (string) Str::uuid();

    expect(MissingRecords::among($person, [$uuid, $gone]))->toBe([$gone])
        ->and(MissingRecords::unreadable($person))->toBeNull();
});

it('asks nothing of a table whose keys are stored otherwise than the model shows them', function (string $cast, bool $readable): void {
    Schema::create('people', fn (Blueprint $table) => $table->binary('id')->primary());
    $person = new class extends Model
    {
        protected $table = 'people';

        protected $keyType = 'string';

        public static string $cast = '';

        public $incrementing = false;

        protected function casts(): array
        {
            return ['id' => self::$cast];
        }
    };
    $person::$cast = $cast;
    $person = new $person;
    // A fixed key: random bytes now and then decode as text, which the
    // binary cast refuses, failing the run by chance.
    DB::table('people')->insert(['id' => Uuid::fromString('3f2a9c1e-7b4d-4e8a-9c0f-2d6b8e1a5c37')->getBytes()]);

    expect(MissingRecords::unreadable($person))->toBe($readable ? null : "The people table's records can't be looked up by their key");
})->with([
    'shown as text' => [fn () => AsBinary::uuid(), false],
    'shown as no key at all' => [fn () => AsArrayObject::class, false],
    'an object that reads as the key' => [fn () => AsStringable::class, true],
]);
