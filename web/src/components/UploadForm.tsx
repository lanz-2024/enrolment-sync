import { type FormEvent, useState } from 'react';

interface Props {
  busy: boolean;
  uploading: boolean;
  error: string | null;
  onSubmit: (file: File, keepMissing: boolean) => void;
}

export function UploadForm({ busy, uploading, error, onSubmit }: Props) {
  const [file, setFile] = useState<File | null>(null);
  const [keepMissing, setKeepMissing] = useState(false);

  function handleSubmit(event: FormEvent) {
    event.preventDefault();
    if (file) onSubmit(file, keepMissing);
  }

  return (
    <section aria-labelledby="upload-heading">
      <h2 id="upload-heading">Choose a file</h2>
      <form onSubmit={handleSubmit}>
        <p>
          <label htmlFor="file">Enrolments CSV file</label>
          <input
            id="file"
            type="file"
            accept=".csv,.txt,text/csv,text/plain"
            disabled={busy}
            onChange={(event) => setFile(event.target.files?.[0] ?? null)}
          />
        </p>
        <p>
          <input
            id="keep-missing"
            type="checkbox"
            checked={keepMissing}
            disabled={busy}
            aria-describedby="keep-missing-hint"
            onChange={(event) => setKeepMissing(event.target.checked)}
          />{' '}
          <label htmlFor="keep-missing">Keep enrolments missing from the file</label>
          <span id="keep-missing-hint" className="hint">
            By default, stored enrolments that are not in the file are deleted when you apply the import.
          </span>
        </p>
        <button type="submit" disabled={busy || !file}>
          Preview import
        </button>{' '}
        <span role="status">{uploading && 'Uploading and checking the file…'}</span>
        <p className="hint">The preview does not write anything to the database.</p>
      </form>
      {error && (
        <p role="alert" className="notice notice-error">
          <strong>The file could not be previewed.</strong> {error}
        </p>
      )}
    </section>
  );
}
