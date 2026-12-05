<?php

namespace App\Policies;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Who may edit or cancel a transaction (decision 2, changed 2026-12-05):
 *
 *   admin        any transaction, at any time
 *   storekeeper  only a transaction they recorded, within 24 hours of recording it
 *
 * Editing or cancelling rewrites the stock and Average Cost after that point, and so the reports
 * already produced. A storekeeper corrects a fresh mistake; anything older, or recorded by
 * someone else, goes to the admin. The 24 hours run from when it was recorded (created_at), not
 * from its date. Checked on the request (UpdateTransactionRequest, TransactionController::cancel),
 * never in TransactionService, which also serves the seeders.
 */
class TransactionPolicy
{
    public const STOREKEEPER_HOURS = 24;

    public const DENIED = 'You can only edit or cancel transactions you recorded in the last 24 hours. Ask the Admin to change this transaction.';

    public function change(User $user, Transaction $transaction): Response
    {
        if ($user->isAdmin()) {
            return Response::allow();
        }

        $own = $transaction->recorded_by === $user->id;
        $recent = $transaction->created_at->greaterThanOrEqualTo(now()->subHours(self::STOREKEEPER_HOURS));

        return $own && $recent ? Response::allow() : Response::deny(self::DENIED);
    }
}
