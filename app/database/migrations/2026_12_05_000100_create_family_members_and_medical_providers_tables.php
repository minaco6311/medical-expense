<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 家族・医療機関マスタ（MySQL / SQLite 共通の機能のみ使用）。
 *
 * unique(owner_id, id) は後続の記録テーブルが
 *   foreign(['owner_id', 'family_member_id'])->references(['owner_id', 'id'])
 * の複合 FK で「同じ所有者のマスタしか参照できない」ことを DB で保証するためのもの。
 * 削除は行わずアーカイブ（archived_at）するため、過去の記録からの参照は残る。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('family_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('uuid');
            $table->string('name', 100);
            $table->string('excel_name', 255)->nullable();
            $table->string('normalized_name', 255);
            $table->char('color', 7);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique(['owner_id', 'id']);
            $table->unique(['owner_id', 'uuid']);
            $table->index(['owner_id', 'normalized_name']);
            $table->index(['owner_id', 'archived_at']);
        });

        Schema::create('medical_providers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('uuid');
            $table->string('name', 100);
            $table->string('excel_name', 255)->nullable();
            $table->string('normalized_name', 255);
            $table->string('type', 20);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique(['owner_id', 'id']);
            $table->unique(['owner_id', 'uuid']);
            $table->index(['owner_id', 'normalized_name']);
            $table->index(['owner_id', 'archived_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('medical_providers');
        Schema::dropIfExists('family_members');
    }
};
