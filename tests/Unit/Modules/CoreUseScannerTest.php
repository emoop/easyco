<?php

namespace Tests\Unit\Modules;

use App\Modules\Check\CoreUse;
use App\Modules\Check\CoreUseScanner;
use App\Modules\Check\ModuleApiList;
use PHPUnit\Framework\TestCase;

/**
 * VAL-2e: the scanner behind `easyco:check-module` rule 1 (and the one a core test can use): which classes and members of the core a source uses, found off the tokenizer, and which of them
 * module-api.md lists. It follows what the source WRITES (a type, `new`, a static name, a chain of declared return types); a member it cannot place is `unresolved`, never a hit.
 */
class CoreUseScannerTest extends TestCase
{
    private function list(): ModuleApiList
    {
        return ModuleApiList::read(dirname(__DIR__, 3).'/packages/EasyCo/documents/module-api.md');
    }

    /** @return array{uses: list<CoreUse>, unresolved: list<array{line: int, member: string}>} */
    private function scan(string $body, string $imports = '', ?ModuleApiList $list = null): array
    {
        return (new CoreUseScanner($list ?? $this->list()))->scan("<?php\nnamespace Vendor\\Mod;\n".$imports."\nfinal class Sample\n{\n".$body."\n}\n");
    }

    /** @param list<CoreUse> $uses @return list<string> the labels of the uses that are NOT listed */
    private function unlisted(array $uses): array
    {
        return array_values(array_map(static fn (CoreUse $u): string => $u->label(), array_filter($uses, static fn (CoreUse $u): bool => ! $u->listed)));
    }

    /** @param list<CoreUse> $uses @return list<string> */
    private function members(array $uses): array
    {
        return array_values(array_map(static fn (CoreUse $u): string => $u->label(), array_filter($uses, static fn (CoreUse $u): bool => $u->member !== null)));
    }

    // ---- what the list promises (module-api.md §4) --------------------------------------------------------------------------------------

    public function test_a_listed_member_passes_and_an_unlisted_method_of_a_listed_class_does_not(): void
    {
        $scan = $this->scan('public function f(\EasyCo\Shipping\Carrier\CourierCredentials $c): void { $c->environment(); $c->value("x"); }');

        $this->assertSame(['EasyCo\Shipping\Carrier\CourierCredentials::value()'], $this->unlisted($scan['uses']));
    }

    public function test_the_public_properties_of_a_listed_class_are_promised_its_other_members_are_not(): void
    {
        $scan = $this->scan('public function f(\EasyCo\Shipping\Carrier\ShipmentRequest $r) { return [$r->weightGrams, $r->recipientName, $r->isPickupPoint()]; }');

        $this->assertSame([], $this->unlisted($scan['uses']), 'two properties (module-api.md §4) and one listed method');
        $this->assertContains('EasyCo\Shipping\Carrier\ShipmentRequest::weightGrams', $this->members($scan['uses']));
    }

    public function test_a_class_that_is_not_listed_is_found_by_its_import_and_a_namespace_import_is_not_a_class(): void
    {
        $scan = $this->scan('', "use EasyCo\\Pricing\\DefaultCurrency;\nuse EasyCo\\Shipping\\Carrier;\nuse EasyCo\\Modules\\ModuleGate;");

        $this->assertSame(['EasyCo\Pricing\DefaultCurrency'], $this->unlisted($scan['uses']));
    }

    public function test_a_core_class_that_does_not_exist_is_an_unlisted_class(): void
    {
        $scan = $this->scan('', 'use EasyCo\Nothing\Ghost;');

        $this->assertSame(['EasyCo\Nothing\Ghost'], $this->unlisted($scan['uses']));
    }

    public function test_the_class_of_a_module_and_of_a_vendor_are_not_the_cores(): void
    {
        $scan = $this->scan('', "use EasyCoPro\\CourierPro\\Thing;\nuse Illuminate\\Support\\Facades\\DB;\nuse Vendor\\Mod\\Other;");

        $this->assertSame([], $scan['uses']);
    }

