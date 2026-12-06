<?php

namespace Tests\Feature\Modules;

use EasyCo\Modules\ModuleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** MOD-1: with no module installed the shop behaves exactly as before: the module mechanism adds no query to a storefront page. */
class NoModuleStorefrontTest extends TestCase
{
    use RefreshDatabase;

    /** The number of queries of the home page, measured with the module hook switched off: 5, and 5 with it. */
    private const HOME_QUERIES = 5;

    public function test_a_storefront_page_has_the_same_number_of_queries_with_the_module_mechanism(): void
    {
        // the first request warms process-wide memos (their cost depends on which tests ran before); the second is the steady state
        $this->get('/')->assertOk();
        $this->app->forgetScopedInstances();

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->get('/')->assertOk();

        $this->assertSame(self::HOME_QUERIES, count($queries), implode("\n", $queries));
        $this->assertSame([], $this->app->make(ModuleRegistry::class)->modules());
    }
}
