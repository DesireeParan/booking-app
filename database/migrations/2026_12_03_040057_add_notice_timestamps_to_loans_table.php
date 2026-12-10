<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record which scheduled notices a loan has already had.
     *
     * Both columns exist for one reason: a scheduled command must be able to
     * run twice without emailing the same member twice. Without them the only
     * thing that decides whether a loan is "due soon" is its due date, which
     * does not change between two runs on the same day, so every run would
     * send the reminder again.
     *
     * They are columns on `loans` rather than a check against the
     * `notifications` table because the `loans` row is the thing being claimed
     * and the thing being locked. Claiming it is a single conditional UPDATE
     * that the database arbitrates (see
     * App\Console\Commands\SendDueReminders), whereas "has a notification row
     * of this type for this loan" is a read followed by a write, with a gap
     * in between that two workers can both pass through.
     *
     * Both are nullable, so every loan that already exists is treated as
     * never notified: a loan due tomorrow when this migration runs gets its
     * reminder on the next run, which is right.
     */
    public function up(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            // When the "due soon" reminder was sent for this loan. Set once
            // and never cleared: one loan gets at most one reminder, and a
            // renewal that moves `due_at` deliberately does not re-arm it
            // (see docs/business-rules.md, "Due-soon reminders").
            $table->timestamp('due_reminder_sent_at')->nullable()->after('renewals');

            // When the most recent overdue notice was sent. Unlike the
            // reminder this is rewritten on each notice, because the overdue
            // rule is a repeat one: the column holds "last sent", and the
            // interval is measured from it.
            $table->timestamp('overdue_notice_sent_at')->nullable()->after('due_reminder_sent_at');

            // The two commands both scan for active loans filtered on one of
            // these columns being null (or old). Postgres can satisfy both
            // from this index without reading loans that are already closed,
            // which is the majority of the table in a library of any age.
            $table->index(['returned_at', 'due_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->dropIndex(['returned_at', 'due_at']);
            $table->dropColumn(['due_reminder_sent_at', 'overdue_notice_sent_at']);
        });
    }
};
