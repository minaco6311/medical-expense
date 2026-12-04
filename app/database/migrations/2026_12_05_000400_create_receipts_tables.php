<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 領収書画像（MedicalExpense ごとに 1 枚）と、ストレージ上の画像の削除待ち。
 *
 * - (owner_id, medical_expense_id) は medical_expenses (owner_id, id) への複合 FK（他人の記録には付けられない）。
 *   記録の確定削除は ExpenseRecorder が先に画像行を削除待ちへ移してから行うため、FK は RESTRICT のまま。
 * - storage_key / preview_key はサーバー生成のランダムキーのみ（receipts/{owner_id}/{ランダム}.{拡張子}）。
 * - receipt_deletions は DB 確定後に消すべきストレージ上のファイル。削除に失敗しても行が残り、
 *   receipts:purge-pending で再試行する。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('medical_expense_id');
            $table->uuid('uuid');
            $table->string('mime', 30);
            $table->unsignedInteger('size');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->char('hash', 64);
            $table->string('storage_key', 190);
            $table->string('preview_key', 190);
            $table->timestamps();

            $table->foreign(['owner_id', 'medical_expense_id'])
                ->references(['owner_id', 'id'])->on('medical_expenses');

            $table->unique('medical_expense_id');
            $table->unique(['owner_id', 'uuid']);
            $table->unique('storage_key');
            $table->unique('preview_key');
        });

        Schema::create('receipt_deletions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('storage_key', 190)->unique();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error', 255)->nullable();
            $table->timestamp('last_attempted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_deletions');
        Schema::dropIfExists('receipts');
    }
};
