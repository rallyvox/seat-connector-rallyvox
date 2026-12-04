<?php

// SPDX-License-Identifier: GPL-2.0-or-later

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 团员在激活页自填的外号(昵称模板里的 %alias%):一个 SeAT 账号一条。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seat_rallyvox_aliases', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->primary();
            $table->string('alias', 64);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seat_rallyvox_aliases');
    }
};
