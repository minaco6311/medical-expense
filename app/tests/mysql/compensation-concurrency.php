<?php

use App\Models\Compensation;
use App\Models\CompensationAllocation;
use App\Models\User;
use App\Services\Compensations\CompensationRecorder;
use App\Services\Expenses\ExpenseRecorder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('local') || DB::connection()->getDriverName() !== 'mysql') {
    throw new RuntimeException('This check requires the dedicated local MySQL environment.');
}

if (($argv[1] ?? '') === 'worker') {
    $owner = User::query()->findOrFail((int) $argv[2]);
    $grant = Compensation::query()->ownedBy($owner)->findOrFail((int) $argv[3]);
    echo "ready\n";
    app(CompensationRecorder::class)->allocate($owner, $grant, [['expense_id' => (int) $argv[4], 'amount' => 5000]]);
    exit(0);
}

$owner = User::create(['name' => '並行テスト合成', 'email' => 'concurrency-'.bin2hex(random_bytes(8)).'@example.test']);
$processes = [];
try {
    $member = $owner->familyMembers()->create(['name' => '合成家族', 'color' => '#50759e']);
    $provider = $owner->medicalProviders()->create(['name' => '合成病院', 'type' => 'hospital']);
    $records = [];
    foreach (['2024-02-29', '2024-03-01'] as $date) {
        $records[] = $owner->medicalExpenses()->create([
            'family_member_id' => $member->id,
            'medical_provider_id' => $provider->id,
            'paid_on' => $date,
            'paid_amount' => 6000,
            'eligible_amount' => 6000,
            'categories' => ['treatment'],
            'status' => 'confirmed',
        ]);
    }
    $grant = app(CompensationRecorder::class)->create($owner, ['target_year' => 2024, 'kind' => 'actual', 'amount' => 5000]);
    DB::beginTransaction();
    app(ExpenseRecorder::class)->lockOwner($owner);
    foreach ($records as $record) {
        $process = new Process([PHP_BINARY, __FILE__, 'worker', (string) $owner->id, (string) $grant->id, (string) $record->id], getcwd(), timeout: 15);
        $process->start();
        $processes[] = $process;
    }
    foreach ($processes as $process) {
        $process->waitUntil(static fn (string $kind, string $output): bool => str_contains($output, 'ready'));
        if (! $process->isRunning()) {
            throw new RuntimeException('Compensation update bypassed the owner lock.');
        }
    }
    DB::commit();
    foreach ($processes as $process) {
        if ($process->wait() !== 0) {
            throw new RuntimeException('Parallel update failed.');
        }
    }
    $allocations = CompensationAllocation::query()->ownedBy($owner)->where('compensation_id', $grant->id)->get();
    if ($allocations->count() !== 1 || $allocations->sum('amount') !== 5000) {
        throw new RuntimeException('The parallel updates did not preserve the total.');
    }
    echo "MySQL: parallel allocation, owner lock, and final total verified\n";
} finally {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    foreach ($processes as $process) {
        if ($process->isRunning()) {
            $process->stop(1);
        }
    }
    $owner->compensations()->delete();
    $owner->medicalExpenses()->withTrashed()->forceDelete();
    $owner->familyMembers()->delete();
    $owner->medicalProviders()->delete();
    $owner->delete();
}