    // ---- how a receiver is known ---------------------------------------------------------------------------------------------------------

    public function test_a_static_name_a_constant_and_an_enum_case_are_members_of_the_class(): void
    {
        $scan = $this->scan('public function f() { return [HttpCall::read("e", "o", CallKind::ADMIN), EcontDescriptor::CODE, EcontDescriptor::HOSTS, DefaultCurrency::code()]; }', "use EasyCo\\CourierEcont\\EcontDescriptor;\nuse EasyCo\\Pricing\\DefaultCurrency;\nuse EasyCo\\Shipping\\Carrier\\CallKind;\nuse EasyCo\\Shipping\\Carrier\\HttpCall;");

        $this->assertEqualsCanonicalizing(['EasyCo\Pricing\DefaultCurrency', 'EasyCo\Pricing\DefaultCurrency::code()'], $this->unlisted($scan['uses']));
        $this->assertContains('EasyCo\Shipping\Carrier\CallKind::ADMIN', $this->members($scan['uses']));
    }

    public function test_a_promoted_and_a_declared_property_type_carry_to_this(): void
    {
        $scan = $this->scan('private ?\EasyCo\Shipping\Carrier\CourierCredentials $held = null; public function __construct(private readonly \EasyCo\Modules\ModuleGate $gate) {} public function f() { $this->gate->allows("a", "b"); $this->gate->nothing(); return $this->held?->value("p"); }');

        $this->assertEqualsCanonicalizing(['EasyCo\Modules\ModuleGate::nothing()', 'EasyCo\Shipping\Carrier\CourierCredentials::value()'], $this->unlisted($scan['uses']));
    }

    public function test_a_chain_follows_declared_return_types_and_a_container_call_gives_the_class(): void
    {
        $scan = $this->scan('public function f() { return app(ModuleGate::class)->decide("m", "f")->reason->value; } public function g(\EasyCo\Order\Order $o) { return $o->currency()->code() . $o->subtotal()->decimalValue(); }', 'use EasyCo\Modules\ModuleGate;');

        $this->assertSame(['EasyCo\Pricing\Money::decimalValue()'], $this->unlisted($scan['uses']), 'currency()->code() and ->reason are listed; decimalValue() is not');
        $this->assertContains('EasyCo\Modules\GateDecision::reason', $this->members($scan['uses']));
    }

    public function test_a_variable_gets_the_type_of_what_is_assigned_to_it_new_or_a_call(): void
    {
        $scan = $this->scan('public function f(\EasyCo\Modules\ModuleGate $gate) { $d = $gate->decide("m", "f"); $d->allowed; $d->nothing; $x = new \EasyCo\Shipping\Carrier\CallBudget(1); $x->whatever(); }');

        $this->assertEqualsCanonicalizing(['EasyCo\Modules\GateDecision::nothing', 'EasyCo\Shipping\Carrier\CallBudget::whatever()'], $this->unlisted($scan['uses']), 'unknown members are reported against the class that holds them');
    }

    public function test_catch_instanceof_and_a_docblock_type_name_a_variable(): void
    {
        $scan = $this->scan('public function f(\Throwable $e, $row) {
            try { } catch (\EasyCo\Shipping\Exceptions\CourierHttpException $caught) { $caught->httpStatus; $caught->storedCode(); $caught->courierCode; }
            if ($e instanceof \EasyCo\Shipping\Exceptions\CourierHttpException) { return $e->closedCode.$e->getMessage(); }
            /** @var \EasyCo\Shipping\Carrier\CourierCredentials $row */
            return $row->has("a");
        }');

        $this->assertSame(['EasyCo\Shipping\Carrier\CourierCredentials::has()'], $this->unlisted($scan['uses']), 'getMessage is PHP\'s; httpStatus, closedCode, storedCode and the property courierCode are the exception\'s public API');
    }

