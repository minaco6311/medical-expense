<?php

namespace App\Http\Controllers\Masters;

use App\Enums\MedicalProviderType;
use App\Models\MedicalProvider;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rule;

final class MedicalProviderController extends MasterRecordController
{
    protected function modelClass(): string
    {
        return MedicalProvider::class;
    }

    protected function routePrefix(): string
    {
        return 'medical-providers';
    }

    protected function label(): string
    {
        return '医療機関';
    }

    protected function relation(User $owner): HasMany
    {
        return $owner->medicalProviders();
    }

    protected function newRecord(): Model
    {
        return new MedicalProvider(['type' => MedicalProviderType::Hospital]);
    }

    protected function extraRules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(array_keys(MedicalProviderType::options()))],
        ];
    }

    protected function extraAttributes(): array
    {
        return ['type' => '種別'];
    }

    /** @param MedicalProvider $record */
    protected function extraCandidateFields(Model $record): array
    {
        return [
            'type' => $record->type->value,
            'type_label' => $record->type->label(),
        ];
    }
}
