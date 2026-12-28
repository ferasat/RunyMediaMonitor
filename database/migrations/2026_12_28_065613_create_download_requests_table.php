<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('download_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bale_member_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('content_id')->constrained()->cascadeOnDelete();
            $table->string('chat_id', 32)->index();
            $table->string('via', 20)->default('bale');
            $table->string('requested_url', 500);
            $table->string('status', 20)->default('pending')->index();
            $table->boolean('reused_cache')->default(false);
            $table->text('error_message')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['bale_member_id', 'created_at']);
            $table->index(['content_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('download_requests');
    }
};
