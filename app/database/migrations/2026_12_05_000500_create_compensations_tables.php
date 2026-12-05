<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 補填（保険金・給付金など）と、記録ごとの配賦（MySQL 8.4 / SQLite 共通の機能のみ使用）。
 *
 * - compensations: 給付そのもの。対象年・実額/見込額の種別・金額（円の整数）を持つ。
 * - compensation_allocations: 給付 × 記録の配賦額。同じ組み合わせは 1 行だけ（二重配賦の DB 側の防止）。
 *   給付・記録のどちらも (owner_id, id) への複合 FK なので、他の所有者の行とは DB でも結びつかない。
 * - 配賦合計 <= 給付額、記録の年 = 対象年、確定・ゴミ箱でない、は DB では表せないため
 *   CompensationRecorder が所有者行ロック内で検証する。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('compensations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('uuid');
            $table->unsignedSmallInteger('target_year');
            $table->string('kind', 10); // actual（実額）/ estimated（見込額）
            $table->unsignedInteger('amount');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['owner_id', 'id']);
            $table->unique(['owner_id', 'uuid']);
            $table->index(['owner_id', 'target_year']);
        });

        Schema::create('compensation_allocations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('compensation_id');
            $table->unsignedBigInteger('medical_expense_id');
            $table->unsignedInteger('amount');
            $table->timestamps();

            $table->foreign('owner_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign(['owner_id', 'compensation_id'])
                ->references(['owner_id', 'id'])->on('compensations')->cascadeOnDelete();
            // 記録を完全削除したときは配賦も消える（ゴミ箱の間は残る）。
            $table->foreign(['owner_id', 'medical_expense_id'])
                ->references(['owner_id', 'id'])->on('medical_expenses')->cascadeOnDelete();

            $table->unique(['compensation_id', 'medical_expense_id'], 'comp_allocation_pair_unique');
            $table->index(['owner_id', 'medical_expense_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compensation_allocations');
        Schema::dropIfExists('compensations');
    }
};
