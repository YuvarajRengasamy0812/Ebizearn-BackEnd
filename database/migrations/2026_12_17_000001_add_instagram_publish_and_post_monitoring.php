<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Publish to Instagram from eBizEarn + watch the post for the task duration.
 *
 * task_submissions
 * - published_via: 'ebizearn' when the contributor published the post from
 *   the task page through the official Instagram Content Publishing API
 *   (set by the server only, never by the client).
 * - post_caption: the caption last seen on Instagram, to spot edits.
 * - post_status: live | edited | deleted | unreachable — what the last
 *   6-hourly check found.
 * - post_status_changed_at / last_monitored_at / monitor_failures: when
 *   the status last changed, when the post was last read, and how many
 *   checks in a row could not reach it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_submissions', function (Blueprint $table) {
            $table->string('published_via', 16)->nullable();
            $table->text('post_caption')->nullable();
            $table->string('post_status', 16)->nullable()->index();
            $table->timestamp('post_status_changed_at')->nullable();
            $table->timestamp('last_monitored_at')->nullable()->index();
            $table->unsignedInteger('monitor_failures')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('task_submissions', function (Blueprint $table) {
            $table->dropIndex(['post_status']);
            $table->dropIndex(['last_monitored_at']);
            $table->dropColumn(['published_via', 'post_caption', 'post_status', 'post_status_changed_at', 'last_monitored_at', 'monitor_failures']);
        });
    }
};
