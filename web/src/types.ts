// The shapes the PHP API sends back (src/Api/Api.php and src/Api/SavedPreviews.php).

export const ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'] as const;
export type Action = (typeof ACTIONS)[number];

export const REASONS = [
  'missing_field',
  'invalid_email',
  'bad_date',
  'ends_before_start',
  'ok',
  'role_conflict_in_file',
  'duplicate_in_file',
  'stale_source',
] as const;
export type Reason = (typeof REASONS)[number];

export interface Pause {
  course_code: string | null;
  email: string | null;
  lines: number[];
}

export interface Summary {
  id: string;
  file_name: string;
  created_at: string;
  applied_at: string | null;
  header: string[];
  total_rows: number;
  counts: Record<Action, number>;
  removal_count: number;
  pauses: Pause[];
}

export interface RowError {
  reason: Reason;
  message: string;
}

export interface Change {
  column: string;
  old: string | null;
  new: string | null;
}

export interface Row {
  line: number;
  file_line: number;
  action: Action;
  reason: Reason;
  errors: RowError[];
  changes: Change[];
  fields: string[];
}

export interface Page {
  page: number;
  per_page: number;
  total: number;
}

export interface RowsPage extends Page {
  rows: Row[];
}

export interface Removal {
  email: string;
  course_code: string;
}

export interface RemovalsPage extends Page {
  removals: Removal[];
}
