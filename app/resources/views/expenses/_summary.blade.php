{{-- 一覧・ゴミ箱の 1 行。$expense（familyMember / medicalProvider は eager load 済み） --}}
<td role="cell" class="mobile-row-heading">{{ $expense->paid_on?->format('Y-m-d') ?? '（未入力）' }}</td>
<td role="cell">{{ $expense->kind->label() }}</td>
<td role="cell"><x-family-label :name="$expense->familyMember?->name ?? '（未入力）'" :color="$expense->familyMember?->color" /></td>
<td role="cell">
    {{ $expense->medicalProvider?->name ?? '（未入力）' }}
    @if ($expense->isTransit())
        <br><small>{{ $expense->transit_route }}{{ $expense->transit_direction ? '（'.$expense->transit_direction->label().'）' : '' }}</small>
    @endif
</td>
<td role="cell" data-label="支払額" class="mobile-row-heading">{{ $expense->paid_amount !== null ? number_format($expense->paid_amount).'円' : '（未入力）' }}</td>
<td role="cell" data-label="対象額">
    @if ($expense->excluded)
        対象外
    @else
        {{ $expense->eligible_amount !== null ? number_format($expense->eligible_amount).'円' : '（未入力）' }}
    @endif
</td>
<td role="cell" data-label="区分">{{ $expense->categories ? implode('・', $expense->categoryLabels()) : '—' }}</td>
<td role="cell">{{ $expense->status->label() }}</td>
