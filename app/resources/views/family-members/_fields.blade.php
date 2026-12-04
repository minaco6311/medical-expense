<div>
    <label for="color">表示色（必須）</label>
    <input id="color" name="color" type="color" required
           value="{{ old('color', $record->color ?? \App\Models\FamilyMember::DEFAULT_COLOR) }}">
</div>
