<?php

namespace Tests\Unit;

use App\Support\AutomationRules;
use App\Support\Duration;
use PHPUnit\Framework\TestCase;

class AutomationRulesTest extends TestCase
{
    private array $ctx = [
        'event' => ['plan' => 'pro', 'amount' => 120, 'order_id' => 'A1', 'tags' => ['vip', 'new'], 'at' => '2026-10-01'],
        'contact' => ['email' => 'amy@x.com', 'first_name' => 'Amy', 'properties' => ['city' => 'Paris', 'score' => '7']],
        'wait_events' => ['order.shipped' => ['order_id' => 'A1', 'carrier' => 'DHL']],
    ];

    private function rule(string $field, string $op, mixed $value = null): array
    {
        return ['type' => 'rule', 'field' => $field, 'operator' => $op, 'value' => $value];
    }

    public function test_every_operator(): void
    {
        $cases = [
            [$this->rule('event.plan', 'eq', 'pro'), true],
            [$this->rule('event.plan', 'eq', 'Pro'), false],
            [$this->rule('event.plan', 'neq', 'free'), true],
            [$this->rule('event.amount', 'gt', 100), true],
            [$this->rule('event.amount', 'gte', 120), true],
            [$this->rule('event.amount', 'lt', '120'), false],
            [$this->rule('event.amount', 'lte', 120), true],
            [$this->rule('event.at', 'lt', '2026-11-01'), true],
            [$this->rule('event.tags', 'contains', 'vip'), true],
            [$this->rule('contact.email', 'contains', '@x.'), true],
            [$this->rule('contact.email', 'starts_with', 'amy'), true],
            [$this->rule('contact.email', 'ends_with', '.com'), true],
            [$this->rule('event.coupon', 'exists'), false],
            [$this->rule('event.plan', 'exists'), true],
            [$this->rule('event.coupon', 'is_empty'), true],
            [$this->rule('contact.properties.city', 'eq', 'Paris'), true],
            // contact.<key> falls back to the custom properties.
            [$this->rule('contact.city', 'eq', 'Paris'), true],
            [$this->rule('contact.score', 'gte', 7), true],
        ];

        foreach ($cases as $i => [$rule, $expected]) {
            $this->assertSame($expected, AutomationRules::evaluate($rule, $this->ctx), "case $i");
        }
    }

    public function test_missing_fields_and_variables_never_match(): void
    {
        $this->assertFalse(AutomationRules::evaluate($this->rule('event.nope', 'neq', 'x'), $this->ctx));
        $this->assertFalse(AutomationRules::evaluate($this->rule('event.plan', 'eq', ['var' => 'event.nope']), $this->ctx));
    }

    public function test_variables_and_wait_events_with_dotted_names(): void
    {
        $this->assertTrue(AutomationRules::evaluate(
            $this->rule('wait_events.order.shipped.order_id', 'eq', ['var' => 'event.order_id']),
            $this->ctx,
        ));
        $this->assertSame('DHL', AutomationRules::resolve('wait_events.order.shipped.carrier', $this->ctx));
    }

    public function test_and_or_groups(): void
    {
        $and = ['type' => 'and', 'rules' => [$this->rule('event.plan', 'eq', 'pro'), $this->rule('event.amount', 'gte', 100)]];
        $or = ['type' => 'or', 'rules' => [$this->rule('event.plan', 'eq', 'free'), $this->rule('event.amount', 'gte', 100)]];
        $nested = ['type' => 'and', 'rules' => [$or, ['type' => 'or', 'rules' => [$this->rule('event.plan', 'eq', 'x')]]]];

        $this->assertTrue(AutomationRules::evaluate($and, $this->ctx));
        $this->assertTrue(AutomationRules::evaluate($or, $this->ctx));
        $this->assertFalse(AutomationRules::evaluate($nested, $this->ctx));
        $this->assertFalse(AutomationRules::evaluate(['type' => 'and', 'rules' => []], $this->ctx));
    }

    public function test_shape_problems_are_reported_in_words(): void
    {
        $ns = ['event', 'contact'];
        $this->assertNull(AutomationRules::problem($this->rule('event.plan', 'eq', 'pro'), $ns, $ns));
        $this->assertNull(AutomationRules::problem($this->rule('event.plan', 'exists'), $ns, $ns));
        $this->assertNotNull(AutomationRules::problem($this->rule('wait_events.x.y', 'eq', 1), $ns, $ns));
        $this->assertNotNull(AutomationRules::problem($this->rule('event.plan', 'like', 'x'), $ns, $ns));
        $this->assertNotNull(AutomationRules::problem(['type' => 'rule', 'field' => 'event.plan', 'operator' => 'eq'], $ns, $ns));
        $this->assertNotNull(AutomationRules::problem(['type' => 'or', 'rules' => []], $ns, $ns));
        $this->assertNotNull(AutomationRules::problem($this->rule('event.plan', 'eq', ['var' => 'secret.x']), $ns, $ns));
    }

    public function test_durations(): void
    {
        $this->assertSame(3600, Duration::seconds('1 hour'));
        $this->assertSame(3 * 86400, Duration::seconds('3 days'));
        $this->assertSame(1800, Duration::seconds('30 minutes'));
        $this->assertSame(1209600, Duration::seconds('2 weeks'));
        $this->assertNull(Duration::seconds('soon'));
        $this->assertNull(Duration::problem('30 days'));
        $this->assertNotNull(Duration::problem('31 days'));
        $this->assertNotNull(Duration::problem('0 minutes'));
    }
}
