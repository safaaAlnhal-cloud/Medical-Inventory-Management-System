// The page numbers to show: up to `size` of them, around the current page.
export const getPageWindow = (page, totalPages, size = 5) => {
  const first = Math.max(1, Math.min(page - Math.floor(size / 2), totalPages - size + 1));
  const last = Math.min(totalPages, first + size - 1);
  return Array.from({ length: last - first + 1 }, (_, index) => first + index);
};

// One page of an already loaded list. A page past the end becomes the last page, so removing
// the only row of the last page never leaves an empty table.
export const paginateRows = (rows, page, pageSize) => {
  const totalPages = Math.max(1, Math.ceil(rows.length / pageSize));
  const current = Math.min(Math.max(1, page), totalPages);
  const start = (current - 1) * pageSize;
  return { rows: rows.slice(start, start + pageSize), page: current, pageSize, totalItems: rows.length, totalPages };
};
