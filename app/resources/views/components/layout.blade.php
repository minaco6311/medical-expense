@props(['title' => null])
<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title ? $title.' | ' : '' }}{{ config('app.name') }}</title>
    @vite('resources/js/app.js')
</head>
<body>
    <header>
        <p><a href="{{ route('home') }}">{{ config('app.name') }}</a></p>
        @auth
            <nav aria-label="メインメニュー">
                <ul>
                    <li><a href="{{ route('home') }}" @if (request()->routeIs('home')) aria-current="page" @endif>ホーム</a></li>
                    <li><a href="{{ route('summary.index') }}" @if (request()->routeIs('summary.*')) aria-current="page" @endif>集計</a></li>
                    <li><a href="{{ route('expenses.index') }}" @if (request()->routeIs('expenses.*')) aria-current="page" @endif>医療費・交通費</a></li>
                    <li><a href="{{ route('drafts.index') }}" @if (request()->routeIs('drafts.*')) aria-current="page" @endif>領収書の取り込み</a></li>
                    <li><a href="{{ route('compensations.index') }}" @if (request()->routeIs('compensations.*')) aria-current="page" @endif>補填</a></li>
                    <li><a href="{{ route('years.index') }}" @if (request()->routeIs('years.*')) aria-current="page" @endif>年度</a></li>
                    <li><a href="{{ route('backup.index') }}" @if (request()->routeIs('backup.*')) aria-current="page" @endif>バックアップ</a></li>
                    <li><a href="{{ route('family-members.index') }}" @if (request()->routeIs('family-members.*')) aria-current="page" @endif>家族</a></li>
                    <li><a href="{{ route('medical-providers.index') }}" @if (request()->routeIs('medical-providers.*')) aria-current="page" @endif>医療機関</a></li>
                </ul>
            </nav>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <span>{{ auth()->user()->name }} さん</span>
                <button type="submit">ログアウト</button>
            </form>
        @endauth
    </header>

    <main>
        @if (session('status'))
            <p role="status">{{ session('status') }}</p>
        @endif

        {{ $slot }}
    </main>
</body>
</html>
