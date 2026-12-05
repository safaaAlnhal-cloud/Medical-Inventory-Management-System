<?php

/**
 * One storekeeper issuing 1 unit, run as its own PHP process by ConcurrentIssueTest.
 *
 *     php issue-worker.php <userId> <itemId> <batchId> <startAt (unix time, float)>
 *
 * The app boots first, then the worker waits until startAt, so the two workers of a round call
 * TransactionService::recordIssue at the same moment. Prints "issued", "refused" (422) or
 * "error: ...".
 */

use App\Models\User;
use App\Services\TransactionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $userId, $itemId, $batchId, $startAt] = $argv;
$user = User::findOrFail((int) $userId);
$service = $app->make(TransactionService::class);
$data = ['itemId' => (int) $itemId, 'batchId' => (int) $batchId, 'quantity' => 1, 'date' => today()->toDateString(), 'recipient' => 'Ward 1'];

while (microtime(true) < (float) $startAt) {
    usleep(100);
}

try {
    $service->recordIssue($data, $user);
    echo 'issued';
} catch (ValidationException) {
    echo 'refused';
} catch (Throwable $e) {
    echo 'error: '.$e::class.' '.$e->getMessage();
}
