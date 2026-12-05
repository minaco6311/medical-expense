@props(['title' => null, 'reportYear' => null])
@php
    $inList = request()->routeIs('expenses.*') && ! request()->routeIs('expenses.create', 'expenses.trash');
    $inCreate = request()->routeIs('new', 'expenses.create', 'drafts.*');
    $inExcel = request()->routeIs('summary.export', 'summary.export.download');
    $inSettings = request()->routeIs('settings', 'family-members.*', 'medical-providers.*', 'years.*', 'backup.*', 'compensations.*', 'expenses.trash');
@endphp
<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <meta name="color-scheme" content="light dark">
    <meta name="theme-color" content="#50759E">
    <meta name="auth-state" content="{{ auth()->check() ? '1' : '0' }}">
    @if (session('session_ended'))
        <meta name="session-ended" content="1">
    @endif
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" href="/icons/medical-icon-192.png" type="image/png">
    <link rel="apple-touch-icon" href="/icons/medical-icon-192.png">
    <title>{{ $title ? $title.' | ' : '' }}{{ config('app.name') }}</title>
    @vite('resources/js/app.js')
</head>
<body>
    <a class="skip-link" href="#main">本文へ移動</a>
    <header class="app-header">
        <div class="app-header-inner">
            <a class="app-brand" href="{{ route('home') }}">医療費集計ノート<span class="app-brand-detail">（医療費控除用）</span></a>
            @auth
                <span class="app-user">{{ auth()->user()->name }} さん</span>
            @endauth
        </div>
    </header>
    @auth
        <nav class="app-nav" aria-label="メインメニュー">
            <ul>
                <li><a href="{{ route('home', $reportYear ? ['year' => $reportYear] : []) }}" @if (request()->routeIs('home')) aria-current="page" @endif><span class="nav-glyph" aria-hidden="true">⌂</span>ホーム</a></li>
                <li><a href="{{ route('expenses.index') }}" @if ($inList) aria-current="page" @endif><span class="nav-glyph" aria-hidden="true">☰</span>一覧</a></li>
                <li class="nav-create-wrap"><a class="nav-create" href="{{ route('new') }}" aria-label="＋登録" @if ($inCreate) aria-current="page" @endif><span class="nav-glyph" aria-hidden="true">＋</span>登録</a></li>
                <li><a href="{{ route('summary.index', $reportYear ? ['year' => $reportYear] : []) }}" @if (request()->routeIs('summary.index')) aria-current="page" @endif><span class="nav-glyph" aria-hidden="true">▥</span>集計</a></li>
                <li><a class="nav-excel" href="{{ route('summary.export', $reportYear ? ['year' => $reportYear] : []) }}" @if ($inExcel) aria-current="page" @endif><x-excel-icon />Excel出力</a></li>
                <li><a href="{{ route('settings') }}" @if ($inSettings) aria-current="page" @endif><span class="nav-glyph" aria-hidden="true">⚙</span>設定</a></li>
            </ul>
        </nav>
    @endauth

    <main id="main" class="app-main" tabindex="-1">
        <div id="live-status" class="live-region" role="status" aria-live="polite"></div>
        <div id="live-alert" class="live-region" role="alert"></div>
        @if (session('status'))
            <p role="status">{{ session('status') }}</p>
        @endif

        {{ $slot }}
    </main>
</body>
</html>
