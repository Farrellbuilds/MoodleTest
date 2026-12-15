import { useEffect, useState, type FormEvent } from 'react';
import { ApiError, applyImport, getRemovals, getRows, rejectsUrl, uploadFile, type RowFilter } from './api';
import { applyQuestion, countsText, pauseText, rowDetails } from './text';
import { ACTIONS, REASONS, type Action, type Reason, type RemovalsPage, type RowsPage, type Summary } from './types';

const PER_PAGE = 50;

function messageOf(error: unknown): string {
  if (error instanceof ApiError) {
    return error.message;
  }

  return error instanceof Error ? `Cannot reach the API: ${error.message}` : String(error);
}

export function App() {
  const [summary, setSummary] = useState<Summary | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  async function upload(file: File) {
    setBusy(true);
    setError(null);
    setSummary(null);

    try {
      setSummary(await uploadFile(file));
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setBusy(false);
    }
  }

  async function apply(current: Summary) {
    if (!window.confirm(applyQuestion(current))) {
      return;
    }

    setBusy(true);
    setError(null);

    try {
      setSummary(await applyImport(current.id));
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setBusy(false);
    }
  }

  return (
    <main>
      <h1>Enrolment Sync</h1>
      <UploadForm busy={busy} onUpload={upload} />
      {error !== null && (
        <p role="alert" className="error">
          {error}
        </p>
      )}
      {summary !== null && (
        <>
          <SummaryPanel summary={summary} busy={busy} onApply={() => apply(summary)} />
          <RemovalsPanel summary={summary} />
          <RowsTable summary={summary} />
        </>
      )}
    </main>
  );
}

function UploadForm({ busy, onUpload }: { busy: boolean; onUpload: (file: File) => void }) {
  const [file, setFile] = useState<File | null>(null);

  function submit(event: FormEvent) {
    event.preventDefault();

    if (file !== null) {
      onUpload(file);
    }
  }

  return (
    <form onSubmit={submit}>
      <label>
        CSV file{' '}
        <input type="file" accept=".csv,text/csv" onChange={(event) => setFile(event.target.files?.[0] ?? null)} />
      </label>{' '}
      <button type="submit" disabled={file === null || busy}>
        Preview
      </button>
      {busy && <span> Working...</span>}
    </form>
  );
}

function SummaryPanel({ summary, busy, onApply }: { summary: Summary; busy: boolean; onApply: () => void }) {
  const notImported = summary.counts.skip + summary.counts.conflict;

  return (
    <section>
      <h2>{summary.applied_at === null ? 'Preview' : 'Result'}</h2>
      <p>
        File: <strong>{summary.file_name}</strong>, {summary.total_rows} rows: {countsText(summary.counts)}.
      </p>
      <p>
        {summary.applied_at === null ? 'Will remove' : 'Removed'} {summary.removal_count} enrolments that are not in the
        file.
      </p>
      {summary.pauses.length > 0 && (
        <ul>
          {summary.pauses.map((pause) => (
            <li key={`${pause.course_code ?? ''}|${pause.email ?? ''}`}>{pauseText(pause)}</li>
          ))}
        </ul>
      )}
      {summary.applied_at === null ? (
        <p>
          Nothing has been written yet.{' '}
          <button type="button" onClick={onApply} disabled={busy}>
            Apply
          </button>
        </p>
      ) : (
        <p className="done">Import applied at {new Date(summary.applied_at).toLocaleString()}.</p>
      )}
      <p>
        {notImported === 0 ? (
          'Every row can be imported, so rejects.csv is empty.'
        ) : (
          <a href={rejectsUrl(summary.id)} download>
            Download rejects.csv ({notImported} rows to fix)
          </a>
        )}
      </p>
    </section>
  );
}

