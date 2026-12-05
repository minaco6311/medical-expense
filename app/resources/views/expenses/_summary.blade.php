{{-- 一覧・ゴミ箱の 1 行。$expense（familyMember / medicalProvider は eager load 済み） --}}
<td>{{ $expense->paid_on?->format('Y-m-d') ?? '（未入力）' }}</td>
<td>{{ $expense->kind->label() }}</td>
<td><x-family-label :name="$expense->familyMember?->name ?? '（未入力）'" :color="$expense->familyMember?->color" /></td>
<td>
    {{ $expense->medicalProvider?->name ?? '（未入力）' }}
    @if ($expense->isTransit())
        <br><small>{{ $expense->transit_route }}{{ $expense->transit_direction ? '（'.$expense->transit_direction->label().'）' : '' }}</small>
    @endif
</td>
<td>{{ $expense->paid_amount !== null ? number_format($expense->paid_amount).'円' : '（未入力）' }}</td>
<td>
    @if ($expense->excluded)
        対象外
    @else
        {{ $expense->eligible_amount !== null ? number_format($expense->eligible_amount).'円' : '（未入力）' }}
    @endif
</td>
<td>{{ $expense->categories ? implode('・', $expense->categoryLabels()) : '—' }}</td>
<td>{{ $expense->status->label() }}</td>
