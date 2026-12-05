import { ROLES } from '../constants/users';
import { sameId } from './ids';

// Who may edit or cancel a transaction (backend: TransactionPolicy, decision 2):
//   admin        any transaction, at any time
//   storekeeper  only one they recorded, within 24 hours of recording it (createdAt)
// The mock enforces it (transactionsApi.js); the Transactions page uses it to disable the Edit
// and Cancel buttons. The backend always decides: a request it refuses gets a 403.
export const STOREKEEPER_CHANGE_HOURS = 24;

export const CHANGE_DENIED_MESSAGE =
  'You can only edit or cancel transactions you recorded in the last 24 hours. Ask the Admin to change this transaction.';

export const canChangeTransaction = (user, transaction, now = new Date()) => {
  if (!user || !transaction) return false;
  if (user.role === ROLES.ADMIN) return true;
  if (!sameId(user.id, transaction.recordedBy)) return false;
  const recordedAt = new Date(transaction.createdAt).getTime();
  return now.getTime() - recordedAt <= STOREKEEPER_CHANGE_HOURS * 60 * 60 * 1000;
};
