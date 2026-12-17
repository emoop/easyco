<?php

namespace EasyCo\Extensibility\Tests;

use EasyCo\Extensibility\HookRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;

final class HookRegistryTest extends TestCase
{
    private HookRegistry $hooks;

    protected function setUp(): void
    {
        $this->hooks = new HookRegistry();
    }

    public function test_filters_chain_in_priority_order_each_receiving_the_previous_return_value(): void
    {
        $this->hooks->addFilter('price', fn (int $value) => $value + 1, priority: 20);
        $this->hooks->addFilter('price', fn (int $value) => $value * 2, priority: 10);

        // priority 10 runs first: 5 * 2 = 10, then priority 20 sees that result: 10 + 1 = 11
        $result = $this->hooks->applyFilters('price', 5);

        $this->assertSame(11, $result);
    }

    public function test_filters_with_the_same_priority_run_in_registration_order(): void
    {
        $order = [];
        $this->hooks->addFilter('name', function (string $value) use (&$order) {
            $order[] = 'first';

            return $value.'-first';
        }, priority: 10);
        $this->hooks->addFilter('name', function (string $value) use (&$order) {
            $order[] = 'second';

            return $value.'-second';
        }, priority: 10);

        $result = $this->hooks->applyFilters('name', 'base');

        $this->assertSame(['first', 'second'], $order);
        $this->assertSame('base-first-second', $result);
    }

    public function test_context_args_reach_every_filter_callback_unchanged(): void
    {
        $seenContexts = [];
        $recordContext = function (int $value, string $currency, int $quantity) use (&$seenContexts) {
            $seenContexts[] = [$currency, $quantity];

            return $value + 1;
        };
        $this->hooks->addFilter('price', $recordContext, priority: 10);
        $this->hooks->addFilter('price', $recordContext, priority: 20);

        $result = $this->hooks->applyFilters('price', 100, 'EUR', 3);

        $this->assertSame(102, $result);
        $this->assertSame([['EUR', 3], ['EUR', 3]], $seenContexts, 'context args must reach every callback unchanged, not threaded like $value');
    }

    public function test_a_hook_with_no_registered_filters_returns_the_input_value_unchanged(): void
    {
        $result = $this->hooks->applyFilters('nonexistent.hook', 'unchanged-value');

        $this->assertSame('unchanged-value', $result);
    }

    public function test_multiple_actions_all_fire_in_priority_order_each_receiving_the_same_args(): void
    {
        $calls = [];
        $this->hooks->addAction('order.created', function (string $orderId, int $total) use (&$calls) {
            $calls[] = ['late', $orderId, $total];
        }, priority: 20);
        $this->hooks->addAction('order.created', function (string $orderId, int $total) use (&$calls) {
            $calls[] = ['early', $orderId, $total];
        }, priority: 10);

        $this->hooks->doAction('order.created', 'ORD-1', 4999);

        $this->assertSame([
            ['early', 'ORD-1', 4999],
            ['late', 'ORD-1', 4999],
        ], $calls);
    }

    public function test_an_exception_from_one_action_is_contained_and_later_callbacks_still_run(): void
    {
        $calls = [];
        $this->hooks->addAction('order.created', function () use (&$calls) {
            $calls[] = 'first';
        }, priority: 10);
        $this->hooks->addAction('order.created', function () {
            throw new RuntimeException('listener blew up');
        }, priority: 20);
        $this->hooks->addAction('order.created', function () use (&$calls) {
            $calls[] = 'third';
        }, priority: 30);

        $this->hooks->doAction('order.created'); // P8a: no exception reaches the caller

        $this->assertSame(['first', 'third'], $calls, 'the callback after the throwing one still runs');
    }

    public function test_an_exception_from_one_filter_propagates_immediately_without_falling_back(): void
    {
        $this->hooks->addFilter('price', fn (int $value) => $value + 1, priority: 10);
        $this->hooks->addFilter('price', function (int $value) {
            throw new RuntimeException('filter blew up');
        }, priority: 20);
        $this->hooks->addFilter('price', fn (int $value) => $value * 100, priority: 30);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('filter blew up');

        $this->hooks->applyFilters('price', 5);
    }

    public function test_clear_with_a_hook_name_removes_only_that_hooks_listeners(): void
    {
        $this->hooks->addAction('a', fn () => null);
        $this->hooks->addFilter('a', fn ($v) => $v);
        $this->hooks->addAction('b', fn () => null);

        $this->hooks->clear('a');

        $this->assertFalse($this->hooks->hasListeners('a'));
        $this->assertTrue($this->hooks->hasListeners('b'));
    }

