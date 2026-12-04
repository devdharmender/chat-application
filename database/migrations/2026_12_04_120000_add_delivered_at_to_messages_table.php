<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            // when the receiver's device got the message (✓✓ grey); read_at = they opened it (✓✓ blue)
            $table->timestamp('delivered_at')->nullable()->after('body');
            $table->index(['receiver_id', 'delivered_at']);
        });

        // a message that was read was certainly delivered
        DB::table('messages')->whereNotNull('read_at')->update(['delivered_at' => DB::raw('read_at')]);
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['receiver_id', 'delivered_at']);
            $table->dropColumn('delivered_at');
        });
    }
};
