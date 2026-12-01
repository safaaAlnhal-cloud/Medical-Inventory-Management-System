import { useState } from 'react';
import { paginateRows } from '../utils/pagination';

// Splits a loaded list into pages. `scope` names what is listed (view, search, filters): the
// page number belongs to it, so it starts at 1 again as soon as the scope changes.
export const usePagination = (rows, pageSize, scope) => {
  const [state, setState] = useState({ scope, page: 1 });
  // Forgetting the old page here also covers coming back to an earlier scope.
  if (state.scope !== scope) setState({ scope, page: 1 });
  const pagination = paginateRows(rows, state.scope === scope ? state.page : 1, pageSize);
  const setPage = (page) => setState({ scope, page });
  return { ...pagination, setPage };
};
