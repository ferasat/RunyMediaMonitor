<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_cookies', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 32)->unique();
            $table->text('payload'); // encrypted Netscape cookie jar; never returned to the UI
            $table->unsignedInteger('cookie_count')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->string('original_filename')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_cookies');
    }
};
