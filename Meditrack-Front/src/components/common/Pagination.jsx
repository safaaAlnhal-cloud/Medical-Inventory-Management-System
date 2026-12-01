import React from 'react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { getPageWindow } from '../../utils/pagination';

const STEP_CLASS = 'px-3 py-1.5 border border-slate-200 rounded-lg text-xs font-bold text-slate-700 hover:bg-slate-50 flex items-center gap-1 cursor-pointer disabled:text-slate-400 disabled:cursor-not-allowed disabled:hover:bg-white';

// The footer of a table that is shown in pages. `pagination`: { page, pageSize, totalItems, totalPages }.
const Pagination = ({ pagination, onPageChange, disabled = false, label, showRange = false }) => {
  const { page, pageSize, totalItems, totalPages } = pagination;
  return (
    <nav aria-label={label} className="p-4 border-t border-slate-200 bg-white">
      {showRange && (
        <p aria-live="polite" className="mb-3 text-center text-xs font-semibold text-slate-500">
          Showing {(page - 1) * pageSize + 1}–{Math.min(page * pageSize, totalItems)} of {totalItems}
        </p>
      )}
      <div className="flex flex-wrap items-center justify-between gap-3">
        <button type="button" onClick={() => onPageChange(page - 1)} disabled={disabled || page <= 1} className={STEP_CLASS}>
          <ChevronLeft className="w-4 h-4" /> Previous
        </button>
        <div className="flex items-center gap-1">
          {getPageWindow(page, totalPages).map((pageNumber) => (
            <button
              type="button"
              key={pageNumber}
              onClick={() => onPageChange(pageNumber)}
              aria-label={`Page ${pageNumber}`}
              aria-current={pageNumber === page ? 'page' : undefined}
              className={`w-8 h-8 rounded-lg text-xs font-extrabold flex items-center justify-center transition cursor-pointer ${pageNumber === page ? 'bg-[#115e54] text-white shadow-sm' : 'text-slate-600 hover:bg-slate-100'}`}
            >
              {pageNumber}
            </button>
          ))}
        </div>
        <button type="button" onClick={() => onPageChange(page + 1)} disabled={disabled || page >= totalPages} className={STEP_CLASS}>
          Next <ChevronRight className="w-4 h-4" />
        </button>
      </div>
    </nav>
  );
};

export default Pagination;
