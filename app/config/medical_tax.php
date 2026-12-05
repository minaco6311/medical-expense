<?php

// 医療費控除の明細書（原本準拠 Excel）。原本は閲覧・共有しない。Docker では読取専用ファイルとして配置する。
return [
    'template' => env('MEDICAL_TAX_TEMPLATE'),

    // 原本の既知 SHA-256。一致しない原本は使わない（テストだけ上書きする）。
    'template_sha256' => 'b69cadc0d073e5e56bee6a2ef6daaf82138ced7468780f1269dec681dffee842',
];
