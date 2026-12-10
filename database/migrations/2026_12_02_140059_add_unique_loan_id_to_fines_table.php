<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A loan is fined at most once, when it is returned. Locking in ReturnBook
     * already keeps two returns from both charging; this makes a second fine
     * impossible even if some other code path tries.
     */
    public function up(): void
    {
        Schema::table('fines', function (Blueprint $table) {
            $table->unique('loan_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fines', function (Blueprint $table) {
            $table->dropUnique(['loan_id']);
        });
    }
};
