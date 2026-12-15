import { describe, expect, it } from 'vitest';
import { rowsQuery } from './api';
import { applyQuestion, pauseText, rowDetails } from './text';
import type { Row, Summary } from './types';

function row(overrides: Partial<Row>): Row {
  return { line: 1, file_line: 2, action: 'create', reason: 'ok', errors: [], changes: [], fields: [], ...overrides };
}

function summary(overrides: Partial<Summary>): Summary {
  return {
    id: 'x',
    file_name: 'a.csv',
    created_at: '2026-12-15T00:00:00Z',
    applied_at: null,
    header: [],
    total_rows: 0,
    counts: { create: 0, update: 0, unchanged: 0, skip: 0, conflict: 0 },
    removal_count: 0,
    pauses: [],
    ...overrides,
  };
}

describe('rowDetails', () => {
  it('lists every error message of a skipped row', () => {
    const skipped = row({
      action: 'skip',
      reason: 'invalid_email',
      errors: [
        { reason: 'invalid_email', message: 'email is not valid' },
        { reason: 'bad_date', message: 'starts_at is not a date' },
      ],
    });

    expect(rowDetails(skipped)).toBe('email is not valid; starts_at is not a date');
  });

  it('shows each change as old → new', () => {
    const updated = row({
      action: 'update',
      changes: [
        { column: 'role', old: 'student', new: 'teacher' },
        { column: 'ends_at', old: null, new: '2026-11-01T00:00:00Z' },
      ],
    });

    expect(rowDetails(updated)).toBe('role: student → teacher; ends_at: (empty) → 2026-11-01T00:00:00Z');
  });

  it('says so when only source_updated_at changed', () => {
    const updated = row({ action: 'update', changes: [{ column: 'source_updated_at', old: 'a', new: 'b' }] });

    expect(rowDetails(updated)).toBe('only source_updated_at changed');
  });

  it('explains a conflict, which has no error messages', () => {
    expect(rowDetails(row({ action: 'conflict', reason: 'role_conflict_in_file' }))).toBe(
      'the file gives this person more than one role in this course',
    );
  });

  it('is empty for a plain create', () => {
    expect(rowDetails(row({}))).toBe('');
  });
});

describe('pauseText', () => {
  it('names the course and the lines', () => {
    expect(pauseText({ course_code: 'ENG120', email: null, lines: [15, 16] })).toBe(
      'Removals in ENG120 paused: 2 rows could not be imported (lines 15, 16)',
    );
  });

  it('shows at most 10 lines', () => {
    const lines = Array.from({ length: 12 }, (_, i) => i + 1);

    expect(pauseText({ course_code: null, email: null, lines })).toBe(
      'All removals paused: 12 rows with a broken email and no course could not be imported (lines 1, 2, 3, 4, 5, 6, 7, 8, 9, 10 and 2 more)',
    );
  });
});

describe('applyQuestion', () => {
  it('names the writes, the removals and the rows left out', () => {
    const question = applyQuestion(
      summary({ counts: { create: 12, update: 1, unchanged: 4, skip: 2, conflict: 1 }, removal_count: 0 }),
    );

    expect(question).toBe('Apply 12 creates, 1 update, 0 removals to the database?\n3 rows are not imported (skip or conflict).');
  });
});

describe('rowsQuery', () => {
  it('leaves out empty filters', () => {
    expect(rowsQuery({ action: '', reason: '', page: 2 }, 50)).toBe('page=2&per_page=50');
  });

  it('adds the chosen action and reason', () => {
    expect(rowsQuery({ action: 'skip', reason: 'bad_date', page: 1 }, 50)).toBe(
      'page=1&per_page=50&action=skip&reason=bad_date',
    );
  });
});
