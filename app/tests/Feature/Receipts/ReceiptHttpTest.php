<?php

namespace Tests\Feature\Receipts;

use App\Models\Receipt;
use App\Services\Expenses\ExpenseRecorder;

/** 画面・取得（ストリーム）・アップロード・別アカウント拒否。 */
class ReceiptHttpTest extends ReceiptTestCase
{
    private function post_upload(string $bytes, $expense, string $name = 'scan.jpg', array $extra = [], $user = null)
    {
        return $this->actingAs($user ?? $this->alice)->post(
            route('expenses.receipt.store', $expense),
            array_merge(['receipt' => $this->upload($bytes, $name)], $extra),
        );
    }

    private function errorFor(string $field): ?string
    {
        return session('errors')?->first($field);
    }

    // ---- アップロード・差替え ----------------------------------------------------------------

    public function test_owner_can_upload_and_replace_from_the_detail_page(): void
    {
        $expense = $this->createExpense();

        $this->post_upload($this->image('jpeg', 100, 50), $expense)
            ->assertRedirect(route('expenses.show', $expense))
            ->assertSessionHas('status', '領収書の画像を保存しました。');

        $first = Receipt::query()->sole();
        $this->assertSame([100, 50], [$first->width, $first->height]);
        $firstKeys = [$first->storage_key, $first->preview_key];

        $this->post_upload($this->image('png', 120, 60), $expense, 'second.png')->assertRedirect(route('expenses.show', $expense));

        $second = Receipt::query()->sole();
        $this->assertSame('image/png', $second->mime);
        foreach ($firstKeys as $key) {
            $this->assertFalse($this->disk()->exists($key));
        }
        $this->assertCount(2, $this->files());
    }

    public function test_deleting_an_image_keeps_the_expense_and_removes_both_files(): void
    {
        $receipt = $this->attached();
        $expense = $this->alice->medicalExpenses()->findOrFail($receipt->medical_expense_id);
        $payload = ['receipt_uuid' => $receipt->uuid, 'confirm_image_delete' => '1'];
        $url = route('expenses.receipt.destroy', $expense);

        $this->actingAs($this->bob)->delete($url, $payload)->assertNotFound();
        $this->actingAs($this->alice)->get(route('expenses.show', $expense))->assertSee('画像を削除');
        $this->delete($url, ['receipt_uuid' => $receipt->uuid])->assertSessionHasErrors('confirm_image_delete');
        $this->assertTrue($this->disk()->exists($receipt->storage_key));

        $this->delete($url, $payload)->assertRedirect(route('expenses.show', $expense));
        $this->assertSame($expense->getRawOriginal(), $expense->refresh()->getRawOriginal());
        $this->assertFalse($this->disk()->exists($receipt->storage_key));
        $this->assertFalse($this->disk()->exists($receipt->preview_key));
        $this->get(route('expenses.receipt.show', $expense))->assertNotFound();
        $this->get(route('expenses.receipt.preview', $expense))->assertNotFound();
        $this->delete($url, $payload)->assertRedirect(route('expenses.show', $expense));
    }

    public function test_deleting_a_replaced_image_is_rejected_and_a_filed_year_requires_confirmation(): void
    {
        $old = $this->attached();
        $expense = $this->alice->medicalExpenses()->findOrFail($old->medical_expense_id);
        $new = $this->service()->attach($this->alice, $expense, $this->processed());
        $url = route('expenses.receipt.destroy', $expense);
        $this->actingAs($this->alice)->delete($url, ['receipt_uuid' => $old->uuid, 'confirm_image_delete' => '1'])
            ->assertSessionHasErrors('receipt_delete');
        $this->assertTrue($this->disk()->exists($new->storage_key));

        $this->registerYear(2026, filed: true);
        $payload = ['receipt_uuid' => $new->uuid, 'confirm_image_delete' => '1'];
        $this->delete($url, $payload)->assertSessionHas('receipt_delete_filed_year');
        $this->assertTrue($this->disk()->exists($new->storage_key));
        $this->delete($url, $payload + ['confirm' => ['filed_year' => '1']])
            ->assertRedirect(route('expenses.show', $expense));
        $this->assertFalse($this->disk()->exists($new->storage_key));
    }

    public function test_stored_file_is_reencoded_oriented_and_has_no_metadata(): void
    {
        $expense = $this->createExpense();
        $marker = 'SYNTHETIC-GPS-MARKER';
        $source = $this->jpegWithExif($this->image('jpeg', 80, 40), $this->exifTiff(6, true, $marker), $marker);

        $this->post_upload($source, $expense)->assertRedirect();

        $receipt = Receipt::query()->sole();
        $stored = $this->disk()->get($receipt->storage_key);
        $this->assertStringNotContainsString($marker, $stored);
        $this->assertStringNotContainsString($marker, $this->disk()->get($receipt->preview_key));
        $this->assertSame([40, 80], [$receipt->width, $receipt->height], '向き 6 は縦長に補正される');
        $this->assertSame([40, 80], array_slice(getimagesizefromstring($stored), 0, 2));
    }

