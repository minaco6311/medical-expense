<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 医療費・交通費の記録（MySQL 8.4 / SQLite 共通の機能のみ使用）。
 *
 * - 家族・医療機関は (owner_id, id) への複合 FK。他の所有者のマスタは DB でも参照できない。
 *   列が NULL（下書き）の間は FK の対象外。マスタは削除せずアーカイブする運用のため、削除側は RESTRICT。
 *   （ユーザー削除を将来実装する場合は、先に記録を削除してからマスタ・ユーザーを削除する。）
 * - 下書きは後工程の OCR で作られるため、家族・機関・日・金額・区分は NULL を許容する。
 * - unique(owner_id, id) は後工程の画像・配賦テーブルが複合 FK で参照するためのもの。
 * - request_id は二重送信の抑止用（所有者ごとに一意）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('medical_expenses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('uuid');
            $table->unsignedBigInteger('family_member_id')->nullable();
            $table->unsignedBigInteger('medical_provider_id')->nullable();
            $table->date('paid_on')->nullable();
            $table->unsignedInteger('paid_amount')->nullable();
            $table->unsignedInteger('eligible_amount')->nullable();
            $table->boolean('excluded')->default(false);
            $table->json('categories')->nullable();
            $table->text('notes')->nullable();
            $table->string('kind', 10)->default('medical');
            $table->string('transit_route', 255)->nullable();
            $table->string('transit_direction', 10)->nullable();
            $table->string('status', 10)->default('draft');
            $table->uuid('request_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign(['owner_id', 'family_member_id'])
                ->references(['owner_id', 'id'])->on('family_members');
            $table->foreign(['owner_id', 'medical_provider_id'])
                ->references(['owner_id', 'id'])->on('medical_providers');

            $table->unique(['owner_id', 'id']);
            $table->unique(['owner_id', 'uuid']);
            $table->unique(['owner_id', 'request_id']);
            $table->index(['owner_id', 'status']);
            $table->index(['owner_id', 'paid_on']);
            $table->index(['owner_id', 'deleted_at']);
            $table->index(['family_member_id']);
            $table->index(['medical_provider_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('medical_expenses');
    }
};
