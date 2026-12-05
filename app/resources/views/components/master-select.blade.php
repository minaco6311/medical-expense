@php($selectId = $name.'-select')
<div data-master-select data-candidates-url="{{ $candidatesUrl }}">
    <label for="{{ $selectId }}">{{ $resolvedLabel }}{{ $required ? '（必須）' : '' }}</label>
    <input type="search" data-master-search maxlength="100" autocomplete="off"
           aria-label="{{ $resolvedLabel }}を名前で絞り込む" placeholder="名前で絞り込む">
    <div class="family-select-control">
    <select id="{{ $selectId }}" name="{{ $name }}" @required($required)
            @if ($kind === 'family') data-family-select="{{ $selectId }}-color" @endif>
        <option value="">選択してください</option>
        @foreach ($options as $option)
            <option value="{{ $option->getKey() }}" @selected($option->getKey() === $selectedId)
                    @if ($kind === 'family') data-family-color="{{ \App\Models\FamilyMember::displayColor($option->color) }}" @endif>
                {{ $option->name }}{{ $option->isArchived() ? '（アーカイブ済み）' : '' }}
            </option>
        @endforeach
    </select>
    @if ($kind === 'family')
        <span id="{{ $selectId }}-color" class="family-color-dot" aria-hidden="true" hidden></span>
    @endif
    </div>
    <p data-master-error role="status" hidden></p>
</div>
