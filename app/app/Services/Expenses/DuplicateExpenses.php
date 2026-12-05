<?php

namespace App\Services\Expenses;

use App\Models\MedicalExpense;
use App\Models\Receipt;
use App\Models\User;

final class DuplicateExpenses
{
    /** @return list<string> */
    public function warnings(User $owner, ?MedicalExpense $expense, array $attributes, bool $checkImage = true): array
    {
        $messages = [];
        if ($checkImage && $expense?->exists) {
            $receipt = Receipt::query()->ownedBy($owner)->where('medical_expense_id', $expense->id)->first();
            $sameImage = $receipt ? Receipt::query()->ownedBy($owner)
                ->where('hash', $receipt->hash)->whereKeyNot($receipt->id)
                ->whereHas('medicalExpense')->count() : 0;
            if ($sameImage > 0) {
                $messages[] = '同じ画像が登録済みの記録があります（'.$sameImage.'件）。';
            }
        }

        $fields = ['family_member_id', 'medical_provider_id', 'paid_on', 'paid_amount'];
        foreach ($fields as $field) {
            if (! isset($attributes[$field])) {
                return $messages;
            }
        }

        $matches = MedicalExpense::query()->ownedBy($owner)
            ->when($expense?->exists, fn ($query) => $query->whereKeyNot($expense->id))
            ->where('family_member_id', $attributes['family_member_id'])
            ->where('medical_provider_id', $attributes['medical_provider_id'])
            ->where('paid_on', $attributes['paid_on'])
            ->where('paid_amount', $attributes['paid_amount'])
            ->count();
        if ($matches > 0) {
            $messages[] = '同じ家族・医療機関・日付・金額の記録が既にあります（'.$matches.'件）。';
        }

        return $messages;
    }
}
