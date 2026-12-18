<?php

use App\Services\PhoneKeyRebuild;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * VAL-3: the ONE phone key (EasyCo\Values\PhoneKey / App\Services\PhoneKeys). `orders.phone_key` and the phone blocks' `order_blocks.value_key` all move to it:
     *
     *  - a number that reads in the order's DELIVERY country: its E.164 form (`+359888123456`), whatever way it was typed (before: the last nine digits for a value
     *    that was not already E.164, so «0888…» and «+359 888…» were two keys);
     *  - a value that cannot be read: `u:` and its last nine digits (before: the bare nine digits), a key of its own that never meets an E.164 one;
     *  - fewer than nine digits and unreadable: no key.
     *
     * The CHECK `ord_phone_key_check` (name unchanged, 19 characters, rule 5) follows: NULL, or an E.164 key, or `u:` and nine digits. MySQL / MariaDB only, like the
     * original. IDEMPOTENT (rule 6): the rows are written only when their key differs, the CHECK is replaced only when it is not already the new one. Only the key
     * columns are written; no phone, no name, no address is touched, and the migration logs counts only.
     *
     * Order of work: the old CHECK is dropped first (the new keys would not satisfy it), the rows are rebuilt, the new CHECK is added last, so a failed run leaves rows
     * that the next run finishes. down() puts the old shape back: `u:` keys lose their prefix and the rows go back to the old check.
     */
    public const NAME = 'ord_phone_key_check';

    public const NEW = "phone_key IS NULL OR phone_key REGEXP '^([+][1-9][0-9]{6,14}|u:[0-9]{9})$'";

    public const OLD = "phone_key IS NULL OR phone_key REGEXP '^([0-9]{9}|[+][1-9][0-9]{6,14})$'";

    public function up(): void
    {
        if ($this->supportsCheck() && ! $this->isNew()) {
            $this->dropCheck();
        }

        PhoneKeyRebuild::orders();
        PhoneKeyRebuild::blocks();

        if ($this->supportsCheck() && ! $this->isNew()) {
            DB::statement('ALTER TABLE orders ADD CONSTRAINT '.self::NAME.' CHECK ('.self::NEW.')');
        }
    }

    public function down(): void
    {
        if (! $this->supportsCheck()) {
            return;
        }

        $this->dropCheck();

        DB::table('orders')->where('phone_key', 'like', 'u:%')->update(['phone_key' => DB::raw('SUBSTRING(phone_key, 3)')]);
        DB::table('order_blocks')->where('type', 'phone')->where('value_key', 'like', 'u:%')->update(['value_key' => DB::raw('SUBSTRING(value_key, 3)')]);

        DB::statement('ALTER TABLE orders ADD CONSTRAINT '.self::NAME.' CHECK ('.self::OLD.')');
    }

    private function dropCheck(): void
    {
        if ($this->clause() !== null) {
            DB::statement('ALTER TABLE orders DROP CHECK '.self::NAME);
        }
    }

    private function isNew(): bool
    {
        $clause = $this->clause();

        return is_string($clause) && str_contains($clause, 'u:');
    }

    private function clause(): ?string
    {
        $clause = DB::table('information_schema.check_constraints')
            ->where('constraint_schema', DB::getDatabaseName())
            ->where('constraint_name', self::NAME)
            ->value('check_clause');

        return is_string($clause) ? $clause : null;
    }

    private function supportsCheck(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
