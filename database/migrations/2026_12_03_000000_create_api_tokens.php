<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_tokens', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('token_hash', 64)->unique();   // SHA-256 of the token; the token itself is never stored
            $t->string('hint', 12);                   // first characters, to tell tokens apart in a list
            $t->dateTime('created_at');
            $t->dateTime('last_used_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_tokens');
    }
};
