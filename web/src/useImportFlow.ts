import { useState } from 'react';
import { ApiError, type ApplyResult, applyImport, createImport, getImport, type ImportSummary } from './api';

/** What the user can do about a failed apply; the panel picks its wording and button from this. */
export type ApplyFailureKind = 'plan_changed' | 'token_rejected' | 'locked' | 'outcome_unknown' | 'other';

export interface ApplyFailure {
  kind: ApplyFailureKind;
  message: string;
}

interface FlowState {
  /** The last upload, kept so the preview can be run again without choosing the file again. */
  upload: { file: File; keepMissing: boolean } | null;
  preview: ImportSummary | null;
  result: ApplyResult | null;
  busy: 'uploading' | 'applying' | null;
  uploadError: string | null;
  applyFailure: ApplyFailure | null;
}

const INITIAL_STATE: FlowState = {
  upload: null,
  preview: null,
  result: null,
  busy: null,
  uploadError: null,
  applyFailure: null,
};

/** Upload -> preview -> apply -> result. */
export function useImportFlow() {
  const [state, setState] = useState(INITIAL_STATE);
  const update = (changes: Partial<FlowState>) => setState((previous) => ({ ...previous, ...changes }));

  async function runPreview(file: File, keepMissing: boolean) {
    // The old preview goes away at once, so it can never be applied by mistake for the new file.
    setState({ ...INITIAL_STATE, upload: { file, keepMissing }, busy: 'uploading' });
    try {
      update({ preview: await createImport(file, keepMissing), busy: null });
    } catch (error) {
      update({ uploadError: messageOf(error), busy: null });
    }
  }

  async function rerunPreview() {
    if (state.upload) await runPreview(state.upload.file, state.upload.keepMissing);
  }

  async function apply() {
    if (!state.preview) return;
    const { id, token } = state.preview;
    update({ busy: 'applying', applyFailure: null });
    try {
      update({ result: await applyImport(id, token), busy: null });
    } catch (error) {
      if (error instanceof ApiError && error.code === 'already_applied') {
        await checkOutcome();
      } else {
        update({ applyFailure: toApplyFailure(error), busy: null });
      }
    }
  }

  /** Asks the server whether this preview was applied, for when the answer to apply was lost. */
  async function checkOutcome() {
    if (!state.preview) return;
    update({ busy: 'applying', applyFailure: null });
    try {
      const { applied } = await getImport(state.preview.id);
      update({
        result: applied,
        busy: null,
        applyFailure: applied
          ? null
          : {
              kind: 'outcome_unknown',
              message: 'The server has not recorded this import as applied. It may still be running.',
            },
      });
    } catch (error) {
      update({ applyFailure: { kind: 'outcome_unknown', message: messageOf(error) }, busy: null });
    }
  }

  return { ...state, runPreview, rerunPreview, apply, checkOutcome };
}

function toApplyFailure(error: unknown): ApplyFailure {
  return { kind: failureKind(error), message: messageOf(error) };
}

function failureKind(error: unknown): ApplyFailureKind {
  if (!(error instanceof ApiError)) return 'other';
  if (error.code === 'plan_changed') return 'plan_changed';
  if (error.code === 'import_locked') return 'locked';
  if (error.status === 400 || error.status === 403) return 'token_rejected';
  // No answer, an answer we cannot read, or a server fault: the import may or may not have been committed.
  if (error.status === 0 || error.status >= 500 || error.code === 'invalid_response') return 'outcome_unknown';
  return 'other';
}

function messageOf(error: unknown): string {
  return error instanceof Error ? error.message : 'Something went wrong.';
}
