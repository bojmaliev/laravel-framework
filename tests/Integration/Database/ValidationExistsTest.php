<?php

namespace Illuminate\Tests\Integration\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\DatabasePresenceVerifier;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class ValidationExistsTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('uuid');
            $table->string('first_name');
        });

        DB::table('users')->insert(['uuid' => 'a', 'first_name' => 'John']);
        DB::table('users')->insert(['uuid' => 'b', 'first_name' => 'Jim']);
    }

    public function testExistsChecksWildcardValuesTogether(): void
    {
        $names = [...array_map(fn ($i): string => "Missing {$i}", range(1, 148)), 'John', 'Jim'];

        $validator = $this->getValidator(['names' => $names], ['names.*' => 'required|string|exists:users,first_name']);

        $this->assertCount(2, $this->queriesDuring(fn () => $this->assertFalse($validator->passes())));
        $this->assertCount(148, $validator->errors()->keys());
        $this->assertFalse($validator->errors()->hasAny('names.148', 'names.149'));

        DB::table('users')->insert(['uuid' => 'c', 'first_name' => 'Missing 1']);

        $this->assertFalse($validator->passes());
        $this->assertCount(147, $validator->errors()->keys());
    }

    public function testExistsLeavesValueComparisonToTheDatabaseWhenCheckingWildcardValuesTogether(): void
    {
        $names = ['John', 'JOHN', 'john', 'Jöhn', 'John ', 'Jim', 'Taylor', 'John'];

        $expected = array_map(
            fn ($name): bool => $this->getValidator(['name' => $name], ['name' => 'exists:users,first_name'])->passes(), $names
        );

        $validator = $this->getValidator(['names' => $names], ['names.*' => 'exists:users,first_name']);

        $this->assertCount(1, $this->queriesDuring(fn () => $validator->passes()));
        $this->assertSame($expected, array_map(
            fn ($key): bool => ! $validator->errors()->has("names.{$key}"), array_keys($names)
        ));
    }

    public function testExistsAppliesExtraConditionsWhenCheckingWildcardValuesTogether(): void
    {
        $validator = $this->getValidator(
            ['users' => [['name' => 'John'], ['name' => 'Jim']]],
            ['users.*.name' => Rule::exists('users', 'first_name')->whereNot('first_name', 'Jim')]
        );

        $this->assertCount(1, $this->queriesDuring(fn () => $validator->passes()));
        $this->assertSame(['users.1.name'], $validator->errors()->keys());

        $validator = $this->getValidator(
            ['names' => ['John', 'Jim']], ['names.*' => 'exists:users,first_name,first_name,!Jim']
        );

        $this->assertCount(1, $this->queriesDuring(fn () => $validator->passes()));
        $this->assertSame(['names.1'], $validator->errors()->keys());
    }

    public function testExistsDoesNotQueryWildcardValuesThatFailPreviousRules(): void
    {
        $validator = $this->getValidator(
            ['ids' => [1, '2', 'abc', null, '', 3]], ['ids.*' => 'nullable|integer|exists:users,id']
        );

        $queries = $this->queriesDuring(fn () => $validator->passes());

        $this->assertCount(1, $queries);
        $this->assertSame(['1', '2', '3'], $queries[0]['bindings']);
        $this->assertSame(['ids.2', 'ids.5'], $validator->errors()->keys());
    }

    public function testExistsChecksWildcardValuesSeparatelyWhenTheyCanNotBeCheckedTogether(): void
    {
        $data = ['names' => ['John', 'Taylor']];

        $rules = [
            [fn () => null, 'exists:users,first_name'],
            ['required_with:foo', 'exists:users,first_name'],
            [Rule::exists('users', 'first_name')->where(fn ($query) => $query->whereNotNull('uuid'))],
        ];

        foreach ($rules as $rule) {
            $validator = $this->getValidator($data, ['names.*' => $rule]);

            $this->assertCount(2, $this->queriesDuring(fn () => $validator->passes()));
            $this->assertSame(['names.1'], $validator->errors()->keys());
        }

        $validator = $this->getValidator(['names' => ['Taylor', 'John']], ['names.*' => 'exists:users,first_name']);

        $this->assertCount(1, $this->queriesDuring(fn () => $validator->stopOnFirstFailure()->passes()));
    }

    protected function queriesDuring(callable $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $callback();

        DB::disableQueryLog();

        return DB::getQueryLog();
    }

    protected function getValidator(array $data, array $rules): Validator
    {
        $validator = new Validator(new Translator(new ArrayLoader, 'en'), $data, $rules);
        $validator->setPresenceVerifier(new DatabasePresenceVerifier($this->app['db']));

        return $validator;
    }
}
