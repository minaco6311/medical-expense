<?php

namespace Tests\Feature\Receipts;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;

/**
 * 署名付き URL（Storage::temporaryUrl()）での表示。S3 には接続せず、private ディスクに合成の URL 生成器を設定して
 * 「署名付き URL を発行できるディスク」として振る舞わせる。
 */
class ReceiptSignedUrlTest extends ReceiptTestCase
{
    /** @var list<array{path: string, expires: CarbonInterface, options: array<string, string>}> */
    private array $issued = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Laravel はこのクロージャの $this をアダプタに付け替えるため、記録は参照で受け取る。
        $issued = &$this->issued;
        Storage::disk('private')->buildTemporaryUrlsUsing(function (string $path, CarbonInterface $expires, array $options) use (&$issued): string {
            $issued[] = ['path' => $path, 'expires' => $expires, 'options' => $options];

            return 'https://synthetic-bucket.s3.ap-northeast-1.amazonaws.com/private/'.$path.'?X-Amz-Signature=synthetic';
        });
    }

    public function test_owner_is_redirected_to_a_short_lived_signed_url_for_full_and_preview_images(): void
    {
        $receipt = $this->attached();
        $expense = $this->alice->medicalExpenses()->findOrFail($receipt->medical_expense_id);

        $this->freezeTime();
        $full = $this->actingAs($this->alice)->get(route('expenses.receipt.show', $expense));
        $full->assertStatus(302)
            ->assertRedirect('https://synthetic-bucket.s3.ap-northeast-1.amazonaws.com/private/'.$receipt->storage_key.'?X-Amz-Signature=synthetic')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $full->headers->get('Cache-Control'));

        $preview = $this->get(route('expenses.receipt.preview', $expense));
        $preview->assertStatus(302);
        $this->assertStringContainsString($receipt->preview_key, (string) $preview->headers->get('Location'));

        $this->assertCount(2, $this->issued);
        [$first, $second] = $this->issued;
        $this->assertSame($receipt->storage_key, $first['path']);
        $this->assertSame($receipt->mime, $first['options']['ResponseContentType']);
        $this->assertSame('no-store, private', $first['options']['ResponseCacheControl']);
        $this->assertStringStartsWith('inline;', $first['options']['ResponseContentDisposition']);
        $this->assertSame('image/jpeg', $second['options']['ResponseContentType']);

        // 有効期限は既定 60 秒。長期の URL は発行しない。
        $this->assertSame(60, (int) now()->diffInSeconds($first['expires']));
    }

    public function test_signed_url_is_never_issued_for_another_owner_or_unauthenticated_user(): void
    {
        $receipt = $this->attached();
        $expense = $this->alice->medicalExpenses()->findOrFail($receipt->medical_expense_id);

        $this->get(route('expenses.receipt.show', $expense))->assertRedirect(route('login'));
        $this->actingAs($this->bob)->get(route('expenses.receipt.show', $expense))->assertNotFound();
        $this->get(route('expenses.receipt.preview', $expense))->assertNotFound();

        $this->assertSame([], $this->issued, '他の利用者・未認証には URL を発行しない');
    }

    public function test_signed_url_is_not_issued_after_image_deletion_or_for_trashed_records(): void
    {
        $receipt = $this->attached();
        $expense = $this->alice->medicalExpenses()->findOrFail($receipt->medical_expense_id);

        $this->actingAs($this->alice)->delete(route('expenses.receipt.destroy', $expense), [
            'receipt_uuid' => $receipt->uuid,
            'confirm_image_delete' => '1',
        ])->assertRedirect();
        $this->assertFalse($this->disk()->exists($receipt->storage_key));
        $this->assertFalse($this->disk()->exists($receipt->preview_key));

        $this->get(route('expenses.receipt.show', $expense))->assertNotFound();
        $this->assertSame([], $this->issued);
    }

    public function test_signed_url_lifetime_is_configurable(): void
    {
        config(['receipts.signed_url_ttl' => 30]);
        $receipt = $this->attached();
        $expense = $this->alice->medicalExpenses()->findOrFail($receipt->medical_expense_id);

        $this->freezeTime();
        $this->actingAs($this->alice)->get(route('expenses.receipt.show', $expense))->assertStatus(302);
        $this->assertSame(30, (int) now()->diffInSeconds($this->issued[0]['expires']));
    }
}
