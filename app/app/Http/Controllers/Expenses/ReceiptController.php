<?php

namespace App\Http\Controllers\Expenses;

use App\Models\MedicalExpense;
use App\Models\ReceiptDraft;
use App\Services\Expenses\ConfirmationRequired;
use App\Services\Receipts\InvalidReceiptImage;
use App\Services\Receipts\ReceiptService;
use App\Services\Receipts\ReceiptStorage;
use App\Services\Receipts\ReceiptStorageFailure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 領収書画像の取得（原寸・プレビュー）とアップロード・差替え・削除。画像処理と保存は ReceiptService に任せる。
 * 他の所有者の記録・存在しない記録・画像のない記録はすべて同じ 404。
 */
final class ReceiptController
{
    public function __construct(
        private readonly ReceiptService $receipts,
        private readonly ReceiptStorage $storage,
    ) {}

    public function show(Request $request, string $expense): StreamedResponse
    {
        return $this->stream($request, $expense, preview: false);
    }

    public function preview(Request $request, string $expense): StreamedResponse
    {
        return $this->stream($request, $expense, preview: true);
    }

    public function store(Request $request, string $expense): RedirectResponse
    {
        $model = $this->findOwned($request, $expense, 'update');

        $file = $request->file('receipt');
        if (! $file instanceof UploadedFile) {
            return back()->withErrors(['receipt' => '画像を選んでください。']);
        }

        try {
            $this->receipts->attachUpload($request->user(), $model, $file, $this->confirmed($request));
        } catch (InvalidReceiptImage|ReceiptStorageFailure $e) {
            return back()->withErrors(['receipt' => $e->getMessage()]);
        } catch (ConfirmationRequired $e) {
            return back()->with('confirmations', $e->messages)->withErrors(['receipt' => '申告済みの年度の記録です。確認にチェックしてからもう一度送信してください。']);
        }

        return redirect()->route('expenses.show', $model)->with('status', '領収書の画像を保存しました。');
    }

    public function destroy(Request $request, string $expense): RedirectResponse
    {
        $model = $this->findOwned($request, $expense, 'update');
        $draftId = $request->boolean('from_draft')
            ? ReceiptDraft::query()->ownedBy($request->user())->where('medical_expense_id', $model->id)->value('id')
            : null;
        $redirect = $draftId === null ? to_route('expenses.show', $model) : to_route('drafts.show', $draftId);

        $input = $request->validate([
            'receipt_uuid' => ['required', 'uuid'],
            'confirm_image_delete' => ['accepted'],
        ], [
            'receipt_uuid.*' => '画像を確認するために画面を開き直してください。',
            'confirm_image_delete.accepted' => '画像を削除するには確認欄にチェックしてください。',
        ]);

        try {
            $this->receipts->detach($request->user(), $model, $input['receipt_uuid'], $this->confirmed($request));
        } catch (ConfirmationRequired) {
            return $redirect->with('receipt_delete_filed_year', true)
                ->withErrors(['receipt_delete' => '申告済みの年度です。申告済みの記録を変更することを確認してください。']);
        } catch (ReceiptStorageFailure $e) {
            return $redirect->withErrors(['receipt_delete' => $e->getMessage()]);
        }

        return $redirect->with('status', '領収書の画像を削除しました。');
    }

    /** @return list<string> */
    private function confirmed(Request $request): array
    {
        $confirm = $request->input('confirm', []);

        return is_array($confirm) && in_array($confirm['filed_year'] ?? null, ['1', 1, true, 'on'], true) ? ['filed_year'] : [];
    }

    private function stream(Request $request, string $expense, bool $preview): StreamedResponse
    {
        $model = $this->findOwned($request, $expense, 'view');
        $receipt = $this->receipts->find($request->user(), $model);
        abort_if($receipt === null, 404);

        return $this->storage->response($receipt, $preview);
    }

    private function findOwned(Request $request, string $id, string $ability): MedicalExpense
    {
        $model = MedicalExpense::query()->ownedBy($request->user())->whereKey((int) $id)->firstOrFail();
        Gate::authorize($ability, $model);

        return $model;
    }
}