    public function test_rejected_uploads_show_japanese_errors_and_store_nothing(): void
    {
        $expense = $this->createExpense();

        $this->post_upload($this->image('gif'), $expense, 'a.jpg')->assertSessionHasErrors('receipt');
        $this->assertStringContainsString('JPEG・PNG・WebP', $this->errorFor('receipt'));

        $heic = "\0\0\0\x18ftypheic\0\0\0\0mif1heic".str_repeat("\0", 32);
        $this->post_upload($heic, $expense, 'IMG_0001.HEIC')->assertSessionHasErrors('receipt');
        $this->assertStringContainsString('HEIC/HEIF', $this->errorFor('receipt'));
        $this->assertStringContainsString('変換', $this->errorFor('receipt'));

        $this->post_upload('<?php system($_GET["c"]);', $expense, 'shell.jpg')->assertSessionHasErrors('receipt');

        config(['receipts.max_bytes' => 100]);
        $this->post_upload($this->image('jpeg'), $expense)->assertSessionHasErrors('receipt');
        $this->assertStringContainsString('大きすぎます', $this->errorFor('receipt'));

        config(['receipts.max_bytes' => 10 * 1024 * 1024, 'receipts.max_pixels' => 100]);
        $this->post_upload($this->image('jpeg'), $expense)->assertSessionHasErrors('receipt');
        $this->assertStringContainsString('画素数', $this->errorFor('receipt'));

        $this->actingAs($this->alice)->post(route('expenses.receipt.store', $expense), [])->assertSessionHasErrors('receipt');
        $this->assertSame('画像を選んでください。', $this->errorFor('receipt'));

        $this->assertSame(0, Receipt::query()->count());
        $this->assertSame([], $this->files());
    }

    public function test_filed_year_upload_needs_confirmation(): void
    {
        $this->registerYear(2026, filed: true);
        $expense = $this->createExpense();

        $this->post_upload($this->image('jpeg'), $expense)
            ->assertSessionHasErrors('receipt')
            ->assertSessionHas('confirmations.filed_year');
        $this->assertSame(0, Receipt::query()->count());
        $this->assertSame([], $this->files());

        $this->post_upload($this->image('jpeg'), $expense, extra: ['confirm' => ['filed_year' => '1']])
            ->assertRedirect(route('expenses.show', $expense));
        $this->assertSame(1, Receipt::query()->count());
    }

    public function test_other_account_cannot_upload_to_my_expense(): void
    {
        $expense = $this->createExpense();

        $this->post_upload($this->image('jpeg'), $expense, user: $this->bob)->assertNotFound();

        $this->assertSame(0, Receipt::query()->count());
        $this->assertSame([], $this->files());
    }

    public function test_upload_requires_login_and_csrf(): void
    {
        $expense = $this->createExpense();

        $this->post(route('expenses.receipt.store', $expense), ['receipt' => $this->upload($this->image('jpeg'))])
            ->assertRedirect(route('login'));

        // Laravel はテスト環境で CSRF 検証を省略するため、本番扱いにして検証する。
        $this->app['env'] = 'production';
        $this->post_upload($this->image('jpeg'), $expense)->assertStatus(419);
        $this->assertSame(0, Receipt::query()->count());
    }

    // ---- 取得（原寸・プレビュー） ------------------------------------------------------------

    public function test_owner_gets_full_and_preview_streams_with_private_headers(): void
    {
        $receipt = $this->attached(null, null, 'png', 120, 60);
        $expense = $this->alice->medicalExpenses()->findOrFail($receipt->medical_expense_id);

        $full = $this->actingAs($this->alice)->get(route('expenses.receipt.show', $expense))->assertOk();
        $this->assertSame('image/png', $full->headers->get('Content-Type'));
        $this->assertSame($this->disk()->get($receipt->storage_key), $full->streamedContent());
        $this->assertSame((string) $receipt->size, $full->headers->get('Content-Length'));

        $preview = $this->actingAs($this->alice)->get(route('expenses.receipt.preview', $expense))->assertOk();
        $this->assertSame('image/jpeg', $preview->headers->get('Content-Type'));
        $this->assertSame($this->disk()->get($receipt->preview_key), $preview->streamedContent());

        foreach ([$full, $preview] as $response) {
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringStartsWith('inline;', $response->headers->get('Content-Disposition'));
            $this->assertFalse($response->headers->has('Location'), '外部 URL へは転送しない');
        }
    }

