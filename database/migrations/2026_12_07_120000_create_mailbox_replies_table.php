<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mailbox_replies', function (Blueprint $table) {
            $table->id();
            $table->uuid('token')->unique();
            $table->foreignId('actor_id')->constrained('users');
            $table->foreignId('mailbox_user_id')->constrained('users');
            $table->string('mailbox_email');
            $table->unsignedBigInteger('original_uid');
            $table->unsignedBigInteger('uid_validity');
            $table->string('recipient');
            $table->string('subject');
            $table->text('body');
            $table->string('message_id')->unique();
            $table->string('in_reply_to')->nullable();
            $table->string('thread_root')->index();
            $table->json('references');
            $table->string('status')->default('sending');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->index(['mailbox_user_id', 'mailbox_email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mailbox_replies');
    }
};
