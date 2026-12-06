{{-- 年度の一覧と申告済みの設定。$years, $summaries(年 => count/drafts) --}}
<x-layout title="年度">
    <h1>年度</h1>

    <p>申告済みにした年度の記録は、変更・削除・復元のときに確認が必要になります。</p>

    @if ($errors->any())
        <div role="alert">
            <ul>
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (session('confirmations'))
        <div role="alert">
            <p>確認が必要な操作です。対象の年度の確認欄にチェックしてからもう一度操作してください。</p>
            <ul>
                @foreach (session('confirmations') as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form class="inline-actions" method="POST" action="{{ route('years.store') }}">
        @csrf
        <label>年（西暦） <input type="number" name="year" min="1000" max="9999" required value="{{ is_scalar(old('year')) ? old('year') : '' }}"></label>
        <button type="submit">年度を登録</button>
    </form>

    @if ($years->isEmpty())
        <p>登録されている年度はありません。</p>
    @else
        <table class="mobile-record-table" data-fit-table role="table">
            <thead role="rowgroup">
                <tr role="row">
                    <th role="columnheader" scope="col">年</th>
                    <th role="columnheader" scope="col">記録数</th>
                    <th role="columnheader" scope="col">下書き</th>
                    <th role="columnheader" scope="col">状態</th>
                    <th role="columnheader" scope="col">操作</th>
                </tr>
            </thead>
            <tbody role="rowgroup">
                @foreach ($years as $year)
                    <tr role="row">
                        <td role="cell" class="mobile-row-heading">{{ $year->year }}年</td>
                        <td role="cell" data-label="記録数">{{ $summaries[$year->year]['count'] }}件</td>
                        <td role="cell" data-label="下書き">{{ $summaries[$year->year]['drafts'] }}件</td>
                        <td role="cell">{{ $year->isFiled() ? '申告済み（'.$year->filed_at->format('Y-m-d').'）' : '未申告' }}</td>
                        <td role="cell" class="mobile-row-wide">
                            <div class="inline-actions">
                                <a href="{{ route('expenses.index', ['year' => $year->year]) }}">この年の記録</a>
                                @if ($year->isFiled())
                                    <form method="POST" action="{{ route('years.reopen', $year->year) }}">
                                        @csrf
                                        <label><input type="checkbox" name="confirm[reopen]" value="1" required> 申告済みを解除することを確認しました</label>
                                        <button type="submit" class="button-secondary">申告済みを解除</button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route('years.file', $year->year) }}">
                                        @csrf
                                        @if ($summaries[$year->year]['drafts'] > 0)
                                            <label><input type="checkbox" name="confirm[drafts]" value="1"> 下書きが残っていることを確認しました</label>
                                        @endif
                                        <button type="submit">申告済みにする</button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</x-layout>
