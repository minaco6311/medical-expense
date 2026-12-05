{{-- バックアップの作成と復元の入口。$supported: このアカウントがバックアップに対応しているか --}}
<x-layout title="バックアップ">
    <h1>バックアップと復元</h1>

    @if ($errors->any())
        <div role="alert">
            <ul>
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (! $supported)
        <p role="alert">このアカウントはバックアップに対応していません。Google アカウントでログインしてください。</p>
    @else
        <section class="app-panel" aria-labelledby="backup-create">
            <h2 id="backup-create">バックアップを作成する</h2>
            <p>全年度の記録（確定・下書き・ゴミ箱）、年度の申告済み設定、家族・医療機関、補填と配賦、領収書の画像を、パスワードで暗号化した 1 つのファイル（ZIP）にまとめます。</p>
            <p>パスワードはこのアプリに保存されません。忘れると復元できませんので、安全な場所に控えてください。</p>
            <form class="compact-fields" method="POST" data-download action="{{ route('backup.download') }}" autocomplete="off">
                @csrf
                <p><label>パスワード（{{ config('backup.min_password_length') }}文字以上） <input type="password" name="backup_password" required minlength="{{ config('backup.min_password_length') }}" maxlength="200" autocomplete="new-password"></label></p>
                <p><label>パスワード（確認） <input type="password" name="backup_password_confirmation" required maxlength="200" autocomplete="new-password"></label></p>
                <button type="submit">暗号化バックアップをダウンロード</button>
            </form>
        </section>

        <section class="app-panel" aria-labelledby="backup-restore">
            <h2 id="backup-restore">バックアップから復元する</h2>
            <p>復元できるのは、同じアカウントで作成したバックアップだけです。まず内容を検証し、追加される件数と既存データとの競合を確認してから実行します。既存のデータは上書きしません。</p>
            <form class="compact-fields" method="POST" action="{{ route('backup.preview') }}" enctype="multipart/form-data" autocomplete="off">
                @csrf
                <p><label>バックアップファイル（.zip） <input type="file" name="backup_file" accept=".zip,application/zip" required></label></p>
                <p><label>パスワード <input type="password" name="backup_password" required maxlength="200" autocomplete="off"></label></p>
                <button type="submit">内容を検証して確認する</button>
            </form>
        </section>
    @endif
</x-layout>
