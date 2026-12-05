<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 領収書画像からの下書き（1 画像 1 下書き）と OCR の状態。
 *
 * - 下書き本体は medical_expenses（status=draft）と receipts が持つ。この表は「OCR の作業状態と候補」だけを持つ。
 *   (owner_id, medical_expense_id) は medical_expenses への複合 FK（他人の記録には付けられない）。
 *   記録の確定削除に追従して消えるよう cascade にする。
 * - (owner_id, operation_id, ordinal) が一意: 同じ操作の再送は同じ下書きに戻り、増えない。
 * - receipt_uuid は候補がどの画像（receipts.uuid）のものか。画像を差し替えると uuid が変わるので、
 *   差替え前の画像の OCR 結果は最新画像に保存されない。
 * - claim_token / processing_started_at は processing の持ち主と開始時刻。タイムアウトした processing は回復できる。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receipt_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('medical_expense_id');
            $table->uuid('operation_id');
            $table->unsignedSmallInteger('ordinal');
            $table->string('state', 12)->default('pending');
            $table->uuid('receipt_uuid')->nullable();
            $table->json('candidates')->nullable();
            $table->string('failure_code', 20)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->char('claim_token', 32)->nullable();
            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->foreign(['owner_id', 'medical_expense_id'])
                ->references(['owner_id', 'id'])->on('medical_expenses')->cascadeOnDelete();

            $table->unique('medical_expense_id');
            $table->unique(['owner_id', 'operation_id', 'ordinal']);
            $table->index(['owner_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_drafts');
    }
};
