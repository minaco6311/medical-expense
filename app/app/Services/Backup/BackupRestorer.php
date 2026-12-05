<?php

namespace App\Services\Backup;

use App\Models\CalendarYear;
use App\Models\Compensation;
use App\Models\CompensationAllocation;
use App\Models\ExcelExport;
use App\Models\FamilyMember;
use App\Models\MedicalExpense;
use App\Models\MedicalProvider;
use App\Models\Receipt;
use App\Models\ReceiptDraft;
use App\Models\User;
use App\Services\Expenses\ExpenseRecorder;
use App\Services\Receipts\ProcessedImage;
use App\Services\Receipts\ReceiptPurger;
use App\Services\Receipts\ReceiptStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * バックアップの検証・プレビュー・復元。
 *
 * - 復元できるのは、バックアップを作成したアカウント（安定した本人識別子が一致）だけ。
 * - 検証はすべて読み取りだけ（ZIP は任意パスへ展開しない）。画像の保存先はサーバーが新しく生成するキーのみで、
 *   バックアップに含まれるパスは使わない。
 * - 実行は ReceiptService と同じ順序: 先に画像を private ストレージへ書き、所有者ロック付きトランザクションで
 *   行を作る。DB が失敗したら（ロールバック後に）書いた画像を回収する。
 * - 既存データは上書きしない。内容が違うもの（競合）が 1 件でもあれば何も書かない。
 */
final class BackupRestorer
{
    public function __construct(
        private readonly BackupPlanner $planner,
        private readonly ExpenseRecorder $recorder,
        private readonly ReceiptStorage $storage,
        private readonly ReceiptPurger $purger,
    ) {}

    /**
     * 復元せずに内容を検証し、件数と競合の計画を返す。
     *
     * @return array<string, mixed> BackupPlanner::plan の結果
     */
    public function preview(User $owner, string $path, string $password): array
    {
        [$archive, , $plan] = $this->inspect($owner, $path, $password);
        $archive->close();

        return $plan;
    }

