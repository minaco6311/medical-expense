<?php

namespace App\Services\Exports;

use RuntimeException;

/** 画面に出してよい日本語メッセージだけを持つ出力エラー。 */
class ExcelExportException extends RuntimeException {}
