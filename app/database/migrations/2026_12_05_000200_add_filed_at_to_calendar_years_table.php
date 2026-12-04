<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 年度ごとの「申告済み」設定。filed_at が入っている年度の記録を変更・削除・復元するときは確認を必須にする。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calendar_years', function (Blueprint $table): void {
            $table->timestamp('filed_at')->nullable()->after('year');
        });
    }

    public function down(): void
    {
        Schema::table('calendar_years', function (Blueprint $table): void {
            $table->dropColumn('filed_at');
        });
    }
};
