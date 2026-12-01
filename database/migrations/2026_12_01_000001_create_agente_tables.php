<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // What the model should know about the person it's talking to.
        Schema::table('users', function (Blueprint $table) {
            $table->text('about')->nullable()->after('email');
        });

        // Saved roles (system prompts), one set per account.
        Schema::create('presets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->text('instructions')->nullable();
            $table->text('context')->nullable();
            $table->text('greeting')->nullable();
            $table->timestamps();
        });

        Schema::create('chats', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('preset_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 80);
            $table->string('model');
            $table->timestamps();

            $table->index(['user_id', 'updated_at']);
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('chat_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16); // user | assistant
            $table->longText('content');
            $table->longText('thinking')->nullable();
            $table->string('model')->nullable();
            $table->json('stats')->nullable(); // tokens, speed, stopped
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('messages');
        Schema::dropIfExists('chats');
        Schema::dropIfExists('presets');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('about');
        });
    }
};
