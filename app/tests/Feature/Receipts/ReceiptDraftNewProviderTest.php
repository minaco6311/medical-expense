<?php

namespace Tests\Feature\Receipts;

use App\Models\MedicalExpense;
use App\Models\MedicalProvider;
use App\Models\ReceiptDraft;

/**
 * 確認画面での医療機関・薬局の新規登録（「確認して確定」と同時）と、登録済み名称との照合。
 * OCR コマンドはスクリプトに差し替え、本文・画像・氏名はすべて合成。
 */
class ReceiptDraftNewProviderTest extends DraftTestCase
{
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'kind' => 'medical',
            'family_member_id' => (string) $this->aliceMember->id,
            'medical_provider_id' => '',
            'new_provider_name' => '',
            'new_provider_type' => 'hospital',
            'paid_on' => '2024-02-29',
            'paid_amount' => '3600',
            'excluded' => '0',
            'categories' => ['treatment'],
            'reviewed' => '1',
            'action' => 'confirm',
        ], $overrides);
    }

    private function confirm(ReceiptDraft $draft, array $overrides = [])
    {
        return $this->actingAs($this->alice)->post(route('drafts.confirm', $draft), $this->payload($overrides));
    }

    private function expenseOf(ReceiptDraft $draft): MedicalExpense
    {
        return MedicalExpense::query()->whereKey($draft->medical_expense_id)->sole();
    }

    private function aliceProviders(): array
    {
        return MedicalProvider::query()->ownedBy($this->alice)->orderBy('id')->pluck('name')->all();
    }

    private function ocrText(string $provider, string $patient = 'テスト ハナコ'): string
    {
        return "領収書\n{$provider}\n患者氏名 {$patient} 様\n領収日 令和6年2月29日\n一部負担金 3,600円\n";
    }

    public function test_ocr_reads_a_registered_provider_and_preselects_it(): void
    {
        $this->fakeOcr($this->printText($this->ocrText('医療法人社団 合成会 合成クリニック')));
        $draft = $this->oneDraft();

        $this->actingAs($this->alice)->get(route('drafts.show', $draft))
            ->assertOk()
            ->assertSee('<option value="'.$this->aliceProvider->id.'" selected', false)
            ->assertDontSee('data-new-provider-note>', false);

        $this->confirm($draft, ['medical_provider_id' => (string) $this->aliceProvider->id])->assertRedirect(route('drafts.index'));
        $this->assertSame($this->aliceProvider->id, $this->expenseOf($draft)->medical_provider_id);
        $this->assertSame(['合成クリニック'], $this->aliceProviders());
    }

    public function test_unregistered_provider_from_ocr_is_prefilled_and_registered_on_confirm(): void
    {
        $this->fakeOcr($this->printText($this->ocrText('標本さくら薬局 駅前店')));
        $draft = $this->oneDraft();

        $this->actingAs($this->alice)->get(route('drafts.show', $draft))
            ->assertOk()
            ->assertSee('value="標本さくら薬局駅前店"', false)
            ->assertSee('<option value="pharmacy" selected>', false)
            ->assertSee('新規登録')
            ->assertSee('「確認して確定」で、この名前を医療機関として登録し');

        $this->confirm($draft, ['new_provider_name' => '標本さくら薬局駅前店', 'new_provider_type' => 'pharmacy', 'categories' => ['medicine']])
            ->assertRedirect(route('drafts.index'))
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, '医療機関「標本さくら薬局駅前店」を新しく登録しました。'));

        $provider = MedicalProvider::query()->ownedBy($this->alice)->where('name', '標本さくら薬局駅前店')->sole();
        $this->assertSame('pharmacy', $provider->type->value);
        $expense = $this->expenseOf($draft);
        $this->assertSame('confirmed', $expense->status->value);
        $this->assertSame($provider->id, $expense->medical_provider_id);
    }

    public function test_provider_can_be_typed_by_hand_when_ocr_did_not_read_it(): void
    {
        $this->fakeOcr($this->printText("領収書\n領収日 令和6年2月29日\n領収金額 3,600円\n"));
        $draft = $this->oneDraft();

        $page = $this->actingAs($this->alice)->get(route('drafts.show', $draft))
            ->assertOk()
            ->assertSee('id="new_provider_name"', false);
        $this->assertMatchesRegularExpression('/data-review-field="provider"\s+data-needs-review/', $page->getContent(), '読み取れなかった医療機関は要確認（淡いピンク）');

        $this->confirm($draft, ['new_provider_name' => '　見本　ひかり　内科　', 'new_provider_type' => 'hospital'])->assertRedirect(route('drafts.index'));

        $this->assertSame(['合成クリニック', '見本 ひかり 内科'], $this->aliceProviders());
        $this->assertSame('見本 ひかり 内科', MedicalProvider::query()->find($this->expenseOf($draft)->medical_provider_id)->name);
    }

    public function test_misread_name_can_be_corrected_before_registration(): void
    {
        $this->fakeOcr($this->printText($this->ocrText('見本ひかリクリニツク')));
        $draft = $this->oneDraft();

        $this->actingAs($this->alice)->get(route('drafts.show', $draft))->assertSee('value="見本ひかリクリニック"', false);

        $this->confirm($draft, ['new_provider_name' => '見本ひかりクリニック'])->assertRedirect(route('drafts.index'));
        $this->assertSame(['合成クリニック', '見本ひかりクリニック'], $this->aliceProviders());
    }

    public function test_everything_can_be_entered_by_hand_when_ocr_fails(): void
    {
        $this->fakeOcr('exit 1');
        $results = $this->drafts()->registerBatch($this->alice, $this->operationId(), [$this->png()]);
        $draft = $this->drafts()->process($this->alice, $results[0]['draft']);
        $this->assertNotNull($draft->failure_code);

        $this->actingAs($this->alice)->get(route('drafts.show', $draft))->assertOk()->assertSee('id="new_provider_name"', false);

        $this->confirm($draft, [
            'new_provider_name' => '見本あおぞら歯科医院',
            'new_provider_type' => 'dental',
            'paid_on' => '2024-03-05',
            'paid_amount' => '2,100',
        ])->assertRedirect(route('drafts.index'));

        $expense = $this->expenseOf($draft);
        $this->assertSame('confirmed', $expense->status->value);
        $this->assertSame(2100, $expense->paid_amount);
        $this->assertSame('dental', MedicalProvider::query()->find($expense->medical_provider_id)->type->value);
    }

    public function test_newly_registered_provider_is_matched_on_the_next_receipt(): void
    {
        $this->fakeOcr($this->printText($this->ocrText('見本ひかり内科')));
        $first = $this->oneDraft();
        $this->confirm($first, ['new_provider_name' => '見本ひかり内科'])->assertRedirect(route('drafts.index'));
        $provider = MedicalProvider::query()->ownedBy($this->alice)->where('name', '見本ひかり内科')->sole();

        // 次の領収書は OCR の区切りが崩れていても、登録済みの名称が本文にあれば選ばれる。
        $this->fakeOcr($this->printText("領収書\n見 本 ひ か り 内 科 TEL 000-0000\n領収日 令和6年3月1日\n一部負担金 1,000円\n"));
        $second = $this->oneDraft(file: $this->distinctPng(3));

        $this->actingAs($this->alice)->get(route('drafts.show', $second))
            ->assertSee('<option value="'.$provider->id.'" selected', false)
            ->assertSee('id="new_provider_name"', false)
            ->assertDontSee('value="見本ひかり内科"', false);

        $this->confirm($second, ['medical_provider_id' => (string) $provider->id, 'paid_on' => '2024-03-01', 'paid_amount' => '1000'])
            ->assertRedirect(route('drafts.index'));
        $this->assertSame($provider->id, $this->expenseOf($second)->medical_provider_id);
        $this->assertCount(2, $this->aliceProviders());
    }

    public function test_same_name_is_never_registered_twice(): void
    {
        $this->fakeOcr($this->printText($this->ocrText('見本ひかり内科')));
        $first = $this->oneDraft();
        $second = $this->oneDraft(file: $this->distinctPng(4));
        $third = $this->oneDraft(file: $this->distinctPng(5));

        $this->confirm($first, ['new_provider_name' => '見本ひかり内科'])->assertRedirect(route('drafts.index'));
        // 全角・空白の違い、法人格の有無は同じ医療機関として扱う。
        $this->confirm($second, ['new_provider_name' => '見本 ひかり 内科', 'paid_amount' => '3700'])->assertRedirect(route('drafts.index'));
        $this->confirm($third, ['new_provider_name' => '医療法人社団 見本会 見本ひかり内科', 'paid_amount' => '3800'])
            ->assertRedirect(route('drafts.index'))
            ->assertSessionHas('status', fn (string $status): bool => ! str_contains($status, '新しく登録しました'));
        // 既存の登録を入力した場合も新規作成しない。
        $this->assertSame(['合成クリニック', '見本ひかり内科'], $this->aliceProviders());
        $ids = array_map(fn (ReceiptDraft $draft): int => $this->expenseOf($draft)->medical_provider_id, [$first, $second, $third]);
        $this->assertCount(1, array_unique($ids));

        // 他の利用者の同名の登録は使わない。
        $this->bob->medicalProviders()->create(['name' => '見本みどり薬局', 'type' => 'pharmacy']);
        $fourth = $this->oneDraft(file: $this->distinctPng(6));
        $this->confirm($fourth, ['new_provider_name' => '見本みどり薬局', 'paid_amount' => '3900'])->assertRedirect(route('drafts.index'));
        $this->assertTrue($this->expenseOf($fourth)->medicalProvider->isOwnedBy($this->alice));
    }

    public function test_selected_provider_wins_over_a_typed_name(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();

        $this->confirm($draft, ['medical_provider_id' => (string) $this->aliceProvider->id, 'new_provider_name' => '使われない名前'])
            ->assertRedirect(route('drafts.index'));
        $this->assertSame(['合成クリニック'], $this->aliceProviders());
    }

    public function test_no_provider_is_left_behind_when_saving_the_expense_fails(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();

        // 入力エラー（支払額なし）
        $this->confirm($draft, ['new_provider_name' => '見本ひかり内科', 'paid_amount' => ''])
            ->assertSessionHasErrors('paid_amount')
            ->assertSessionHasInput('new_provider_name', '見本ひかり内科');
        // 申告済み年度の確認が必要
        $this->registerYear(2024, filed: true);
        $this->confirm($draft, ['new_provider_name' => '見本ひかり内科'])->assertSessionHas('confirmations');
        // 長すぎる名前
        $this->confirm($draft, ['new_provider_name' => str_repeat('長', 101)])->assertSessionHasErrors('new_provider_name');

        $this->assertSame(['合成クリニック'], $this->aliceProviders());
        $this->assertSame('draft', $this->expenseOf($draft)->status->value);

        // 確認すれば同時に登録される
        $this->confirm($draft, ['new_provider_name' => '見本ひかり内科', 'confirm' => ['filed_year' => '1']])->assertRedirect(route('drafts.index'));
        $this->assertSame(['合成クリニック', '見本ひかり内科'], $this->aliceProviders());
    }

    public function test_saving_as_draft_keeps_the_typed_provider(): void
    {
        $this->fakeOcr();
        $draft = $this->oneDraft();

        $this->confirm($draft, ['action' => 'save', 'reviewed' => null, 'new_provider_name' => '見本ひかり内科'])
            ->assertRedirect(route('drafts.show', $draft));
        $provider = MedicalProvider::query()->ownedBy($this->alice)->where('name', '見本ひかり内科')->sole();
        $this->assertSame('draft', $this->expenseOf($draft)->status->value);
        $this->assertSame($provider->id, $this->expenseOf($draft)->medical_provider_id);
        $this->actingAs($this->alice)->get(route('drafts.show', $draft))->assertSee('<option value="'.$provider->id.'" selected', false);
    }
}
