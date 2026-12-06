<?php

namespace Tests\Feature\Receipts;

use App\Enums\DraftState;
use App\Models\MedicalExpense;
use App\Models\Receipt;
use App\Models\ReceiptDraft;

/** 取り込み画面・確認画面・修正して確定・重複警告・所有者分離（OCR コマンドはスクリプトに差し替え）。 */
class ReceiptDraftHttpTest extends DraftTestCase
{
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'kind' => 'medical',
            'family_member_id' => (string) $this->aliceMember->id,
            'medical_provider_id' => (string) $this->aliceProvider->id,
            'paid_on' => '2024-02-29',
            'paid_amount' => '3600',
            'excluded' => '0',
            'categories' => ['treatment'],
            'reviewed' => '1',
            'action' => 'confirm',
        ], $overrides);
    }

    private function confirm(ReceiptDraft $draft, array $overrides = [], $user = null)
    {
        return $this->actingAs($user ?? $this->alice)->post(route('drafts.confirm', $draft), $this->payload($overrides));
    }

    private function expenseOf(ReceiptDraft $draft): MedicalExpense
    {
        return MedicalExpense::query()->whereKey($draft->medical_expense_id)->sole();
    }

    // ---- 取り込み ------------------------------------------------------------------------------

    public function test_index_offers_rear_camera_and_multiple_selection_and_manual_entry(): void
    {
        $this->actingAs($this->alice)->get(route('drafts.index'))
            ->assertOk()
            ->assertSee('capture="environment"', false)
            ->assertSee('accept="image/*"', false)
            ->assertSee('data-receipt-camera', false)
            ->assertSee('背面カメラを起動')
            ->assertSee('この写真を使う')
            ->assertSee('撮り直す')
            ->assertSee('multiple', false)
            ->assertSee('name="operation_id"', false)
            ->assertSee('一度に10枚まで')
            ->assertSee(route('expenses.create'), false)
            ->assertSee(route('expenses.create', ['kind' => 'transit']), false);
    }

    public function test_batch_upload_creates_one_draft_per_image_and_resubmission_adds_none(): void
    {
        $this->fakeOcr();
        $operation = $this->operationId();
        $post = fn () => $this->actingAs($this->alice)->post(route('drafts.store'), [
            'operation_id' => $operation,
            'images' => [$this->distinctPng(0), $this->distinctPng(1)],
        ]);

        $post()->assertRedirect(route('drafts.index'))->assertSessionHas('batch_results');
        $this->assertCount(2, session('batch_results'));
        $this->assertSame(2, ReceiptDraft::query()->count());

        $post()->assertRedirect(route('drafts.index'));
        $this->assertSame(2, ReceiptDraft::query()->count(), '再送しても下書きは増えない');
        $this->assertSame(2, Receipt::query()->count());

        foreach (ReceiptDraft::query()->get() as $draft) {
            $this->postJson(route('drafts.run', $draft))->assertOk()->assertJsonPath('state', 'completed');
        }

        $this->actingAs($this->alice)->get(route('drafts.index'))
            ->assertSee('未確認の下書き: 2件')
            ->assertSee('読み取り完了');
    }

    public function test_batch_limit_and_missing_operation_id_are_rejected_with_nothing_registered(): void
    {
        $this->fakeOcr();
        config(['receipts.batch_max' => 2]);

        $this->actingAs($this->alice)->post(route('drafts.store'), [
            'operation_id' => $this->operationId(),
            'images' => [$this->distinctPng(0), $this->distinctPng(1), $this->distinctPng(2)],
        ])->assertSessionHasErrors('images');
        $this->assertStringContainsString('2枚まで', session('errors')->first('images'));

        $this->actingAs($this->alice)->post(route('drafts.store'), ['images' => [$this->png()]])->assertSessionHasErrors('operation_id');
        $this->actingAs($this->alice)->post(route('drafts.store'), ['operation_id' => $this->operationId()])->assertSessionHasErrors('images');

        $this->assertSame(0, ReceiptDraft::query()->count());
        $this->assertSame(0, MedicalExpense::query()->count());
    }

    public function test_unsupported_image_is_an_individual_error_with_a_manual_entry_path(): void
    {
        $this->fakeOcr();

        $this->actingAs($this->alice)->post(route('drafts.store'), [
            'operation_id' => $this->operationId(),
            'images' => [$this->upload($this->image('gif'), 'a.gif'), $this->distinctPng(1)],
        ])->assertRedirect(route('drafts.index'));

        $results = session('batch_results');
        $this->assertNotNull($results[0]['error']);
        $this->assertNull($results[1]['error']);
        $this->assertSame(1, ReceiptDraft::query()->count());

        $this->actingAs($this->alice)->withSession(['batch_results' => $results])->get(route('drafts.index'))
            ->assertSee('1枚目')
            ->assertSee('取り込めませんでした')
            ->assertSee('手入力で登録する');
    }

    // ---- 確認画面 --------------------------------------------------------------------------------

    public function test_review_shows_image_candidates_and_preselects_normalized_master_matches(): void
    {
        $this->fakeOcr();
        $member = $this->alice->familyMembers()->create(['name' => 'テストハナコ', 'color' => '#333333']);
        $provider = $this->alice->medicalProviders()->create(['name' => '標本中央病院', 'type' => 'hospital']);
        $draft = $this->oneDraft();

        $this->actingAs($this->alice)->get(route('drafts.show', $draft))
            ->assertOk()
            ->assertSee(route('expenses.receipt.preview', $draft->medical_expense_id), false)
            ->assertSee(route('expenses.receipt.show', $draft->medical_expense_id), false)
            ->assertSee('標本中央病院')
            ->assertSee('テスト ハナコ')
            ->assertSee('2024-02-29')
            ->assertSee('3,600円')
            ->assertSee('value="'.$member->id.'" selected', false)
            ->assertSee('value="'.$provider->id.'" selected', false)
            ->assertSee('手入力で別の明細を追加')
            ->assertDontSee('12,000円')
            ->assertDontSee('1,400円');

        $this->assertSame('draft', $this->expenseOf($draft)->status->value, '表示しただけでは確定しない');
    }

    public function test_missing_items_and_unmatched_masters_are_shown(): void
    {
        $this->fakeOcr($this->printText("医療機関：未登録病院\n氏名：不明 太郎"));
        $draft = $this->oneDraft();

        $this->actingAs($this->alice)->get(route('drafts.show', $draft))
            ->assertOk()
            ->assertSee('読み取れなかった項目')
            ->assertSee('支払額')
            ->assertSee('一致する家族が登録されていません')
            ->assertSee('一致する登録がありません')
            ->assertSee('value="未登録病院"', false);
    }

    public function test_matches_excel_name_and_corporate_prefix_without_matching_partial_patient_names(): void
    {
        $this->fakeOcr($this->printText("患者氏名 | 見本 アキ 様\n標本歯科医院\n保険診療"));
        $match = $this->alice->familyMembers()->create(['name' => '合成家族', 'excel_name' => '見本　アキ', 'color' => '#333333']);
        $this->alice->familyMembers()->create(['name' => '見本', 'color' => '#333333']);
        $provider = $this->alice->medicalProviders()->create(['name' => '医療法人社団 見本会　標本歯科医院', 'type' => 'hospital']);
        $draft = $this->oneDraft();

        $this->actingAs($this->alice)->get(route('drafts.show', $draft))
            ->assertOk()
            ->assertSee('value="'.$match->id.'" selected', false)
            ->assertSee('value="'.$provider->id.'" selected', false)
            ->assertSee('value="treatment" checked', false);
    }

    public function test_uses_the_provider_candidate_only_after_confirmed_master_creation(): void
    {
        $this->fakeOcr($this->printText('見本眼科医院'));
        $draft = $this->oneDraft();
        $url = route('medical-providers.create', ['receipt_draft' => $draft->id]);

        $this->actingAs($this->bob)->get($url)->assertNotFound();
        $this->actingAs($this->alice)->get($url)->assertOk()->assertSee('value="見本眼科医院"', false);
        $this->assertFalse($this->alice->medicalProviders()->where('name', '見本眼科医院')->exists());
        $this->post(route('medical-providers.store'), [
            'receipt_draft' => $draft->id, 'name' => '修正済み眼科医院', 'type' => 'hospital',
        ])->assertRedirect(route('drafts.show', $draft));
        $provider = $this->alice->medicalProviders()->where('name', '修正済み眼科医院')->sole();
        $this->get(route('drafts.show', $draft))->assertSee('value="'.$provider->id.'" selected', false);
        $this->assertTrue($this->expenseOf($draft)->isDraft());
    }

    public function test_amount_from_an_unlabelled_box_prefills_the_field_and_still_needs_review(): void
    {
        $this->fakeOcr($this->printText("診療費領収書\n標本中央病院\n発行日2025/03/03\n¥2,570\f2,570円"));
        $draft = $this->oneDraft();

        $response = $this->actingAs($this->alice)->get(route('drafts.show', $draft))
            ->assertOk()
            ->assertSee('href="#paid_amount"', false)
            ->assertSee('画像の領収額と照合してください');
        $this->assertMatchesRegularExpression('/data-review-field="amount"\s+data-needs-review/', $response->getContent());
        $this->assertMatchesRegularExpression('/<input id="paid_amount"[^>]*value="2570"/', $response->getContent());

        $this->confirm($draft, ['paid_amount' => '2570', 'reviewed' => '0'])->assertSessionHasErrors('reviewed');
        $this->assertNull($this->expenseOf($draft)->paid_amount);
        $this->assertTrue($draft->candidates['amount_requires_review']);
    }

    public function test_conflicting_amount_candidates_are_highlighted_and_the_amount_starts_empty(): void
    {
        $this->fakeOcr($this->printText("支払額 2,570円\f支払額 2,710円"));
        $draft = $this->oneDraft();

        $response = $this->actingAs($this->alice)->get(route('drafts.show', $draft))
            ->assertOk()->assertSee('href="#paid_amount"', false)
            ->assertSee('data-ocr-fill="paid_amount" data-value="2570"', false)
            ->assertSee('data-ocr-fill="paid_amount" data-value="2710"', false);
        $this->assertMatchesRegularExpression('/data-review-field="amount"\s+data-needs-review/', $response->getContent());
        $this->assertMatchesRegularExpression('/<input id="paid_amount"[^>]*value=""/', $response->getContent());
    }

    public function test_trashing_a_draft_from_the_list_is_confirmed_and_reversible(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();
        $expense = $this->expenseOf($draft);
        $receipt = $expense->receipt;
        $trash = route('drafts.destroy', $draft);
        $body = ['confirm' => ['trash_draft' => '1']];

        $this->actingAs($this->bob)->delete($trash, $body)->assertNotFound();
        $this->actingAs($this->alice)->get(route('drafts.index'))->assertSee($trash, false);
        $this->delete($trash)->assertSessionHasErrors('trash_draft');
        $this->assertNotSoftDeleted($expense);

        $this->delete($trash, $body)->assertRedirect(route('drafts.index'));
        $this->assertSoftDeleted($expense);
        $this->assertTrue($this->disk()->exists($receipt->storage_key));
        $this->get(route('drafts.index'))->assertDontSee(route('drafts.show', $draft), false);
        $this->get(route('expenses.receipt.show', $expense))->assertNotFound();

        $this->post(route('expenses.restore', $expense))->assertRedirect();
        $this->assertNotSoftDeleted($expense);
        $this->get(route('drafts.index'))->assertSee(route('drafts.show', $draft), false);
        $this->get(route('expenses.receipt.show', $expense))->assertOk();
        $this->assertSame([3600], $draft->refresh()->candidates['amount']);

        $this->confirm($draft)->assertRedirect(route('drafts.index'));
        $this->delete($trash, $body)->assertNotFound();
        $this->assertNotSoftDeleted($expense);
    }

    public function test_draft_trash_uses_the_filed_year_confirmation(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();
        $expense = $this->expenseOf($draft);
        $expense->forceFill(['paid_on' => '2026-03-05'])->save();
        $this->registerYear(2026, filed: true);

        $url = route('drafts.destroy', $draft);
        $this->actingAs($this->alice)->delete($url, ['confirm' => ['trash_draft' => '1']])
            ->assertSessionHasErrors('trash_draft');
        $this->assertNotSoftDeleted($expense);
        $this->delete($url, ['confirm' => ['trash_draft' => '1', 'filed_year' => '1']])
            ->assertRedirect(route('drafts.index'));
        $this->assertSoftDeleted($expense);
    }

    public function test_bulk_trash_confirms_selection_and_moves_only_checked_drafts_without_erasing_images(): void
    {
        $this->fakeOcr();
        $withImage = $this->oneDraft();
        $withoutImage = $this->oneDraft();
        $unselected = $this->oneDraft();
        $first = $this->expenseOf($withImage);
        $second = $this->expenseOf($withoutImage);
        $receipt = $second->receipt;
        $this->service()->detach($this->alice, $second, $receipt->uuid);

        $selection = ['draft_ids' => [$withImage->id, $withoutImage->id]];
        $this->actingAs($this->alice)->post(route('drafts.trash.confirm'), $selection)
            ->assertOk()->assertSee('2件の下書きをゴミ箱へ移す')->assertSee('画像あり')->assertSee('画像なし')
            ->assertDontSee('下書き #'.$unselected->id);
        $this->delete(route('drafts.trash.destroy'), $selection)
            ->assertOk()->assertSee('確認欄にチェックしてください');
        $this->assertNotSoftDeleted($first);
        $this->assertNotSoftDeleted($second);

        $this->delete(route('drafts.trash.destroy'), $selection + ['confirm' => ['trash_drafts' => '1']])
            ->assertRedirect(route('drafts.index').'#pending-heading')
            ->assertSessionHas('draft_trash_status', '2件の下書きをゴミ箱へ移しました。ゴミ箱から復元できます。');
        $this->assertSoftDeleted($first);
        $this->assertSoftDeleted($second);
        $this->assertNotSoftDeleted($this->expenseOf($unselected));
        $this->assertTrue($this->disk()->exists($first->receipt->storage_key));

        $this->post(route('expenses.restore', $first))->assertRedirect();
        $this->get(route('drafts.show', $withImage))->assertOk()->assertSee('3,600円');
        $this->get(route('expenses.receipt.show', $first))->assertOk();
    }

    public function test_bulk_trash_rejects_a_mixed_selection_when_a_draft_is_no_longer_eligible(): void
    {
        $this->fakeOcr();
        $mine = $this->oneDraft();
        $confirmed = $this->oneDraft();
        $theirs = $this->oneDraft(owner: $this->bob);
        $this->confirm($confirmed, ['confirm' => ['duplicate' => '1']])->assertRedirect(route('drafts.index'));

        foreach ([$theirs->id, $confirmed->id, 999999] as $ineligibleId) {
            $payload = ['draft_ids' => [$mine->id, $ineligibleId], 'confirm' => ['trash_drafts' => '1']];
            $this->post(route('drafts.trash.confirm'), $payload)->assertNotFound();
            $this->delete(route('drafts.trash.destroy'), $payload)->assertNotFound();
            $this->assertNotSoftDeleted($this->expenseOf($mine));
        }
    }

    public function test_bulk_trash_leaves_every_draft_untouched_until_filed_year_changes_are_confirmed(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();
        $filed = $this->oneDraft();
        $filedExpense = $this->expenseOf($filed);
        $filedExpense->forceFill(['paid_on' => '2026-03-05'])->save();
        $this->registerYear(2026, filed: true);

        $selection = ['draft_ids' => [$draft->id, $filed->id]];
        $this->actingAs($this->alice)->post(route('drafts.trash.confirm'), $selection)
            ->assertOk()->assertSee('申告済みの2026年の記録');
        $this->delete(route('drafts.trash.destroy'), $selection + ['confirm' => ['trash_drafts' => '1']])
            ->assertOk()->assertSee('申告内容に影響しないか確認してください');
        $this->assertNotSoftDeleted($filedExpense);
        $this->assertNotSoftDeleted($this->expenseOf($draft));

        $this->delete(route('drafts.trash.destroy'), $selection + ['confirm' => ['trash_drafts' => '1', 'filed_year' => '1']])
            ->assertRedirect(route('drafts.index').'#pending-heading');
        $this->assertSoftDeleted($filedExpense);
        $this->assertSoftDeleted(MedicalExpense::withTrashed()->findOrFail($draft->medical_expense_id));
    }

    public function test_bulk_trash_validates_empty_and_duplicate_selections(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();
        $this->actingAs($this->alice)->post(route('drafts.trash.confirm'), [])
            ->assertRedirect(route('drafts.index'))->assertSessionHasErrors('draft_ids');
        $this->delete(route('drafts.trash.destroy'), [
            'draft_ids' => [$draft->id, $draft->id], 'confirm' => ['trash_drafts' => '1'],
        ])->assertRedirect(route('drafts.index'))->assertSessionHasErrors('draft_ids.0');
        $this->assertNotSoftDeleted($this->expenseOf($draft));
    }

    public function test_review_remains_usable_after_the_receipt_image_is_deleted(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();
        $expense = $this->expenseOf($draft);
        $receipt = $expense->receipt;
        $show = route('drafts.show', $draft);

        $this->actingAs($this->alice)->get($show)->assertSee('画像を削除');
        $this->delete(route('expenses.receipt.destroy', $expense), [
            'receipt_uuid' => $receipt->uuid, 'confirm_image_delete' => '1', 'from_draft' => '1',
        ])->assertRedirect($show);
        $this->assertNull($expense->refresh()->receipt);
        $this->assertTrue($expense->isDraft());
        $this->assertNull($draft->refresh()->receipt_uuid);
        $this->assertSame([3600], $draft->candidates['amount']);

        $this->post(route('drafts.retry', $draft))->assertRedirect($show);
        $this->get($show)->assertSee('画像の削除前に読み取った候補')->assertSee('3,600円')
            ->assertSee('画像を追加')->assertDontSee('画像を拡大して開く');
        $this->get(route('drafts.index'))->assertSee('画像なし')->assertDontSee('画像を開く');
        $this->confirm($draft, ['reviewed' => '0'])->assertSessionHasErrors('reviewed');
        $this->confirm($draft)->assertRedirect(route('drafts.index'));
        $this->assertFalse($expense->refresh()->isDraft());
    }

    public function test_failed_ocr_shows_the_reason_and_allows_manual_entry_and_confirmation(): void
    {
        $this->fakeOcr('exit 3');
        $draft = $this->oneDraft();

        $this->actingAs($this->alice)->get(route('drafts.show', $draft))
            ->assertSee('読み取りに失敗しました')
            ->assertSee('手入力で登録できます')
            ->assertSee('読み取り直し');

        $this->confirm($draft, ['paid_amount' => '5000'])->assertRedirect(route('drafts.index'));
        $this->assertSame(5000, $this->expenseOf($draft)->paid_amount);
    }

    // ---- 修正して確定 ----------------------------------------------------------------------------

    public function test_nothing_is_confirmed_without_the_explicit_review_checkbox(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();

        $this->confirm($draft, ['reviewed' => null])->assertSessionHasErrors('reviewed');

        $expense = $this->expenseOf($draft);
        $this->assertSame('draft', $expense->status->value);
        $this->assertNull($expense->paid_amount, '候補は確認前に記録へ書かれない');
    }

    public function test_corrected_values_are_confirmed_and_completion_shows_member_amount_and_next_capture(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();

        $this->confirm($draft, ['paid_amount' => '3,800', 'paid_on' => '2024-03-01'])
            ->assertRedirect(route('drafts.index'));

        $expense = $this->expenseOf($draft);
        $this->assertSame('confirmed', $expense->status->value);
        $this->assertSame(3800, $expense->paid_amount, '候補（3600）ではなく修正後の値');
        $this->assertSame('2024-03-01', $expense->paid_on->format('Y-m-d'));
        $this->assertSame($this->aliceMember->id, $expense->family_member_id);

        $this->actingAs($this->alice)->get(route('drafts.index'))
            ->assertSee('合成花子')
            ->assertSee('3,800')
            ->assertSee('続けて撮影')
            ->assertSee('未確認の下書き: 0件');
    }

    public function test_draft_can_be_saved_without_confirming_and_resumed_later(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();

        $this->confirm($draft, ['action' => 'save', 'paid_amount' => '', 'reviewed' => null])
            ->assertRedirect(route('drafts.show', $draft));

        $expense = $this->expenseOf($draft);
        $this->assertSame('draft', $expense->status->value);
        $this->assertSame($this->aliceMember->id, $expense->family_member_id);

        $this->actingAs($this->alice)->get(route('drafts.index'))->assertSee('未確認の下書き: 1件')->assertSee(route('drafts.show', $draft), false);
    }

    public function test_invalid_correction_keeps_the_draft_and_shows_errors(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();

        $this->confirm($draft, ['family_member_id' => (string) $this->bobMember->id])->assertSessionHasErrors('family_member_id');
        $this->confirm($draft, ['paid_amount' => ''])->assertSessionHasErrors('paid_amount');

        $this->assertSame('draft', $this->expenseOf($draft)->status->value);
    }

    // ---- 重複警告 --------------------------------------------------------------------------------

    public function test_same_member_provider_date_and_amount_warns_and_can_be_registered_as_a_separate_record(): void
    {
        $this->fakeOcr();
        $this->createExpense(['paid_on' => '2024-02-29', 'paid_amount' => 3600]);
        $draft = $this->oneDraft();

        // 家族・医療機関を選んで下書き保存すると、候補の日付・金額と合わせて重複を事前に表示する。
        $this->confirm($draft, ['action' => 'save', 'reviewed' => null])->assertRedirect(route('drafts.show', $draft));
        $this->actingAs($this->alice)->get(route('drafts.show', $draft))->assertSee('同じ家族・医療機関・日付・金額');

        $this->confirm($draft)->assertSessionHas('confirmations', fn (array $c): bool => isset($c['duplicate']));
        $this->assertSame('draft', $this->expenseOf($draft)->status->value, '確認前は登録されない');

        $this->confirm($draft, ['confirm' => ['duplicate' => '1']])->assertRedirect(route('drafts.index'));

        $this->assertSame('confirmed', $this->expenseOf($draft)->status->value);
        $this->assertSame(2, MedicalExpense::query()->where('paid_on', '2024-02-29')->where('paid_amount', 3600)->count(), '同日同額でも別件として登録できる');
    }

    public function test_the_same_image_hash_warns_within_the_owner_only(): void
    {
        $this->fakeOcr();

        // 別の所有者が同じ画像を持っていても、警告にならない。
        $this->oneDraft(null, null, $this->bob);

        $first = $this->oneDraft();
        $this->confirm($first)->assertRedirect(route('drafts.index'));

        $second = $this->oneDraft();
        $this->confirm($second, ['paid_on' => '2024-03-10', 'paid_amount' => '4100'])
            ->assertSessionHas('confirmations', fn (array $c): bool => isset($c['duplicate']) && str_contains($c['duplicate'], '同じ画像'));
        $this->assertSame('draft', $this->expenseOf($second)->status->value);

        $this->confirm($second, ['paid_on' => '2024-03-10', 'paid_amount' => '4100', 'confirm' => ['duplicate' => '1']])
            ->assertRedirect(route('drafts.index'));
        $this->assertSame('confirmed', $this->expenseOf($second)->status->value);
    }

    // ---- 再試行・差替え ---------------------------------------------------------------------------

    public function test_retry_and_image_replacement_from_the_review_page(): void
    {
        $this->fakeOcr('exit 3');
        $draft = $this->oneDraft();
        $this->assertSame(DraftState::Failed, $draft->state);

        $this->fakeOcr();
        $this->actingAs($this->alice)->post(route('drafts.retry', $draft))->assertRedirect(route('drafts.show', $draft));
        $this->assertSame(DraftState::Completed, $draft->refresh()->state);

        $oldUuid = Receipt::query()->sole()->uuid;
        $this->actingAs($this->alice)->post(route('drafts.replace', $draft), ['receipt' => $this->upload($this->image('png', 90, 45), 'new.png')])
            ->assertRedirect(route('drafts.show', $draft));
        $this->assertNotSame($oldUuid, Receipt::query()->sole()->uuid);
        $this->assertSame(Receipt::query()->sole()->uuid, $draft->refresh()->receipt_uuid);

        $this->actingAs($this->alice)->post(route('drafts.replace', $draft), ['receipt' => $this->upload($this->image('gif'), 'x.gif')])
            ->assertSessionHasErrors('receipt');
        $this->assertSame(1, Receipt::query()->count(), '不正な画像では差し替わらない');
    }

    // ---- 所有者分離 ------------------------------------------------------------------------------

    public function test_another_owner_cannot_see_or_change_a_draft(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();

        $this->actingAs($this->bob)->get(route('drafts.show', $draft))->assertNotFound();
        $this->actingAs($this->bob)->postJson(route('drafts.run', $draft))->assertNotFound();
        $this->actingAs($this->bob)->post(route('drafts.retry', $draft))->assertNotFound();
        $this->actingAs($this->bob)->post(route('drafts.replace', $draft), ['receipt' => $this->png()])->assertNotFound();
        $this->confirm($draft, [
            'family_member_id' => (string) $this->bobMember->id,
            'medical_provider_id' => (string) $this->bobProvider->id,
        ], $this->bob)->assertNotFound();

        $this->actingAs($this->bob)->get(route('drafts.index'))
            ->assertOk()
            ->assertSee('未確認の下書き: 0件')
            ->assertDontSee(route('drafts.show', $draft), false);

        $this->assertSame('draft', $this->expenseOf($draft)->status->value);
        $this->assertSame(DraftState::Completed, $draft->refresh()->state);
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get(route('drafts.index'))->assertRedirect(route('login'));
        $this->post(route('drafts.store'))->assertRedirect(route('login'));
    }
}