    public function test_clear_with_no_argument_removes_everything(): void
    {
        $this->hooks->addAction('a', fn () => null);
        $this->hooks->addFilter('b', fn ($v) => $v);

        $this->hooks->clear();

        $this->assertFalse($this->hooks->hasListeners('a'));
        $this->assertFalse($this->hooks->hasListeners('b'));
    }

    public function test_has_listeners_reflects_registration_state(): void
    {
        $this->assertFalse($this->hooks->hasListeners('quiet.hook'));

        $this->hooks->addAction('quiet.hook', fn () => null);
        $this->assertTrue($this->hooks->hasListeners('quiet.hook'));

        $this->hooks->clear('quiet.hook');
        $this->assertFalse($this->hooks->hasListeners('quiet.hook'));

        $this->hooks->addFilter('filter.hook', fn ($v) => $v);
        $this->assertTrue($this->hooks->hasListeners('filter.hook'), 'a filter alone must also count as having listeners');
    }

    // ---- VAL-2e: the guard of what a filter listener returns -------------------------------------------------------------------------

    public function test_a_refused_return_keeps_the_value_from_before_that_listener_and_the_next_listener_sees_it(): void
    {
        $this->hooks->guardFilter('n', fn (mixed $returned): ?string => is_int($returned) ? null : 'not_an_int');
        $this->hooks->addFilter('n', fn (int $v) => $v + 1, priority: 10);
        $this->hooks->addFilter('n', fn (int $v) => 'oops', priority: 20);
        $this->hooks->addFilter('n', fn (int $v) => $v * 10, priority: 30);

        $this->assertSame(60, $this->hooks->applyFilters('n', 5));
    }

    public function test_an_accepted_return_goes_on_and_the_guard_gets_the_value_from_before(): void
    {
        $seen = [];
        $this->hooks->guardFilter('n', function (mixed $returned, mixed $before) use (&$seen): ?string {
            $seen[] = [$before, $returned];

            return null;
        });
        $this->hooks->addFilter('n', fn (int $v) => $v + 1, priority: 10);
        $this->hooks->addFilter('n', fn (int $v) => $v + 1, priority: 20);

        $this->assertSame(7, $this->hooks->applyFilters('n', 5));
        $this->assertSame([[5, 6], [6, 7]], $seen);
    }

    public function test_the_refusal_is_logged_with_hook_listener_and_reason_and_never_the_value(): void
    {
        $logged = [];
        $logger = new class($logged) extends AbstractLogger
        {
            public function __construct(public array &$records) {}

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = [$level, $message, $context];
            }
        };
        $hooks = new HookRegistry($logger);
        $hooks->guardFilter('h', fn (): ?string => 'too_long');
        $hooks->addFilter('h', fn ($v) => 'SECRET-VALUE-4242');

        $hooks->applyFilters('h', 'before');

        $this->assertCount(1, $logged);
        $this->assertSame('warning', $logged[0][0]);
        $this->assertSame('h', $logged[0][2]['hook']);
        $this->assertSame('too_long', $logged[0][2]['reason']);
        $this->assertStringNotContainsString('SECRET-VALUE-4242', json_encode($logged));
        $this->assertStringNotContainsString('before', json_encode($logged[0][2]));
    }

    public function test_a_guard_that_throws_or_gives_an_odd_reason_still_refuses_and_a_reason_is_a_closed_code(): void
    {
        $logged = [];
        $logger = new class($logged) extends AbstractLogger
        {
            public function __construct(public array &$records) {}

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = $context;
            }
        };
        $hooks = new HookRegistry($logger);
        $hooks->guardFilter('a', function (): ?string {
            throw new RuntimeException('secret detail');
        });
        $hooks->guardFilter('b', fn (): string => 'free text with a value: 42');
        $hooks->addFilter('a', fn () => 'x');
        $hooks->addFilter('b', fn () => 'y');

        $this->assertSame('keep', $hooks->applyFilters('a', 'keep'));
        $this->assertSame('keep', $hooks->applyFilters('b', 'keep'));
        $this->assertSame('guard_failed', $logged[0]['reason']);
        $this->assertSame('refused', $logged[1]['reason']);
        $this->assertStringNotContainsString('secret detail', json_encode($logged));
    }

    public function test_a_hook_without_a_guard_is_unchanged_and_a_throwing_listener_still_propagates(): void
    {
        $this->hooks->guardFilter('guarded', fn (): ?string => 'refused_always');
        $this->hooks->addFilter('plain', fn ($v) => 'anything');
        $this->hooks->addFilter('guarded', function (): never {
            throw new RuntimeException('boom');
        });

        $this->assertSame('anything', $this->hooks->applyFilters('plain', 1));
        $this->expectException(RuntimeException::class);
        $this->hooks->applyFilters('guarded', 1);
    }
}
