@php
    use App\Models\FamilyMember;

    $existing = FamilyMember::displayColor($record->color);
    $previous = old('color', $existing);
    $selected = (is_string($previous) ? FamilyMember::displayColor($previous) : null) ?? $existing ?? FamilyMember::DEFAULT_COLOR;
@endphp
<fieldset class="family-color-picker">
    <legend>表示色（必須）</legend>
    <div class="family-color-picker__options">
        @foreach (FamilyMember::PALETTE as $code => $name)
            <label class="family-color-option">
                <input class="visually-hidden" type="radio" name="color" value="{{ $code }}" @checked($selected === $code) required>
                <span class="family-color-option__dot" style="--family-color: {{ $code }}" aria-hidden="true">✓</span>
                <span>{{ $name }}</span>
            </label>
        @endforeach
    </div>
    @if ($record->exists && $existing && ! isset(FamilyMember::PALETTE[$existing]))
        <label class="family-color-option family-color-option--existing">
            <input class="visually-hidden" type="radio" name="color" value="{{ $existing }}" @checked(! isset(FamilyMember::PALETTE[$selected])) required>
            <span class="family-color-option__dot" style="--family-color: {{ $existing }}" aria-hidden="true">✓</span>
            <span>現在の表示色を使う</span>
        </label>
    @endif
</fieldset>
