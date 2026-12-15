import { useEffect, useState } from 'react';
import { getHealth } from './api';
import { ApplyPanel } from './components/ApplyPanel';
import { PreviewPanel } from './components/PreviewPanel';
import { ResultPanel } from './components/ResultPanel';
import { UploadForm } from './components/UploadForm';
import { useImportFlow } from './useImportFlow';

export function App() {
  const flow = useImportFlow();
  const { preview, result, busy } = flow;

  return (
    <main>
      <h1>Enrolment Sync</h1>
      <HealthWarning />
      <UploadForm
        busy={busy !== null}
        uploading={busy === 'uploading'}
        error={flow.uploadError}
        onSubmit={flow.runPreview}
      />
      {result && <ResultPanel result={result} />}
      {preview && (
        <PreviewPanel key={preview.id} preview={preview} applied={result !== null}>
          {!result && (
            <ApplyPanel
              preview={preview}
              applying={busy === 'applying'}
              failure={flow.applyFailure}
              onApply={flow.apply}
              onRerunPreview={flow.rerunPreview}
              onCheckOutcome={flow.checkOutcome}
            />
          )}
        </PreviewPanel>
      )}
    </main>
  );
}

/** Says up front that the API or database is down, instead of after a long upload. */
function HealthWarning() {
  const [problem, setProblem] = useState<string | null>(null);

  useEffect(() => {
    getHealth().then(
      (health) => setProblem(health.database ? null : 'The API is running but cannot reach the database.'),
      (error: unknown) => setProblem(error instanceof Error ? error.message : 'The API is not available.'),
    );
  }, []);

  return problem && <p role="alert" className="notice notice-error">{problem}</p>;
}
