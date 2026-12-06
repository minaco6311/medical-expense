<x-layout :title="$expense->kind->label().'の詳細'">
    <h1>{{ $expense->kind->label() }}の詳細</h1>
    <p class="page-back"><a class="button button-back" href="{{ route('expenses.index') }}"><x-ui-icon name="arrow-left" />一覧へ戻る</a></p>
    <dl>
        <dt>状態</dt><dd>{{ $expense->status->label() }}</dd>
        <dt>家族</dt><dd><x-family-label :name="$expense->familyMember?->name ?? '未入力'" :color="$expense->familyMember?->color" /></dd>
        <dt>医療機関・交通機関</dt><dd>{{ $expense->medicalProvider?->name ?? '未入力' }}</dd>
        <dt>支払日</dt><dd>{{ $expense->paid_on?->format('Y年n月j日') ?? '未入力' }}</dd>
        <dt>支払額</dt><dd>{{ $expense->paid_amount === null ? '未入力' : number_format($expense->paid_amount).'円' }}</dd>
        <dt>控除対象額</dt><dd>{{ $expense->excluded ? '対象外（0円）' : ($expense->eligible_amount === null ? '未入力' : number_format($expense->eligible_amount).'円') }}</dd>
        <dt>区分</dt><dd>{{ $expense->categories ? implode('、', $expense->categoryLabels()) : '未選択' }}</dd>
        @if ($expense->isTransit())
            <dt>区間</dt><dd>{{ $expense->transit_route ?? '未入力' }}</dd>
            <dt>片道・往復</dt><dd>{{ $expense->transit_direction?->label() ?? '未選択' }}</dd>
        @endif
        @if (filled($expense->notes))
            <dt>備考</dt><dd class="preserve-lines">{{ $expense->notes }}</dd>
        @endif
    </dl>
    @include('expenses._receipt')
    @include('expenses._row-actions')
</x-layout>
