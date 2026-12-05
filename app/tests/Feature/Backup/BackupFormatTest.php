<?php

namespace Tests\Feature\Backup;

use App\Models\User;
use App\Services\Backup\BackupException;
use App\Services\Backup\BackupExporter;
use App\Services\Backup\BackupIdentity;
use ZipArchive;

/** 作成されるバックアップの形式（実際の AES-256 ZIP）と、不正な構造・誤パスワード・改ざんの拒否。 */
class BackupFormatTest extends BackupTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAlice();
    }

    // ---- 作成 ---------------------------------------------------------------------------------

    public function test_backup_is_a_real_aes256_zip_with_only_defined_entry_names(): void
    {
        $bytes = $this->backupBytes($this->alice);

        $path = $this->scratchFile($bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::RDONLY));

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $names[] = $stat['name'];
            $this->assertSame(ZipArchive::EM_AES_256, $stat['encryption_method'], $stat['name'].' は AES-256 で暗号化されている');
            $this->assertMatchesRegularExpression('#\A(manifest\.json|data\.json|images/full/\d{6}\.(jpg|png|webp)|images/preview/\d{6}\.jpg)\z#', $stat['name']);
        }
        $this->assertContains('manifest.json', $names);
        $this->assertContains('data.json', $names);
        $this->assertCount(2 + 3 * 2, $names, '画像 3 枚 × (全寸 + 縮小) + manifest + data');

        // パスワードなし・誤ったパスワードでは中身を読めない。
        $this->assertFalse($zip->getFromName('manifest.json'));
        $zip->setPassword('wrong-password-value');
        $this->assertFalse($zip->getFromName('manifest.json'));
        $zip->close();

        // 暗号文には、合成データの文字列も本人識別子もそのまま現れない。
        foreach (['合成花子', '合成クリニック', 'synthetic-sub-alice', 'medical-expense-backup'] as $plain) {
            $this->assertStringNotContainsString($plain, $bytes);
        }
    }

    public function test_manifest_is_versioned_and_bound_to_the_stable_subject_not_the_numeric_id(): void
    {
        $entries = $this->entries($this->backupBytes($this->alice));
        $manifest = json_decode($entries['manifest.json'], true);

        $this->assertSame('medical-expense-backup', $manifest['format']);
        $this->assertSame(1, $manifest['version']);
        $this->assertSame(BackupIdentity::digest($this->alice), $manifest['subject']);
        $this->assertNotSame(BackupIdentity::digest($this->bob), $manifest['subject']);
        $this->assertStringNotContainsString('synthetic-sub-alice', $entries['manifest.json']);

        $data = json_decode($entries['data.json'], true);
        $this->assertStringNotContainsString('"owner_id"', $entries['data.json']);
        $this->assertStringNotContainsString('"id"', $entries['data.json']);
        $this->assertStringNotContainsString('storage_key', $entries['data.json']);
        $this->assertSame(array_map('count', $data), $manifest['counts']);
    }

    public function test_backup_contains_every_year_state_and_all_images_with_matching_sha256(): void
    {
        $entries = $this->entries($this->backupBytes($this->alice));
        $data = json_decode($entries['data.json'], true);

        $this->assertCount(2, $data['years']);
        $this->assertSame([2025], array_values(array_map(fn ($y) => $y['year'], array_filter($data['years'], fn ($y) => $y['filed_at'] !== null))));
        $this->assertCount(2, $data['family_members']); // 合成花子 + アーカイブ済みの合成次郎
        $this->assertCount(1, $data['medical_providers']);
        $this->assertCount(4, $data['expenses']);
        $this->assertCount(1, array_filter($data['expenses'], fn ($e) => $e['deleted_at'] !== null), 'ゴミ箱の記録');
        $this->assertCount(1, array_filter($data['expenses'], fn ($e) => $e['status'] === 'draft'), '下書き');
        $this->assertCount(1, $data['drafts']);
        $this->assertCount(1, $data['compensations']);
        $this->assertCount(1, $data['allocations']);
        $this->assertCount(1, $data['exports']);
        $this->assertCount(3, $data['receipts']);

        foreach ($data['receipts'] as $receipt) {
            $this->assertSame($receipt['hash'], hash('sha256', $entries[$receipt['full_entry']]));
            $this->assertSame($receipt['preview_hash'], hash('sha256', $entries[$receipt['preview_entry']]));
            $this->assertNotFalse(getimagesizefromstring($entries[$receipt['full_entry']]));
        }
    }

    public function test_other_accounts_data_is_never_included(): void
    {
        $this->seedBob();

        $data = json_decode($this->entries($this->backupBytes($this->alice))['data.json'], true);

        $this->assertStringNotContainsString('合成太郎', json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertCount(4, $data['expenses']);
    }

    public function test_backup_is_refused_when_a_stored_image_does_not_match_its_record(): void
    {
        $receipt = \App\Models\Receipt::query()->where('owner_id', $this->alice->id)->firstOrFail();
        $this->disk()->put($receipt->storage_key, 'not the recorded image');

        $this->expectException(BackupException::class);
        app(BackupExporter::class)->export($this->alice, self::PW);
    }

    public function test_account_without_a_stable_identity_cannot_make_a_backup(): void
    {
        $nobody = User::create(['name' => '識別子なし', 'email' => 'no-identity@example.test']);

        $this->expectException(BackupException::class);
        app(BackupExporter::class)->export($nobody, self::PW);
    }

    public function test_synthetic_demo_account_uses_a_fixed_local_identity(): void
    {
        $demo = \App\Services\Auth\DemoAccounts::user('a');

        $this->assertSame('local-demo:a', BackupIdentity::of($demo));
        $this->assertNotSame(BackupIdentity::digest($demo), BackupIdentity::digest(\App\Services\Auth\DemoAccounts::user('b')));
        $plan = $this->previewOf($this->backupBytes($demo), $demo);
        $this->assertSame(0, $plan['conflict_total']);
    }

    public function test_export_leaves_no_temporary_files_after_removal(): void
    {
        $made = app(BackupExporter::class)->export($this->alice, self::PW);
        $this->assertFileExists($made['path']);
        $made['temp']->remove();

        $this->assertNoTempLeft();
    }

    // ---- 異常な構造 -----------------------------------------------------------------------------

    public function test_valid_backup_previews_cleanly(): void
    {
        $plan = $this->previewOf($this->backupBytes($this->alice));

        $this->assertSame(0, $plan['conflict_total']);
        $this->assertSame(0, array_sum(array_column($plan['counts'], 'new')), '同じデータがあるので追加はない');
        $this->assertSame(2, $plan['counts']['years']['same']);
    }

    public function test_identical_exports_in_the_same_second_are_preserved(): void
    {
        $history = \App\Models\ExcelExport::query()->where('owner_id', $this->alice->id)->firstOrFail();
        $history->replicate()->save();

        $archive = $this->backupBytes($this->alice);
        $preview = $this->previewOf($archive);
        $this->assertSame(['new' => 0, 'same' => 2, 'conflict' => 0], $preview['counts']['exports']);

        $history->delete();
        $preview = $this->previewOf($archive);
        $this->assertSame(['new' => 1, 'same' => 1, 'conflict' => 0], $preview['counts']['exports']);
    }

    public function test_wrong_password_is_rejected_without_echoing_it(): void
    {
        $this->assertRejected($this->backupBytes($this->alice), 'パスワードが違う', password: 'wrong-Password-12345');
    }

    public function test_unencrypted_zip_is_rejected(): void
    {
        $entries = $this->entries($this->backupBytes($this->alice));

        $this->assertRejected($this->buildZip($entries, null), '暗号化されていない');
    }

    public function test_aes128_zip_is_rejected(): void
    {
        $this->assertRejected($this->forge($this->alice, ['method' => ZipArchive::EM_AES_128]), '暗号化されていない');
    }

    public function test_not_a_zip_and_empty_files_are_rejected(): void
    {
        $this->assertRejected('this is not a zip file at all');
        $this->assertRejected("PK\x03\x04".str_repeat("\0", 40));
    }

    public function test_entry_names_outside_the_defined_forms_are_rejected(): void
    {
        foreach (['../evil.php', '/etc/passwd', 'images/full/000001.php', 'images/full/1.jpg', 'extra.txt', 'images/full/../../x.jpg', 'data.json.bak'] as $name) {
            $bytes = $this->forge($this->alice, [
                'files' => fn (array $files) => $files + [$name => 'x'],
                'keep_files' => true,
            ]);

            $this->assertRejected($bytes);
        }
    }

    public function test_duplicate_entry_names_are_rejected(): void
    {
        $bytes = $this->buildZip([
            'manifest.json' => '{}', 'data.json' => '{}',
            'images/full/000001.jpg' => str_repeat('a', 50), 'images/full/000002.jpg' => str_repeat('b', 50),
        ]);
        $duplicated = str_replace('images/full/000002.jpg', 'images/full/000001.jpg', $bytes);

        $this->assertSame(2, substr_count($duplicated, 'images/full/000001.jpg') / 2);
        $this->assertRejected($duplicated);
    }

    public function test_undeclared_and_missing_entries_are_rejected(): void
    {
        $this->assertRejected($this->forge($this->alice, [
            'files' => fn (array $f) => $f + ['images/full/000099.jpg' => $this->image()],
            'keep_files' => true,
        ]));

        $this->assertRejected($this->forge($this->alice, [
            'files' => fn (array $f) => array_slice($f, 1, null, true),
            'keep_files' => true,
        ]));

        $entries = $this->entries($this->backupBytes($this->alice));
        unset($entries['data.json']);
        $this->assertRejected($this->buildZip($entries));
    }

    public function test_limits_on_size_entry_count_total_and_compression_ratio(): void
    {
        $bytes = $this->backupBytes($this->alice);

        config(['backup.max_archive_bytes' => 100]);
        $this->assertRejected($bytes, '大きすぎ');

        config(['backup.max_archive_bytes' => 256 * 1024 * 1024, 'backup.max_entries' => 3]);
        $this->assertRejected($bytes, '大きすぎ');

        config(['backup.max_entries' => 4002, 'backup.max_total_bytes' => 1000]);
        $this->assertRejected($bytes, '大きすぎ');

        config(['backup.max_total_bytes' => 512 * 1024 * 1024, 'backup.max_data_bytes' => 500]);
        $this->assertRejected($bytes, '大きすぎ');

        // 圧縮率の異常（小さな ZIP が巨大に展開される）。
        config(['backup.max_data_bytes' => 32 * 1024 * 1024]);
        $bomb = $this->buildZip(['manifest.json' => '{}', 'data.json' => str_repeat(' ', 8 * 1024 * 1024)]);
        $this->assertLessThan(200 * 1024, strlen($bomb));
        $this->assertRejected($bomb, '大きすぎ');
    }

    public function test_actual_read_is_capped_even_when_the_declared_size_is_small_enough(): void
    {
        // 開く時点の検査（宣言サイズ）を通ったあとで上限を下げると、実際に読んだバイト数で中断される。
        $path = $this->scratchFile($this->backupBytes($this->alice));
        $archive = \App\Services\Backup\BackupArchive::open($path, self::PW);

        try {
            config(['backup.max_data_bytes' => 10]);
            $this->expectException(BackupException::class);
            $this->expectExceptionMessage('大きすぎ');
            $archive->data();
        } finally {
            $archive->close();
        }
    }

    public function test_manifest_problems_are_rejected(): void
    {
        $this->assertRejected($this->forge($this->alice, ['manifest' => function (array $m) {
            $m['version'] = 2;

            return $m;
        }]), '新しい版');

        foreach ([
            fn (array $m) => ['format' => 'other'] + $m,
            fn (array $m) => $m + ['extra' => 1],
            fn (array $m) => array_diff_key($m, ['subject' => 1]),
            fn (array $m) => ['subject' => 'not-a-hash'] + $m,
            fn (array $m) => ['version' => '1'] + $m,
        ] as $mutate) {
            $this->assertRejected($this->forge($this->alice, ['manifest' => $mutate]));
        }
    }

    public function test_backup_of_another_account_is_refused(): void
    {
        $this->seedBob();
        $bobs = $this->backupBytes($this->bob);

        $this->assertRejected($bobs, '別のアカウント', $this->alice);
        $this->assertRejected($this->backupBytes($this->alice), '別のアカウント', $this->bob);
    }

    public function test_replacing_a_subject_and_reencrypting_does_not_transfer_ownership(): void
    {
        $renamed = $this->forge($this->alice, [
            'manifest' => fn (array $m): array => array_replace($m, ['subject' => BackupIdentity::digest($this->bob)]),
            'resign' => false,
        ]);

        $this->assertRejected($renamed, '一致しません', $this->bob);
    }

    public function test_invalid_payload_shapes_are_rejected(): void
    {
        $mutations = [
            '未知のセクション' => fn (array $d) => $d + ['users' => []],
            'セクション欠落' => fn (array $d) => array_diff_key($d, ['exports' => 1]),
            '数値 ID の混入' => function (array $d) {
                $d['expenses'][0]['id'] = 5;

                return $d;
            },
            '保存先パスの混入' => function (array $d) {
                $d['receipts'][0]['storage_key'] = '../../../etc/passwd';

                return $d;
            },
            '存在しない家族の参照' => function (array $d) {
                $d['expenses'][0]['family_member_uuid'] = '00000000-0000-4000-8000-000000000000';

                return $d;
            },
            '存在しない記録への画像' => function (array $d) {
                $d['receipts'][0]['expense_uuid'] = '00000000-0000-4000-8000-000000000000';

                return $d;
            },
            '負の金額' => function (array $d) {
                $d['expenses'][0]['paid_amount'] = -1;

                return $d;
            },
            '金額が文字列' => function (array $d) {
                $d['expenses'][0]['paid_amount'] = '5000';

                return $d;
            },
            '対象額が支払額超過' => function (array $d) {
                $d['expenses'][0]['paid_amount'] = 100;
                $d['expenses'][0]['eligible_amount'] = 200;

                return $d;
            },
            '不正な区分' => function (array $d) {
                $d['expenses'][0]['categories'] = ['unknown'];

                return $d;
            },
            '不正な状態' => function (array $d) {
                $d['expenses'][0]['status'] = 'hacked';

                return $d;
            },
            '不正な日付' => function (array $d) {
                $d['expenses'][0]['paid_on'] = '2026-02-31';

                return $d;
            },
            'uuid の重複' => function (array $d) {
                $d['expenses'][1]['uuid'] = $d['expenses'][0]['uuid'];

                return $d;
            },
            '配賦が給付額を超過' => function (array $d) {
                $d['allocations'][0]['amount'] = 999_999;

                return $d;
            },
            '画像エントリ名の不一致' => function (array $d) {
                $d['receipts'][0]['full_entry'] = 'images/full/000001.exe';

                return $d;
            },
            '寸法が上限超過' => function (array $d) {
                $d['receipts'][0]['width'] = 99_999;
                $d['receipts'][0]['height'] = 99_999;

                return $d;
            },
        ];

        foreach ($mutations as $label => $mutate) {
            try {
                $this->previewOf($this->forge($this->alice, ['data' => $mutate]));
            } catch (BackupException) {
                continue;
            }
            $this->fail("受理された: {$label}");
        }

        $this->assertTrue(true);
    }

    public function test_record_count_mismatch_with_manifest_is_rejected(): void
    {
        $this->assertRejected($this->forge($this->alice, ['manifest' => function (array $m) {
            $m['counts']['expenses']++;

            return $m;
        }]));
    }

    // ---- 改ざん ---------------------------------------------------------------------------------

    public function test_flipping_a_ciphertext_byte_is_detected(): void
    {
        $bytes = $this->backupBytes($this->alice);

        foreach ([0, 1] as $which) {
            $offset = $this->ciphertextOffset($bytes, $which);
            $tampered = $bytes;
            $tampered[$offset] = chr(ord($tampered[$offset]) ^ 0x01);

            $this->assertRejected($tampered);
        }
    }

    public function test_image_replaced_with_a_different_valid_image_is_detected(): void
    {
        $other = $this->image('jpeg', 33, 33);
        $bytes = $this->forge($this->alice, [
            'files' => function (array $files) use ($other) {
                $files['images/full/000001.jpg'] = $other; // manifest は新しい中身で作り直される

                return $files;
            },
        ]);

        $this->assertRejected($bytes); // manifest は整合しているが、data.json の領収書ハッシュと一致しない
    }

    public function test_image_whose_content_type_does_not_match_the_record_is_rejected(): void
    {
        $png = $this->image('png', 80, 40);

        $bytes = $this->forge($this->alice, [
            'data' => function (array $d) use ($png) {
                foreach ($d['receipts'] as &$r) {
                    if ($r['mime'] === 'image/jpeg') {
                        $r['hash'] = hash('sha256', $png);
                        $r['size'] = strlen($png);
                    }
                }

                return $d;
            },
            'files' => function (array $files) use ($png) {
                foreach (array_keys($files) as $n) {
                    if (str_starts_with($n, 'images/full/') && str_ends_with($n, '.jpg')) {
                        $files[$n] = $png; // 実体は PNG なのに JPEG と申告されている
                    }
                }

                return $files;
            },
        ]);

        $this->assertRejected($bytes);
    }

    public function test_non_image_bytes_are_rejected_even_with_consistent_hashes(): void
    {
        $junk = '<?php echo "x"; ?>'.str_repeat('A', 100);

        $entry = null;
        $bytes = $this->forge($this->alice, [
            'data' => function (array $d) use ($junk, &$entry) {
                $d['receipts'][0]['hash'] = hash('sha256', $junk);
                $d['receipts'][0]['size'] = strlen($junk);
                $entry = $d['receipts'][0]['full_entry'];

                return $d;
            },
            'files' => function (array $files) use ($junk, &$entry) {
                $files[$entry] = $junk;

                return $files;
            },
        ]);

        $this->assertRejected($bytes);
    }

    /** $which 番目のエントリの暗号文の途中のバイト位置（ローカルヘッダーの直後の AES ヘッダーを越えた位置）。 */
    private function ciphertextOffset(string $zip, int $which): int
    {
        $pos = 0;
        for ($i = 0; $i <= $which; $i++) {
            $pos = strpos($zip, "PK\x03\x04", $i === 0 ? 0 : $pos + 4);
            $this->assertNotFalse($pos);
        }
        $header = unpack('vname/vextra', substr($zip, $pos + 26, 4));
        $start = $pos + 30 + $header['name'] + $header['extra'];

        return $start + 16 + 2 + 3; // AES-256 の salt(16) + パスワード検証値(2) の後
    }
}
