<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class DraftTrashSelection extends FormRequest
{
    public const LIMIT = 25;

    protected $redirectRoute = 'drafts.index';

    public function rules(): array
    {
        return [
            'draft_ids' => ['required', 'array', 'list', 'min:1', 'max:'.self::LIMIT],
            'draft_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];
    }

    public function messages(): array
    {
        return [
            'draft_ids.required' => 'ゴミ箱へ移す下書きを選んでください。',
            'draft_ids.min' => 'ゴミ箱へ移す下書きを選んでください。',
            'draft_ids.max' => '一度にゴミ箱へ移せる下書きは'.self::LIMIT.'件までです。',
            'draft_ids.*' => '下書きの選択内容を確認してください。',
        ];
    }
}
