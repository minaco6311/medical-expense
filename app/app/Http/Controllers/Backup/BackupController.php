<?php

namespace App\Http\Controllers\Backup;

use App\Models\User;
use App\Services\Backup\BackupException;
use App\Services\Backup\BackupExporter;
use App\Services\Backup\BackupIdentity;
use App\Services\Backup\BackupPlanner;
use App\Services\Backup\BackupRestorer;
use App\Services\Backup\BackupStaging;
use App\Services\Backup\BackupTemp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * 暗号化バックアップの作成（ダウンロード）と、同じアカウントへの復元（プレビュー → 確認操作）。
 *
 * - パスワードは入力されたリクエストの間だけ使い、保存・ログ・セッション・フラッシュには入れない。
 * - 失敗時の画面には BackupException の固定文だけを出す（他の例外の内容は出さない）。
 * - 確認待ちの状態（トークン・SHA-256・計画の指紋・期限）はこのクライアントのセッションにだけ置く。
 */
final class BackupController
{
    private const SESSION = 'backup.restore';

    public function __construct(
        private readonly BackupExporter $exporter,
        private readonly BackupRestorer $restorer,
        private readonly BackupStaging $staging,
    ) {}

    public function index(Request $request): View
    {
        return view('backup.index', ['supported' => $this->supported($request->user())]);
    }

    public function download(Request $request): StreamedResponse|RedirectResponse
    {
        $min = (int) config('backup.min_password_length');
        $request->validate([
            'backup_password' => ['required', 'string', 'min:'.$min, 'max:200', 'confirmed'],
        ], [
            'backup_password.required' => 'バックアップ用のパスワードを入力してください。',
            'backup_password.min' => "パスワードは{$min}文字以上にしてください。",
            'backup_password.max' => 'パスワードは200文字以内にしてください。',
            'backup_password.confirmed' => '確認用のパスワードが一致しません。',
        ]);

        try {
            $made = $this->exporter->export($request->user(), (string) $request->input('backup_password'));
        } catch (Throwable $e) {
            return $this->fail($e, 'バックアップを作成できませんでした。');
        }

        $temp = $made['temp'];
        $path = $made['path'];

        return response()->streamDownload(function () use ($temp, $path): void {
            try {
                $handle = fopen($path, 'rb');
                if (is_resource($handle)) {
                    fpassthru($handle);
                    fclose($handle);
                }
            } finally {
                $temp->remove();
            }
        }, $made['filename'], [
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) filesize($path),
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function preview(Request $request): View|RedirectResponse
    {
        $maxKb = max(1, intdiv((int) config('backup.max_archive_bytes'), 1024));
        $request->validate([
            'backup_file' => ['required', 'file', 'max:'.$maxKb],
            'backup_password' => ['required', 'string', 'max:200'],
        ], [
            'backup_file.required' => 'バックアップファイルを選んでください。',
            'backup_file.file' => 'バックアップファイルを受け取れませんでした。',
            'backup_file.max' => 'バックアップファイルが大きすぎます。',
            'backup_password.required' => 'バックアップ用のパスワードを入力してください。',
            'backup_password.max' => 'パスワードは200文字以内にしてください。',
        ]);

        $owner = $request->user();
        $upload = $request->file('backup_file');
        $temp = null;

        try {
            $temp = BackupTemp::create();
            $path = $temp->path('zip');
            $real = $upload?->getRealPath();
            if ($real === false || $real === null || ! @copy($real, $path)) {
                throw BackupException::unreadable();
            }

            $plan = $this->restorer->preview($owner, $path, (string) $request->input('backup_password'));
            $staged = $this->staging->put($owner, $path);
        } catch (Throwable $e) {
            return $this->fail($e, 'バックアップを検証できませんでした。');
        } finally {
            $temp?->remove();
        }

        // 同じクライアントのセッションにだけ「確認済みの内容」を結び付ける（パスワードは含めない）。
        $this->forgetPending($request, $owner);
        $request->session()->put(self::SESSION, [
            'token' => $staged['token'],
            'sha256' => $staged['sha256'],
            'expires_at' => $staged['expires_at'],
            'fingerprint' => $plan['fingerprint'],
            'digest' => BackupIdentity::digest($owner),
        ]);

        return view('backup.preview', [
            'plan' => $plan,
            'labels' => BackupPlanner::LABELS,
            'token' => $staged['token'],
            'expiresAt' => $staged['expires_at'],
        ]);
    }

    public function restore(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => ['required', 'string', 'size:32'],
            'backup_password' => ['required', 'string', 'max:200'],
        ], [
            'backup_password.required' => '復元するにはバックアップ用のパスワードをもう一度入力してください。',
        ]);

        if ($request->input('confirm') !== '1') {
            return redirect()->route('backup.index')->withErrors(['backup' => '復元内容を確認したことにチェックしてください。確認からやり直してください。']);
        }

        $owner = $request->user();
        $pending = $request->session()->pull(self::SESSION);
        $token = (string) $request->input('token');

        $temp = null;
        try {
            if (! is_array($pending) || ! hash_equals((string) ($pending['token'] ?? ''), $token)
                || (int) ($pending['expires_at'] ?? 0) < time()
                || ! hash_equals((string) ($pending['digest'] ?? ''), BackupIdentity::digest($owner))) {
                throw BackupException::expired();
            }

            $temp = BackupTemp::create();
            $path = $this->staging->fetch($owner, $token, (string) $pending['sha256'], $temp);

            $added = $this->restorer->restore(
                $owner,
                $path,
                (string) $request->input('backup_password'),
                (string) $pending['fingerprint'],
                $request->input('confirm_filed') === '1',
            );
        } catch (Throwable $e) {
            return $this->fail($e, '復元できませんでした。');
        } finally {
            $temp?->remove();
            if (is_array($pending) && is_string($pending['token'] ?? null)) {
                $this->staging->forget($owner, $pending['token']);
            }
        }

        $total = array_sum($added);

        return redirect()->route('backup.index')->with('status', "バックアップから復元しました（追加 {$total} 件）。既存のデータは変更していません。");
    }

    public function cancel(Request $request): RedirectResponse
    {
        $this->forgetPending($request, $request->user());

        return redirect()->route('backup.index')->with('status', '復元を取りやめました。');
    }

    private function supported(User $user): bool
    {
        try {
            BackupIdentity::of($user);

            return true;
        } catch (BackupException) {
            return false;
        }
    }

    private function forgetPending(Request $request, User $owner): void
    {
        $pending = $request->session()->pull(self::SESSION);
        if (is_array($pending) && is_string($pending['token'] ?? null)) {
            $this->staging->forget($owner, $pending['token']);
        }
    }

    /** 利用者に見せるのは固定文だけ。BackupException 以外は内容を出さず、ログにも詳細を残さない。 */
    private function fail(Throwable $e, string $fallback): RedirectResponse
    {
        if (! $e instanceof BackupException) {
            Log::warning('Backup operation failed.');
        }

        return redirect()->route('backup.index')->withErrors([
            'backup' => $e instanceof BackupException ? $e->getMessage() : $fallback.'もう一度お試しください。',
        ]);
    }
}
