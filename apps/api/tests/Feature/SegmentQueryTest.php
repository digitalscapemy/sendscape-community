<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SegmentQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Every operator against real rows (SQLite here; the same grammar-wrapped SQL
 * compiles on Postgres). Fixture: five contacts with a mix of names,
 * properties, group membership and subscription state.
 */
class SegmentQueryTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $vip = $this->user->contactGroups()->create(['name' => 'VIP']);

        $ana = $this->user->contacts()->create(['email' => 'ana@dest.com', 'first_name' => 'Ana', 'last_name' => 'Lim', 'properties' => ['city' => 'Kuala Lumpur', 'plan' => 'Pro', 'note' => '100% sure']]);
        $this->user->contacts()->create(['email' => 'bob@dest.com', 'first_name' => 'Bob', 'properties' => ['city' => 'Johor Bahru', 'plan' => '']]);
        $this->user->contacts()->create(['email' => 'cat@other.com', 'first_name' => '', 'properties' => ['plan' => 'free']]);
        $this->user->contacts()->create(['email' => 'dan@dest.com', 'unsubscribed_at' => now()]);
        $this->user->contacts()->create(['email' => 'eve@dest.com', 'first_name' => 'ANA', 'properties' => ['city' => 'kuala lumpur']]);
        $ana->groups()->attach($vip->id);

        // Another account's identical-looking data must never leak in.
        User::factory()->create()->contacts()->create(['email' => 'ana@dest.com', 'first_name' => 'Ana', 'properties' => ['city' => 'Kuala Lumpur']]);
    }

    /** @return list<string> */
    protected function emails(array $rules): array
    {
        return SegmentQuery::apply($this->user->contacts()->getQuery(), $rules)->orderBy('email')->pluck('email')->all();
    }

    protected function one(string $field, string $op, mixed $value = null): array
    {
        $condition = ['field' => $field, 'op' => $op];
        if ($value !== null) {
            $condition['value'] = $value;
        }

        return ['match' => 'all', 'conditions' => [$condition]];
    }

    public function test_text_operators_on_a_column_are_case_insensitive(): void
    {
        $this->assertSame(['ana@dest.com', 'eve@dest.com'], $this->emails($this->one('first_name', 'eq', 'ana')));
        $this->assertSame(['bob@dest.com', 'cat@other.com', 'dan@dest.com'], $this->emails($this->one('first_name', 'neq', 'ANA')), 'NULL and blank count as not-equal');
        $this->assertSame(['ana@dest.com', 'bob@dest.com', 'dan@dest.com', 'eve@dest.com'], $this->emails($this->one('email', 'ends_with', '@DEST.com')));
        $this->assertSame(['cat@other.com'], $this->emails($this->one('email', 'starts_with', 'CAT')));
        $this->assertSame(['ana@dest.com', 'dan@dest.com'], $this->emails($this->one('email', 'contains', 'AN')));
        $this->assertSame(['ana@dest.com', 'bob@dest.com', 'eve@dest.com'], $this->emails($this->one('first_name', 'is_set')));
        $this->assertSame(['cat@other.com', 'dan@dest.com'], $this->emails($this->one('first_name', 'is_empty')), 'blank and NULL are both empty');
    }

    public function test_text_operators_on_a_property(): void
    {
        $this->assertSame(['ana@dest.com', 'eve@dest.com'], $this->emails($this->one('properties.city', 'eq', 'KUALA lumpur')));
        $this->assertSame(['bob@dest.com', 'cat@other.com', 'dan@dest.com'], $this->emails($this->one('properties.city', 'neq', 'kuala lumpur')), 'missing property is not-equal');
        $this->assertSame(['ana@dest.com', 'eve@dest.com'], $this->emails($this->one('properties.city', 'contains', 'lump')));
        $this->assertSame(['bob@dest.com'], $this->emails($this->one('properties.city', 'starts_with', 'johor')));
        $this->assertSame(['ana@dest.com', 'cat@other.com'], $this->emails($this->one('properties.plan', 'is_set')), 'an empty-string property is not set');
        $this->assertSame(['bob@dest.com', 'dan@dest.com', 'eve@dest.com'], $this->emails($this->one('properties.plan', 'is_empty')));
    }

    public function test_like_wildcards_in_values_are_literal(): void
    {
        $this->assertSame(['ana@dest.com'], $this->emails($this->one('properties.note', 'contains', '100%')));
        $this->assertSame([], $this->emails($this->one('properties.note', 'contains', '1_0%')));
        $this->assertSame([], $this->emails($this->one('email', 'contains', '%')));
    }

    public function test_group_and_subscription_operators(): void
    {
        $vip = $this->user->contactGroups()->first();
        $this->assertSame(['ana@dest.com'], $this->emails($this->one('group', 'in_group', $vip->id)));
        $this->assertSame(['bob@dest.com', 'cat@other.com', 'dan@dest.com', 'eve@dest.com'], $this->emails($this->one('group', 'not_in_group', $vip->id)));
        $this->assertSame([], $this->emails($this->one('group', 'in_group', 999999)), 'a deleted group matches nothing');
        $this->assertSame(['dan@dest.com'], $this->emails($this->one('subscribed', 'is_unsubscribed')));
        $this->assertCount(4, $this->emails($this->one('subscribed', 'is_subscribed')));
    }

    public function test_all_and_any_combine_conditions(): void
    {
        $city = ['field' => 'properties.city', 'op' => 'eq', 'value' => 'kuala lumpur'];
        $bob = ['field' => 'first_name', 'op' => 'eq', 'value' => 'bob'];
        $sub = ['field' => 'subscribed', 'op' => 'is_subscribed'];

        $this->assertSame([], $this->emails(['match' => 'all', 'conditions' => [$city, $bob]]));
        $this->assertSame(['ana@dest.com', 'bob@dest.com', 'eve@dest.com'], $this->emails(['match' => 'any', 'conditions' => [$city, $bob]]));
        $this->assertSame(['ana@dest.com', 'eve@dest.com'], $this->emails(['match' => 'all', 'conditions' => [$city, $sub]]));
    }

    public function test_validate_normalises_and_apply_refuses_what_validate_never_saw(): void
    {
        $clean = SegmentQuery::validate(['conditions' => [['field' => 'email', 'op' => 'contains', 'value' => ' Dest ', 'extra' => 'ignored']]], $this->user);
        $this->assertSame(['match' => 'all', 'conditions' => [['field' => 'email', 'op' => 'contains', 'value' => 'Dest']]], $clean);

        $this->expectException(ValidationException::class);
        SegmentQuery::validate(['conditions' => [['field' => 'properties.city;drop', 'op' => 'eq', 'value' => 'x']]], $this->user);
    }

    public function test_apply_throws_on_a_malformed_rule_set(): void
    {
        foreach ([
            [],
            ['match' => 'all', 'conditions' => []],
            ['match' => 'all', 'conditions' => [['field' => 'properties.City', 'op' => 'eq', 'value' => 'x']]],
            ['match' => 'all', 'conditions' => [['field' => 'email', 'op' => 'in_group', 'value' => 1]]],
            ['match' => 'all', 'conditions' => ['nope']],
        ] as $rules) {
            try {
                $this->emails($rules);
                $this->fail('expected InvalidArgumentException for '.json_encode($rules));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
