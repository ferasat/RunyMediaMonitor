<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('download_grants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('download_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('content_file_id')->constrained()->cascadeOnDelete();
            $table->string('token', 40)->unique();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['download_request_id', 'content_file_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('download_grants');
    }
};
