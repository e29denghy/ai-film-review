<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->unsignedBigInteger('spent_micro')->default(0));
        Schema::create('films', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->timestamps();
        });
        Schema::create('versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('film_id')->constrained()->cascadeOnDelete();
            $t->string('label');
            $t->text('hypotheses')->nullable();
            $t->unsignedBigInteger('source_us')->nullable();
            $t->unsignedInteger('fps_num')->nullable();
            $t->unsignedInteger('fps_den')->nullable();
            $t->unique(['film_id', 'label']);
            $t->timestamps();
        });
        Schema::create('clips', function (Blueprint $t) {
            $t->id();
            $t->foreignId('version_id')->constrained()->cascadeOnDelete();
            $t->string('role');
            $t->unsignedBigInteger('duration_us');
            $t->string('mapping')->nullable();
            $t->string('digest', 64)->nullable();
            $t->boolean('synthetic');
            $t->timestamps();
        });
        Schema::create('review_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('clip_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('round');
            $t->string('mode');
            $t->string('model');
            $t->string('template');
            $t->string('revision');
            $t->text('instructions');
            $t->string('prompt_hash', 64);
            $t->json('rates');
            $t->unsignedInteger('limit_seconds');
            $t->json('sampling');
            $t->string('status')->default('draft');
            $t->string('request_id')->nullable()->unique();
            $t->string('session_id')->nullable();
            // A nullable unique key is also a durable per-owner interlock across workers.
            $t->foreignId('active_owner')->nullable()->unique()->constrained('users');
            $t->unsignedBigInteger('reserved_micro')->default(0);
            $t->unsignedBigInteger('cost_micro')->default(0);
            $t->unsignedInteger('seconds')->default(0);
            $t->unsignedInteger('video_ms')->default(0);
            $t->unsignedInteger('standby_seconds')->default(0);
            $t->text('first_answer')->nullable();
            $t->string('reply')->default('none');
            $t->boolean('media_valid')->default(false);
            $t->boolean('settled')->default(false);
            $t->boolean('valid')->default(false);
            $t->boolean('intervened')->default(false);
            $t->boolean('early')->default(false);
            $t->boolean('ack')->default(false);
            $t->string('reason')->nullable();
            $t->string('close_reason')->nullable();
            $t->string('observation')->nullable();
            $t->timestamp('sealed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('review_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('review_run_id')->constrained()->cascadeOnDelete();
            $t->string('event_id');
            $t->unsignedInteger('seq');
            $t->string('type');
            $t->unsignedBigInteger('clock_us');
            $t->unsignedBigInteger('media_us')->nullable();
            $t->unsignedInteger('start_ms')->nullable();
            $t->unsignedInteger('end_ms')->nullable();
            $t->text('delta')->nullable();
            $t->unsignedInteger('seconds')->nullable();
            $t->unsignedInteger('paused_seconds')->nullable();
            $t->string('reason')->nullable();
            $t->unique(['review_run_id', 'event_id']);
            $t->unique(['review_run_id', 'seq']);
        });
        Schema::create('findings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('review_run_id')->constrained()->cascadeOnDelete();
            $t->string('event_id')->nullable();
            $t->text('quote')->nullable();
            $t->text('question')->nullable();
            $t->unsignedBigInteger('media_us')->nullable();
            $t->unsignedBigInteger('source_in_us')->nullable();
            $t->unsignedBigInteger('source_out_us')->nullable();
            $t->string('score');
            $t->string('verdict')->nullable();
            $t->string('kind');
            $t->string('severity');
            $t->text('evidence')->nullable();
            $t->text('notes')->nullable();
            $t->foreignId('paired_id')->nullable()->constrained('findings')->nullOnDelete();
            $t->string('shot')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['findings', 'review_events', 'review_runs', 'clips', 'versions', 'films'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('spent_micro'));
    }
};
