<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('billed_micro')->nullable();
        });
        // Previous manual reconciliation overwrote cost_micro. Preserve the
        // paid amount, without retroactively approving any browser estimates.
        DB::table('review_runs')->where('status', 'reconciled')
            ->update(['billed_micro' => DB::raw('cost_micro'), 'settled' => true]);
        DB::table('review_runs')->where('mode', 'live')->whereNull('billed_micro')
            ->update(['settled' => false]);
    }

    public function down(): void
    {
        Schema::table('review_runs', fn (Blueprint $table) => $table->dropColumn('billed_micro'));
    }
};
