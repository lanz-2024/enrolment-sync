import { useEffect, useRef } from 'react';
import type { ApplyResult } from '../api';
import { describeWrites, formatDateTime } from '../format';
import { SummaryTables } from './SummaryTables';

export function ResultPanel({ result }: { result: ApplyResult }) {
  const heading = useRef<HTMLHeadingElement>(null);
  const writes = describeWrites(result.summary);

  useEffect(() => heading.current?.focus(), []);

  return (
    <section aria-labelledby="result-heading">
      <h2 id="result-heading" ref={heading} tabIndex={-1}>
        Import applied
      </h2>
      <div className="notice notice-success">
        <p>
          Import run <strong>#{result.importRunId}</strong> was applied on {formatDateTime(result.appliedAt)}.
        </p>
        <p>Written to the database: {writes.length > 0 ? writes.join(', ') : 'nothing'}.</p>
      </div>
      <SummaryTables summary={result.summary} />
    </section>
  );
}
