<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A ready reservation points at the one copy being kept for it. A waiting
     * reservation has no copy yet, so the column is nullable.
     */
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->foreignId('copy_id')->nullable()->constrained('book_copies')->restrictOnDelete();

            $table->index(['copy_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropIndex(['copy_id', 'status']);
            $table->dropConstrainedForeignId('copy_id');
        });
    }
};