    /**
     * @return array<string, int> 種類ごとに追加した件数
     *
     * @throws BackupException
     */
    public function restore(User $owner, string $path, string $password, string $expectedFingerprint, bool $confirmedFiled): array
    {
        [$archive, $payload, $plan] = $this->inspect($owner, $path, $password);

        $keys = [];
        try {
            if (! hash_equals($expectedFingerprint, $plan['fingerprint'])) {
                throw BackupException::changed();
            }
            if ($plan['conflict_total'] > 0) {
                throw BackupException::conflicts();
            }
            if ($plan['filed_years'] !== [] && ! $confirmedFiled) {
                throw BackupException::filedYears($plan['filed_years']);
            }

            $stored = [];
            foreach ($plan['new']['receipts'] as $receipt) {
                $image = new ProcessedImage(
                    (string) $receipt['mime'],
                    ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$receipt['mime']],
                    $archive->file($receipt['full_entry']),
                    $archive->file($receipt['preview_entry']),
                    $receipt['width'],
                    $receipt['height'],
                );
                BackupImages::inspectFull($image->fullBytes, $receipt);
                BackupImages::inspectPreview($image->previewBytes);

                $stored[$receipt['uuid']] = $this->storage->store($owner->getKey(), $image);
                array_push($keys, ...array_values($stored[$receipt['uuid']]));
            }

            $manifestDigest = $archive->manifest()['data']['sha256'];

            return DB::transaction(function () use ($owner, $payload, $plan, $stored, $manifestDigest): array {
                $this->recorder->lockOwner($owner);

                // ロック後の現在のデータで計画を作り直し、確認した内容と同じときだけ書く。
                $fresh = $this->planner->plan($payload, BackupSnapshot::capture($owner), $manifestDigest);
                if (! hash_equals($plan['fingerprint'], $fresh['fingerprint']) || $fresh['conflict_total'] > 0) {
                    throw BackupException::changed();
                }

                return $this->write($owner, $fresh['new'], $stored);
            });
        } catch (Throwable $e) {
            if ($keys !== []) {
                $this->purger->discardOrphans($owner->getKey(), $keys);
            }

            throw $e instanceof BackupException ? $e : BackupException::failed();
        } finally {
            $archive->close();
        }
    }

    /** @return array{0: BackupArchive, 1: array<string, list<array<string, mixed>>>, 2: array<string, mixed>} */
    private function inspect(User $owner, string $path, string $password): array
    {
        $digest = BackupIdentity::digest($owner);
        $archive = BackupArchive::open($path, $password);

        try {
            $manifest = $archive->manifest();
            if (! hash_equals($digest, $manifest['subject'])) {
                throw BackupException::foreignOwner();
            }

            $payload = BackupPayload::validate($archive->data());

            $counts = $manifest['counts'];
            ksort($counts);
            $expectedCounts = array_map('count', $payload);
            ksort($expectedCounts);
            if ($counts !== $expectedCounts) {
                throw BackupException::invalid();
            }

            $entries = [];
            foreach ($payload['receipts'] as $receipt) {
                $full = $manifest['files'][$receipt['full_entry']] ?? null;
                $preview = $manifest['files'][$receipt['preview_entry']] ?? null;
                if ($full === null || $preview === null
                    || $full['size'] !== $receipt['size'] || ! hash_equals($full['sha256'], $receipt['hash'])
                    || $preview['size'] !== $receipt['preview_size'] || ! hash_equals($preview['sha256'], $receipt['preview_hash'])) {
                    throw BackupException::invalid();
                }
                array_push($entries, $receipt['full_entry'], $receipt['preview_entry']);

                BackupImages::inspectFull($archive->file($receipt['full_entry']), $receipt);
                BackupImages::inspectPreview($archive->file($receipt['preview_entry']));
            }
            $declared = array_keys($manifest['files']);
            sort($entries);
            sort($declared);
            if ($entries !== $declared) {
                throw BackupException::invalid();
            }

            $plan = $this->planner->plan($payload, BackupSnapshot::capture($owner), $manifest['data']['sha256']);
        } catch (Throwable $e) {
            $archive->close();

            throw $e instanceof BackupException ? $e : BackupException::invalid();
        }

        return [$archive, $payload, $plan];
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $new
     * @param  array<string, array{storage_key: string, preview_key: string}>  $stored  領収書 uuid => 保存したキー
     * @return array<string, int>
     */
    private function write(User $owner, array $new, array $stored): array
    {
        $ownerId = $owner->getKey();
        $now = now()->format('Y-m-d H:i:s');

        $save = static function (Model $model, array $attributes) use ($ownerId): Model {
            $model->forceFill(['owner_id' => $ownerId] + $attributes)->save();

            return $model;
        };

        $ids = [
            'family_members' => DB::table('family_members')->where('owner_id', $ownerId)->pluck('id', 'uuid')->all(),
            'medical_providers' => DB::table('medical_providers')->where('owner_id', $ownerId)->pluck('id', 'uuid')->all(),
            'expenses' => DB::table('medical_expenses')->where('owner_id', $ownerId)->pluck('id', 'uuid')->all(),
            'compensations' => DB::table('compensations')->where('owner_id', $ownerId)->pluck('id', 'uuid')->all(),
        ];

        foreach ($new['years'] as $r) {
            $save(new CalendarYear, ['year' => $r['year'], 'filed_at' => $r['filed_at'], 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach ($new['family_members'] as $r) {
            $model = $save(new FamilyMember, [
                'uuid' => $r['uuid'], 'name' => $r['name'], 'excel_name' => $r['excel_name'], 'color' => $r['color'],
                'archived_at' => $r['archived_at'], 'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
            ]);
            $ids['family_members'][$r['uuid']] = $model->getKey();
        }

        foreach ($new['medical_providers'] as $r) {
            $model = $save(new MedicalProvider, [
                'uuid' => $r['uuid'], 'name' => $r['name'], 'excel_name' => $r['excel_name'], 'type' => $r['type'],
                'archived_at' => $r['archived_at'], 'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
            ]);
            $ids['medical_providers'][$r['uuid']] = $model->getKey();
        }

        foreach ($new['expenses'] as $r) {
            $model = $save(new MedicalExpense, [
                'uuid' => $r['uuid'],
                'family_member_id' => $r['family_member_uuid'] === null ? null : $ids['family_members'][$r['family_member_uuid']],
                'medical_provider_id' => $r['medical_provider_uuid'] === null ? null : $ids['medical_providers'][$r['medical_provider_uuid']],
                'paid_on' => $r['paid_on'], 'paid_amount' => $r['paid_amount'], 'eligible_amount' => $r['eligible_amount'],
                'excluded' => $r['excluded'], 'categories' => $r['categories'], 'notes' => $r['notes'], 'kind' => $r['kind'],
                'transit_route' => $r['transit_route'], 'transit_direction' => $r['transit_direction'], 'status' => $r['status'],
                'request_id' => $r['request_id'], 'deleted_at' => $r['deleted_at'],
                'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
            ]);
            $ids['expenses'][$r['uuid']] = $model->getKey();
        }

        foreach ($new['receipts'] as $r) {
            $save(new Receipt, [
                'medical_expense_id' => $ids['expenses'][$r['expense_uuid']], 'uuid' => $r['uuid'], 'mime' => $r['mime'],
                'size' => $r['size'], 'width' => $r['width'], 'height' => $r['height'], 'hash' => $r['hash'],
                'storage_key' => $stored[$r['uuid']]['storage_key'], 'preview_key' => $stored[$r['uuid']]['preview_key'],
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach ($new['drafts'] as $r) {
            $save(new ReceiptDraft, [
                'medical_expense_id' => $ids['expenses'][$r['expense_uuid']], 'operation_id' => $r['operation_id'], 'ordinal' => $r['ordinal'],
                // 処理中の状態は引き継がない（担当者がいないため、読み取り待ちに戻す）。
                'state' => $r['state'] === 'processing' ? 'pending' : $r['state'],
                'receipt_uuid' => $r['receipt_uuid'], 'candidates' => $r['candidates'], 'failure_code' => $r['failure_code'],
                'attempts' => $r['attempts'], 'processed_at' => $r['processed_at'], 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach ($new['compensations'] as $r) {
            $model = $save(new Compensation, [
                'uuid' => $r['uuid'], 'target_year' => $r['target_year'], 'kind' => $r['kind'], 'amount' => $r['amount'],
                'notes' => $r['notes'], 'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
            ]);
            $ids['compensations'][$r['uuid']] = $model->getKey();
        }

        foreach ($new['allocations'] as $r) {
            $save(new CompensationAllocation, [
                'compensation_id' => $ids['compensations'][$r['compensation_uuid']],
                'medical_expense_id' => $ids['expenses'][$r['expense_uuid']],
                'amount' => $r['amount'], 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach ($new['exports'] as $r) {
            $save(new ExcelExport, [
                'target_year' => $r['target_year'], 'mode' => $r['mode'], 'row_count' => $r['row_count'],
                'exported_at' => $r['exported_at'], 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return array_map('count', $new);
    }
}
