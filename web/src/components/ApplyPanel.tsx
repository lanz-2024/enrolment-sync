import { useEffect, useRef, useState } from 'react';
import type { ImportSummary } from '../api';
import { countRejected, describeWrites, formatCount, formatDateTime } from '../format';
import type { ApplyFailure, ApplyFailureKind } from '../useImportFlow';

interface Props {
  preview: ImportSummary;
  applying: boolean;
  failure: ApplyFailure | null;
  onApply: () => void;
  onRerunPreview: () => void;
  onCheckOutcome: () => void;
}

const FAILURE_TITLES: Record<ApplyFailureKind, string> = {
  plan_changed: 'The stored data changed after this preview, so nothing was written.',
  token_rejected: 'This preview has expired or is no longer valid, so nothing was written.',
  locked: 'Another import is running, so nothing was written. Try again in a moment.',
  outcome_unknown: 'We could not confirm whether the import was applied.',
  other: 'The import was not applied.',
};

export function ApplyPanel({ preview, applying, failure, onApply, onRerunPreview, onCheckOutcome }: Props) {
  const [confirming, setConfirming] = useState(false);
  const confirmHeading = useRef<HTMLHeadingElement>(null);
  const writes = describeWrites(preview.summary);
  const { removals } = preview.summary;
  const rejected = countRejected(preview.summary);

  useEffect(() => {
    if (confirming) confirmHeading.current?.focus();
  }, [confirming]);

  if (writes.length === 0) {
    return (
      <p className="notice">
        <strong>Nothing to apply.</strong> No row in this file would change the database.
      </p>
    );
  }

  function confirm() {
    setConfirming(false);
    onApply();
  }

  const needsNewPreview = failure?.kind === 'plan_changed' || failure?.kind === 'token_rejected';

  return (
    <div>
      {failure && (
        <div role="alert" className="notice notice-error">
          <p>
            <strong>{FAILURE_TITLES[failure.kind]}</strong>
          </p>
          <p>{failure.message}</p>
          {needsNewPreview && (
            <button type="button" onClick={onRerunPreview}>
              Upload the file again for a new preview
            </button>
          )}
          {failure.kind === 'outcome_unknown' && (
            <button type="button" onClick={onCheckOutcome}>
              Check whether it was applied
            </button>
          )}
        </div>
      )}

      {confirming ? (
        <div className="notice notice-confirm" role="group" aria-labelledby="confirm-heading">
          <h3 id="confirm-heading" ref={confirmHeading} tabIndex={-1}>
            Apply this import?
          </h3>
          <p>Applying {preview.fileName} will write this to the database:</p>
          <ul>
            {writes.map((write) => (
              <li key={write}>{write}</li>
            ))}
          </ul>
          {rejected > 0 && <p>{formatCount(rejected, 'row')} will be left out and listed in rejects.csv.</p>}
          <button type="button" className={removals > 0 ? 'danger' : undefined} onClick={confirm}>
            {removals > 0 ? `Apply and delete ${formatCount(removals, 'enrolment')}` : 'Apply now'}
          </button>{' '}
          <button type="button" className="secondary" onClick={() => setConfirming(false)}>
            Cancel
          </button>
        </div>
      ) : (
        !needsNewPreview && (
          <p>
            <button type="button" disabled={applying} onClick={() => setConfirming(true)}>
              Apply import…
            </button>{' '}
            <span role="status">{applying && 'Applying the import…'}</span>
            <span className="hint">
              You will be asked to confirm. This preview can be applied until{' '}
              {formatDateTime(preview.tokenExpiresAt)}.
            </span>
          </p>
        )
      )}
    </div>
  );
}
