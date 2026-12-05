<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Excel 出力の履歴（年度・件数・方式・出力日時だけ。名称や金額は保存しない）。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('excel_exports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('target_year');
            $table->string('mode', 10); // summary（まとめ）/ details（明細）
            $table->unsignedSmallInteger('row_count');
            $table->timestamp('exported_at');
            $table->timestamps();

            // MySQL の識別子は 64 文字まで。短い名前を明示する。
            $table->index(['owner_id', 'exported_at'], 'excel_exports_owner_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('excel_exports');
    }
};
