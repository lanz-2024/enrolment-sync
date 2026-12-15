import { type ReactNode, useEffect, useRef } from 'react';
import { type ImportSummary, rejectsUrl } from '../api';
import { countRejected, formatCount } from '../format';
import { RemovalsList } from './RemovalsList';
import { RowsTable } from './RowsTable';
import { SummaryTables } from './SummaryTables';

interface Props {
  preview: ImportSummary;
  applied: boolean;
  /** The apply controls, placed between the summary and the rows. */
  children: ReactNode;
}

export function PreviewPanel({ preview, applied, children }: Props) {
  const heading = useRef<HTMLHeadingElement>(null);
  const { summary } = preview;
  const rejected = countRejected(summary);

  useEffect(() => heading.current?.focus(), []);

  return (
    <section aria-labelledby="preview-heading">
      <h2 id="preview-heading" ref={heading} tabIndex={-1}>
        {applied ? 'Rows from' : 'Preview of'} {preview.fileName}
      </h2>
      {!applied && (
        <>
          <p>Nothing has been written yet. This is what applying the file would do.</p>
          <Warnings messages={preview.warnings} />
          <SummaryTables summary={summary} />
          <Removals preview={preview} />
        </>
      )}
      {rejected > 0 && (
        <p>
          {formatCount(rejected, 'row')} will not be imported as they stand.{' '}
          <a href={rejectsUrl(preview.id)} download="rejects.csv">
            Download rejects.csv
          </a>{' '}
          to fix them.
        </p>
      )}
      {children}
      {!applied && <h3>Rows</h3>}
      <RowsTable importId={preview.id} summary={summary} />
    </section>
  );
}

function Warnings({ messages }: { messages: string[] }) {
  if (messages.length === 0) return null;
  return (
    <div role="alert" className="notice notice-warning">
      {messages.map((message) => (
        <p key={message}>
          <strong>Warning:</strong> {message}
        </p>
      ))}
    </div>
  );
}

function Removals({ preview }: { preview: ImportSummary }) {
  const count = preview.summary.removals;
  if (preview.keepMissing) {
    return <p>Stored enrolments missing from this file will be kept.</p>;
  }
  if (count === 0) {
    return <p>No stored enrolments will be deleted.</p>;
  }
  return (
    <div className="notice notice-warning">
      <p>
        <strong>Warning: {formatCount(count, 'stored enrolment')} will be deleted</strong> because{' '}
        {count === 1 ? 'it is' : 'they are'} not in this file. To keep {count === 1 ? 'it' : 'them'}, tick “Keep
        enrolments missing from the file” above and preview again.
      </p>
      <RemovalsList importId={preview.id} count={count} />
    </div>
  );
}
