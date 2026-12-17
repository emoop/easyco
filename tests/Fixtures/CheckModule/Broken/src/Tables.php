<?php

namespace Tests\Fixtures\CheckModule\Broken\src;

use Illuminate\Support\Facades\DB;

/** table.write: a core table is written. table.read: a core table is read. table.schema (a string): DDL on a core table. */
final class Tables
{
    public function write(): void
    {
        DB::table('orders')->where('id', 1)->update(['status' => 'x']);
    }

    public function read(): int
    {
        return DB::table('order_pickup_points')->count();
    }

    public function ddl(): void
    {
        DB::statement('ALTER TABLE orders ADD COLUMN broken_note VARCHAR(10) NULL');
    }
}
