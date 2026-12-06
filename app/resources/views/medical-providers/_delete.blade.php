{{-- 医療機関の削除。$record（usage_count 付き）。記録で使われていない場合だけ削除でき、使用中はアーカイブを案内する。 --}}
@php($used = (int) ($record->usage_count ?? 0))
@if ($used === 0)
    <details class="master-delete" @if ($errors->has('confirm_delete') && (int) old('record_id') === $record->id) open @endif>
        <summary class="button button-danger-outline"><x-ui-icon name="trash" />削除</summary>
        <form method="POST" action="{{ route('medical-providers.destroy', $record) }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="record_id" value="{{ $record->id }}">
            <p>削除した医療機関は元に戻せません。</p>
            <p><label><input type="checkbox" name="confirm_delete" value="1" required> 「{{ $record->name }}」を削除する</label></p>
            <button type="submit" class="button-danger"><x-ui-icon name="trash" />削除する</button>
        </form>
    </details>
@else
    <p class="master-delete-note"><small>{{ $used }}件の記録で使用中のため削除できません。使わない場合はアーカイブしてください。</small></p>
@endif