function RemovalsPanel({ summary }: { summary: Summary }) {
  const [page, setPage] = useState(1);
  const [data, setData] = useState<RemovalsPage | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (summary.removal_count === 0) {
      return;
    }

    let current = true;
    getRemovals(summary.id, page, PER_PAGE).then(
      (result) => current && setData(result),
      (e: unknown) => current && setError(messageOf(e)),
    );

    return () => {
      current = false;
    };
  }, [summary.id, summary.removal_count, page]);

  if (summary.removal_count === 0) {
    return null;
  }

  return (
    <section>
      <h2>Removals</h2>
      {error !== null && <p className="error">{error}</p>}
      {data !== null && (
        <>
          <table>
            <thead>
              <tr>
                <th>Email</th>
                <th>Course</th>
              </tr>
            </thead>
            <tbody>
              {data.removals.map((removal) => (
                <tr key={`${removal.course_code}|${removal.email}`}>
                  <td>{removal.email}</td>
                  <td>{removal.course_code}</td>
                </tr>
              ))}
            </tbody>
          </table>
          <Pager page={data.page} perPage={data.per_page} total={data.total} onPage={setPage} />
        </>
      )}
    </section>
  );
}

function RowsTable({ summary }: { summary: Summary }) {
  const [filter, setFilter] = useState<RowFilter>({ action: '', reason: '', page: 1 });
  const [data, setData] = useState<RowsPage | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let current = true;
    setError(null);
    getRows(summary.id, filter, PER_PAGE).then(
      (result) => current && setData(result),
      (e: unknown) => current && setError(messageOf(e)),
    );

    return () => {
      current = false;
    };
  }, [summary.id, filter]);

  return (
    <section>
      <h2>Rows</h2>
      <p>
        <label>
          Action{' '}
          <select
            value={filter.action}
            onChange={(event) => setFilter({ ...filter, action: event.target.value as Action | '', page: 1 })}
          >
            <option value="">all</option>
            {ACTIONS.map((action) => (
              <option key={action} value={action}>
                {action} ({summary.counts[action]})
              </option>
            ))}
          </select>
        </label>{' '}
        <label>
          Reason{' '}
          <select
            value={filter.reason}
            onChange={(event) => setFilter({ ...filter, reason: event.target.value as Reason | '', page: 1 })}
          >
            <option value="">all</option>
            {REASONS.map((reason) => (
              <option key={reason} value={reason}>
                {reason}
              </option>
            ))}
          </select>
        </label>
      </p>
      {error !== null && <p className="error">{error}</p>}
      {data !== null && (
        <>
          <div className="scroll">
            <table>
              <thead>
                <tr>
                  <th title="Data row, header excluded">Line</th>
                  <th title="Line in the file, header counted">File line</th>
                  <th>Action</th>
                  <th>Reason</th>
                  <th>Details</th>
                  {summary.header.map((column, index) => (
                    <th key={index}>{column}</th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {data.rows.map((row) => (
                  <tr key={row.line} className={row.action}>
                    <td>{row.line}</td>
                    <td>{row.file_line}</td>
                    <td>{row.action}</td>
                    <td>{row.reason}</td>
                    <td>{rowDetails(row)}</td>
                    {summary.header.map((_, index) => (
                      <td key={index}>{row.fields[index] ?? ''}</td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {data.total === 0 && <p>No rows match these filters.</p>}
          <Pager
            page={data.page}
            perPage={data.per_page}
            total={data.total}
            onPage={(page) => setFilter({ ...filter, page })}
          />
        </>
      )}
    </section>
  );
}

function Pager({
  page,
  perPage,
  total,
  onPage,
}: {
  page: number;
  perPage: number;
  total: number;
  onPage: (page: number) => void;
}) {
  const pages = Math.max(1, Math.ceil(total / perPage));

  if (pages === 1) {
    return null;
  }

  return (
    <p>
      <button type="button" onClick={() => onPage(page - 1)} disabled={page <= 1}>
        Previous
      </button>{' '}
      Page {page} of {pages}{' '}
      <button type="button" onClick={() => onPage(page + 1)} disabled={page >= pages}>
        Next
      </button>
    </p>
  );
}
