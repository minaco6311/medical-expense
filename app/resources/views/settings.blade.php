<x-layout title="設定">
    <h1>設定</h1>

    <section class="app-panel" aria-labelledby="settings-data">
        <h2 id="settings-data">登録データ</h2>
        <ul class="card-grid">
            <li><a class="action-card" href="{{ route('family-members.index') }}"><strong>家族</strong><span>家族の登録・編集・アーカイブ</span></a></li>
            <li><a class="action-card" href="{{ route('medical-providers.index') }}"><strong>医療機関</strong><span>病院・薬局などの登録・編集</span></a></li>
            <li><a class="action-card" href="{{ route('years.index') }}"><strong>年度</strong><span>年度の登録と申告済みの設定</span></a></li>
            <li><a class="action-card" href="{{ route('compensations.index') }}"><strong>補填</strong><span>保険給付などの登録と配賦</span></a></li>
            <li><a class="action-card" href="{{ route('expenses.trash') }}"><strong>ゴミ箱</strong><span>削除した記録の復元・完全削除</span></a></li>
            <li><a class="action-card" href="{{ route('backup.index') }}"><strong>バックアップ／復元</strong><span>暗号化ファイルの作成と復元</span></a></li>
        </ul>
    </section>

    <section class="app-panel" aria-labelledby="settings-theme">
        <h2 id="settings-theme">テーマ</h2>
        <fieldset>
            <legend>表示の明るさ（この端末に保存されます）</legend>
            <div class="theme-options">
                <label><input type="radio" name="theme-choice" value="system" checked> OSに合わせる</label>
                <label><input type="radio" name="theme-choice" value="light"> ライト</label>
                <label><input type="radio" name="theme-choice" value="dark"> ダーク</label>
            </div>
        </fieldset>
    </section>

    <section class="app-panel" aria-labelledby="settings-account">
        <h2 id="settings-account">アカウント</h2>
        <p>{{ config('app.name') }}</p>
        <p>{{ auth()->user()->name }} さんでログイン中です。</p>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit">ログアウト</button>
        </form>
    </section>
</x-layout>