    public function test_other_account_and_guest_cannot_read_the_image_even_when_confirmed_or_trashed(): void
    {
        $receipt = $this->attached(); // 確定済みの記録
        $expense = $this->alice->medicalExpenses()->findOrFail($receipt->medical_expense_id);
        $routes = [route('expenses.receipt.show', $expense), route('expenses.receipt.preview', $expense)];

        foreach ($routes as $url) {
            $this->actingAs($this->bob)->get($url)->assertNotFound();
        }
        $this->app['auth']->forgetGuards();
        foreach ($routes as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }

        (new ExpenseRecorder)->trash($this->alice, $expense);
        foreach ($routes as $url) {
            $this->actingAs($this->bob)->get($url)->assertNotFound();
            $this->actingAs($this->alice)->get($url)->assertNotFound();
        }
    }

    public function test_missing_receipt_or_expense_and_missing_file_are_404(): void
    {
        $expense = $this->createExpense();

        $this->actingAs($this->alice)->get(route('expenses.receipt.show', $expense))->assertNotFound();
        $this->actingAs($this->alice)->get(route('expenses.receipt.preview', 999999))->assertNotFound();

        $receipt = $this->service()->attach($this->alice, $expense, $this->processed());
        $this->disk()->delete($receipt->storage_key);
        $this->actingAs($this->alice)->get(route('expenses.receipt.show', $expense))->assertNotFound();
    }

    public function test_restore_keeps_the_image_viewable(): void
    {
        $receipt = $this->attached();
        $expense = $this->alice->medicalExpenses()->findOrFail($receipt->medical_expense_id);
        (new ExpenseRecorder)->trash($this->alice, $expense);

        $this->actingAs($this->alice)->post(route('expenses.restore', $expense))->assertRedirect();

        $this->actingAs($this->alice)->get(route('expenses.receipt.preview', $expense))->assertOk();
        $this->actingAs($this->alice)->get(route('expenses.receipt.show', $expense))->assertOk();
    }

    public function test_force_delete_via_the_app_removes_the_files(): void
    {
        $receipt = $this->attached();
        $expense = $this->alice->medicalExpenses()->findOrFail($receipt->medical_expense_id);
        (new ExpenseRecorder)->trash($this->alice, $expense);

        $this->actingAs($this->alice)
            ->delete(route('expenses.force-destroy', $expense), ['confirm' => ['force_delete' => '1']])
            ->assertRedirect(route('expenses.trash'));

        $this->assertSame([], $this->files());
        $this->assertSame(0, Receipt::query()->count());
    }

    // ---- 画面 ---------------------------------------------------------------------------------

    public function test_detail_page_shows_the_preview_with_a_link_to_the_full_size(): void
    {
        $receipt = $this->attached();
        $expense = $this->alice->medicalExpenses()->findOrFail($receipt->medical_expense_id);

        $this->actingAs($this->alice)->get(route('expenses.show', $expense))
            ->assertOk()
            ->assertSee('領収書の画像')
            ->assertSee(route('expenses.receipt.preview', $expense), false)
            ->assertSee(route('expenses.receipt.show', $expense), false)
            ->assertSee('原寸で開く')
            ->assertSee('画像を差し替える')
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('name="_token"', false)
            ->assertDontSee($receipt->storage_key)
            ->assertDontSee($receipt->preview_key);
    }

    public function test_detail_page_without_image_offers_upload(): void
    {
        $expense = $this->createExpense();

        $this->actingAs($this->alice)->get(route('expenses.show', $expense))
            ->assertOk()
            ->assertSee('まだ登録されていません')
            ->assertSee('画像をアップロードする')
            ->assertSee('HEIC/HEIF')
            ->assertSee('10 MiB');
    }

    public function test_draft_edit_page_shows_and_accepts_the_image(): void
    {
        $draft = $this->createExpense(['status' => 'draft', 'paid_amount' => null, 'paid_on' => null]);
        $this->actingAs($this->alice)->get(route('expenses.edit', $draft))
            ->assertOk()
            ->assertSee('画像をアップロードする');

        $this->post_upload($this->image('webp'), $draft)->assertRedirect(route('expenses.show', $draft));

        $this->actingAs($this->alice)->get(route('expenses.edit', $draft))
            ->assertOk()
            ->assertSee(route('expenses.receipt.preview', $draft), false)
            ->assertSee('画像を差し替える');
    }

    public function test_filed_year_page_asks_for_confirmation_checkbox(): void
    {
        $this->registerYear(2026, filed: true);
        $expense = $this->createExpense();

        $this->actingAs($this->alice)->get(route('expenses.show', $expense))
            ->assertSee('name="confirm[filed_year]"', false);
    }
}
