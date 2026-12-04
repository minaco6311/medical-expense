<?php

namespace App\View\Components;

use App\Models\FamilyMember;
use App\Models\MedicalProvider;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\Component;
use InvalidArgumentException;

/**
 * 家族・医療機関を選ぶ検索付きセレクト。後続の記録フォームで使う。
 *
 *   <x-master-select kind="family" name="family_member_id" :selected="$record?->family_member_id" />
 *
 * - 選択肢はログインユーザーの分のみ（他人の ID を selected に渡しても表示しない）。
 * - 既定は有効なものだけ。selected がアーカイブ済みでも、過去記録の表示・編集のため選択肢に残す。
 * - 送信値の検証は App\Rules\OwnedRecord で行う。
 */
final class MasterSelect extends Component
{
    private const KINDS = [
        'family' => [FamilyMember::class, 'family-members', '家族'],
        'provider' => [MedicalProvider::class, 'medical-providers', '医療機関'],
    ];

    /** @var Collection<int, FamilyMember|MedicalProvider> */
    public Collection $options;

    public string $candidatesUrl;

    public string $resolvedLabel;

    public ?int $selectedId;

    public function __construct(
        public string $kind,
        public string $name,
        int|string|null $selected = null,
        ?string $label = null,
        public bool $required = false,
    ) {
        [$modelClass, $prefix, $defaultLabel] = self::KINDS[$kind]
            ?? throw new InvalidArgumentException("Unknown kind: {$kind}");

        $this->selectedId = is_int($selected) || (is_string($selected) && ctype_digit($selected)) ? (int) $selected : null;
        $this->resolvedLabel = $label ?? $defaultLabel;
        $this->candidatesUrl = route($prefix.'.candidates');

        $user = Auth::user();
        $this->options = $user === null
            ? new Collection
            : $modelClass::query()->ownedBy($user)->selectable($this->selectedId)->searchName(null)->get();
    }

    public function render(): View
    {
        return view('components.master-select');
    }
}
