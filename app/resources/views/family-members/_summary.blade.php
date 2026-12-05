@php($color = \App\Models\FamilyMember::displayColor($record->color))
<span class="family-color-dot" @if ($color) style="--family-color: {{ $color }}" @endif
      role="img" aria-label="{{ \App\Models\FamilyMember::PALETTE[$color] ?? '登録済みの表示色' }}"></span>
