@php($currentType = old('type', $record->type?->value))
<div>
    <label for="type">種別（必須）</label>
    <select id="type" name="type" required>
        @foreach (\App\Enums\MedicalProviderType::options() as $value => $typeLabel)
            <option value="{{ $value }}" @selected($currentType === $value)>{{ $typeLabel }}</option>
        @endforeach
    </select>
</div>