    public function test_a_member_that_php_or_a_vendor_declares_is_not_the_cores(): void
    {
        $scan = $this->scan('public function f(\EasyCo\Shipping\Exceptions\CourierHttpException $e) { return $e->getMessage().$e->getCode().$e->getPrevious()?->getLine(); }');

        $this->assertSame([], $this->members($scan['uses']));
    }

    // ---- an untyped receiver --------------------------------------------------------------------------------------------------------------

    public function test_an_object_receiver_is_typed_from_the_name_of_the_listed_member_and_marked_inferred(): void
    {
        $scan = $this->scan('public function f(object $order) { return $order->subtotal()->decimalValue().$order->currency()->code().$order->id(); }');

        $this->assertSame(['EasyCo\Pricing\Money::decimalValue()'], $this->unlisted($scan['uses']));

        foreach ($scan['uses'] as $use) {
            if ($use->member === 'decimalValue') {
                $this->assertTrue($use->inferred, 'the receiver was not written: the finding says so');
            }
        }
    }

    public function test_a_member_that_matches_nothing_on_an_untyped_receiver_is_unresolved_not_a_hit(): void
    {
        $scan = $this->scan('public function f($thing) { return $thing->somethingNobodyLists(); }');

        $this->assertSame([], $this->unlisted($scan['uses']));
        $this->assertSame([['line' => 6, 'member' => 'somethingNobodyLists']], $scan['unresolved']);
    }

    public function test_a_receiver_of_the_modules_own_type_is_not_followed(): void
    {
        $scan = $this->scan('public function f(Other $o, array $a, string $s) { return $o->x().$a["k"].$s->y(); } public function g() { return $this->helper()->deep(); }');

        $this->assertSame([], $scan['unresolved']);
        $this->assertSame([], $scan['uses']);
    }

    // ---- the line -------------------------------------------------------------------------------------------------------------------------

    public function test_a_use_has_the_line_of_the_token(): void
    {
        $scan = (new CoreUseScanner($this->list()))->scan("<?php\nnamespace V;\nuse EasyCo\\Shipping\\Carrier\\CourierCredentials;\nfinal class S\n{\n    public function f(CourierCredentials \$c)\n    {\n        return \$c->value('x');\n    }\n}\n");

        $lines = [];
        foreach ($scan['uses'] as $use) {
            $lines[$use->label()] = $use->line;
        }

        $this->assertSame(3, $lines['EasyCo\Shipping\Carrier\CourierCredentials']);
        $this->assertSame(8, $lines['EasyCo\Shipping\Carrier\CourierCredentials::value()']);
    }

    // ---- the list itself --------------------------------------------------------------------------------------------------------------------

    public function test_the_list_reads_classes_members_and_ignores_comments(): void
    {
        $list = ModuleApiList::fromDocument("text\n```module-api\n# a comment\nA\\B\nA\\B::method\nC\\D::CONST\n```\nmore");

        $this->assertTrue($list->hasClass('A\B'));
        $this->assertTrue($list->hasClass('c\d'), 'a class that only has member lines is a class a module may name');
        $this->assertTrue($list->hasBareLine('A\B'));
        $this->assertFalse($list->hasBareLine('C\D'));
        $this->assertTrue($list->covers('A\B', 'METHOD', 'method'), 'method names are case-insensitive');
        $this->assertFalse($list->covers('A\B', 'other', 'method'));
        $this->assertTrue($list->covers('A\B', 'anyProperty', 'property'), '§4: a public property of a listed class');
        $this->assertTrue($list->covers('A\B', '__construct', 'method'));
        $this->assertFalse($list->covers('C\D', 'anyProperty', 'property'), '§4 needs the line of the class itself');
        $this->assertSame(['A\B'], $list->classesWithMember('method'));
    }

    public function test_the_scan_of_a_source_does_not_load_the_classes_it_names(): void
    {
        $this->scan('', 'use Vendor\\Mod\\NeverLoaded;');
        $this->assertFalse(class_exists('Vendor\Mod\NeverLoaded', false));
        $this->assertFalse(class_exists('Vendor\Mod\Sample', false), 'the scanned class itself was never declared');
    }
}
