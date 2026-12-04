@php($selectId = $name.'-select')
<div data-master-select data-candidates-url="{{ $candidatesUrl }}">
    <label for="{{ $selectId }}">{{ $resolvedLabel }}{{ $required ? '（必須）' : '' }}</label>
    <input type="search" data-master-search maxlength="100" autocomplete="off"
           aria-label="{{ $resolvedLabel }}を名前で絞り込む" placeholder="名前で絞り込む">
    <select id="{{ $selectId }}" name="{{ $name }}" @required($required)>
        <option value="">選択してください</option>
        @foreach ($options as $option)
            <option value="{{ $option->getKey() }}" @selected($option->getKey() === $selectedId)>
                {{ $option->name }}{{ $option->isArchived() ? '（アーカイブ済み）' : '' }}
            </option>
        @endforeach
    </select>
    <p data-master-error role="status" hidden></p>
</div>
