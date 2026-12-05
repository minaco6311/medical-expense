<x-layout title="ログイン">
    <section class="app-panel login-panel" aria-labelledby="login-heading">
    <h1 id="login-heading">ログイン</h1>
    <p>{{ config('app.name') }}</p>
    <p>登録した医療費と領収書は、ログインした本人だけが閲覧できます。</p>

    @if ($errors->any())
        <div role="alert">
            <ul>
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('auth.google.redirect') }}">
        @csrf
        <button type="submit">Googleでログイン</button>
    </form>

    @if ($demoAccounts !== [])
        <section>
            <h2>デモログイン（開発・テスト専用）</h2>
            <p>合成データのみを扱う固定アカウントです。</p>
            @foreach ($demoAccounts as $key => $account)
                <form method="POST" action="{{ route('demo.login') }}">
                    @csrf
                    <input type="hidden" name="account" value="{{ $key }}">
                    <button type="submit">{{ $account['name'] }}でログイン</button>
                </form>
            @endforeach
        </section>
    @endif
    </section>
</x-layout>
